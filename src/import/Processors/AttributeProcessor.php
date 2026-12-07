<?php

declare(strict_types=1);

use Magento\Catalog\Model\Product;
use Magento\Eav\Api\AttributeOptionManagementInterface;
use Magento\Eav\Api\AttributeSetRepositoryInterface;
use Magento\Eav\Api\Data\AttributeOptionInterfaceFactory;
use Magento\Eav\Model\Entity\Attribute\SetFactory;
use Magento\Eav\Setup\EavSetupFactory;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Setup\ModuleDataSetupInterface;

require_once dirname(__DIR__) . '/MigrationMapStore.php';

/**
 * 商品屬性結構匯入：屬性集、自訂屬性、屬性加入屬性集、選項
 *
 * - 已存在的屬性只檢查型別，不修改屬性設定
 * - 新站缺少的屬性一律建立成自訂屬性（含舊站由模組建立的系統屬性），供排程持續同步商品值
 * - 新站沒有的第三方 model：select / multiselect 的 source 改用 Table，其餘改用 Magento 預設並列在 WARN
 * - 舊站 API 不提供屬性所在的群組，新屬性一律放進 config 的 attribute_group（預設 General）
 * - 選項同步：mappings/attribute_options.json 的舊 option ID → 名稱不同就更新 Admin 名稱
 *   → 找不到對應才用 Admin 名稱比對 → 都沒有才新增
 */
class AttributeProcessor
{
    private const TABLE_SOURCE = 'Magento\Eav\Model\Entity\Attribute\Source\Table';
    private const BOOLEAN_SOURCE = 'Magento\Eav\Model\Entity\Attribute\Source\Boolean';
    private const ARRAY_BACKEND = 'Magento\Eav\Model\Entity\Attribute\Backend\ArrayBackend';

    /** Magento 標準 model，新站一定有 */
    private const STANDARD_MODELS = [
        self::TABLE_SOURCE,
        self::BOOLEAN_SOURCE,
        self::ARRAY_BACKEND,
        'Magento\Eav\Model\Entity\Attribute\Backend\Datetime',
    ];

    private const ALLOWED_INPUTS = ['text', 'textarea', 'select', 'multiselect', 'boolean', 'date', 'datetime', 'price', 'weight', 'media_image', 'gallery', 'hidden'];
    private const ALLOWED_TYPES = ['varchar', 'int', 'text', 'decimal', 'datetime', 'static'];

    private MigrationConfig $config;
    private MigrationPrinter $printer;
    private MigrationLogger $logger;
    private MigrationMapStore $mapStore;
    private bool $dryRun = true;
    private array $stats = ['insert' => 0, 'update' => 0, 'skip' => 0, 'pending' => 0, 'warning' => 0, 'error' => 0];
    private array $warnings = [];
    /** @var string[] 已自動處理、資料不會遺失的調整（列在摘要供確認，不算警告） */
    private array $notes = [];
    private ?int $entityTypeId = null;

    /** @var array<string,string> 本次建立的 select / multiselect 屬性 code => 舊站 default_value（舊 option ID），選項對應完成後再換成新 ID */
    private array $pendingDefaults = [];

    public function __construct(
        private ResourceConnection $resource,
        private EavSetupFactory $eavSetupFactory,
        private ModuleDataSetupInterface $moduleDataSetup,
        private SetFactory $setFactory,
        private AttributeSetRepositoryInterface $setRepository,
        private AttributeOptionManagementInterface $optionManagement,
        private AttributeOptionInterfaceFactory $optionFactory
    ) {
        $this->logger = new MigrationLogger();
        $this->mapStore = new MigrationMapStore();
    }

    public function setConfig(MigrationConfig $config): void { $this->config = $config; }
    public function setPrinter(MigrationPrinter $printer): void { $this->printer = $printer; }
    public function setDryRun(bool $dryRun): void { $this->dryRun = $dryRun; }

    public function process(array $data): void
    {
        if (!isset($this->config, $this->printer)) {
            throw new RuntimeException('AttributeProcessor is not initialized');
        }

        $sets = $data['attribute_sets'] ?? [];
        $attributes = $data['attributes'] ?? [];
        $setAttributes = $data['set_attributes'] ?? [];
        $options = $data['attribute_options'] ?? [];

        if ($this->dryRun) {
            $this->printTables($sets, $data['attribute_groups'] ?? [], $attributes, $options);
        }

        echo "\n=== Attribute Migration" . ($this->dryRun ? ' (DRY RUN)' : '') . " ===\n";

        try {
            // 舊 set ID => 新 set ID（dry run 尚未建立時為 null）
            $setMap = $this->importSets($sets);

            // 由 Migration 管理的自訂屬性 code => source model（屬性集指派、選項同步只處理這些）
            $managed = $this->importAttributes($attributes);

            $this->assignToSets($setAttributes, $setMap, $managed);

            $this->importOptions($attributes, $options, $managed);
        } catch (Throwable $e) {
            $this->stats['error']++;
            if (!$this->dryRun) {
                $this->logger->error('CatalogStructure', 'execution', $e->getMessage());
            }
            throw $e;
        } finally {
            echo "\n=== Attribute Migration Summary ===\n";
            foreach ($this->stats as $status => $count) {
                echo "{$status}: {$count}\n";
            }

            if ($this->notes !== []) {
                echo "\nNotes (handled automatically):\n";
                foreach ($this->notes as $note) {
                    echo "  - {$note}\n";
                }
            }

            if ($this->warnings !== []) {
                echo "\nWarnings (not imported):\n";
                foreach ($this->warnings as $warning) {
                    echo "  - {$warning}\n";
                }
            }

            if ($this->dryRun) {
                echo "\nDRY RUN: no database changes made.\n";
            }
        }
    }

    // ------------------------------------------------------------------
    // Dry Run 原始資料
    // ------------------------------------------------------------------

    private function printTables(array $sets, array $groups, array $attributes, array $options): void
    {
        $db = $this->resource->getConnection();
        $entityTypeId = $this->entityTypeId();

        $this->printer->printRows(
            'eav_attribute_set',
            $sets,
            $db->fetchAll($db->select()->from($this->table('eav_attribute_set'))
                ->where('entity_type_id = ?', $entityTypeId))
        );

        $productSetIds = array_map('intval', array_column($sets, 'attribute_set_id'));
        $this->printer->printRows(
            'eav_attribute_group',
            array_values(array_filter(
                $groups,
                static fn(array $g): bool => in_array((int) $g['attribute_set_id'], $productSetIds, true)
            )),
            $db->fetchAll($db->select()->from(['g' => $this->table('eav_attribute_group')])
                ->join(['s' => $this->table('eav_attribute_set')], 's.attribute_set_id = g.attribute_set_id', [])
                ->where('s.entity_type_id = ?', $entityTypeId))
        );

        // options 另外列，這裡不重複印
        $this->printer->printRows(
            'eav_attribute',
            array_map(static fn(array $a): array => array_diff_key($a, ['options' => true]), $attributes),
            $db->fetchAll($db->select()->from($this->table('eav_attribute'))
                ->where('entity_type_id = ?', $entityTypeId))
        );

        $sourceOptions = [];
        foreach ($options as $code => $list) {
            foreach ($list as $item) {
                if ((string) ($item['value'] ?? '') === '') {
                    continue;
                }
                $sourceOptions[] = ['attribute_code' => $code, 'value' => $item['value'], 'label' => $item['label'] ?? ''];
            }
        }

        $this->printer->printRows(
            'eav_attribute_option',
            $sourceOptions,
            $db->fetchAll($db->select()->from(['o' => $this->table('eav_attribute_option')], ['option_id'])
                ->join(['a' => $this->table('eav_attribute')], 'a.attribute_id = o.attribute_id', ['attribute_code'])
                ->joinLeft(['v' => $this->table('eav_attribute_option_value')], 'v.option_id = o.option_id AND v.store_id = 0', ['value'])
                ->where('a.entity_type_id = ?', $entityTypeId)
                ->order(['a.attribute_code', 'o.sort_order', 'o.option_id']))
        );
    }

    // ------------------------------------------------------------------
    // 1. 屬性集
    // ------------------------------------------------------------------

    /** @return array<int,int|null> 舊 set ID => 新 set ID */
    private function importSets(array $sets): array
    {
        $map = [];
        $skeletonId = $this->findSetId('Default');
        if ($skeletonId === null) {
            throw new RuntimeException('Default product attribute set not found');
        }

        foreach ($sets as $set) {
            $oldId = (int) ($set['attribute_set_id'] ?? 0);
            $name = trim((string) ($set['attribute_set_name'] ?? ''));
            if ($oldId <= 0 || $name === '') {
                throw new RuntimeException('Invalid source attribute set');
            }

            $existingId = $this->findSetId($name);
            if ($existingId !== null) {
                $map[$oldId] = $existingId;
                $this->skip('AttributeSet', $name);
                continue;
            }

            if ($this->dryRun) {
                $map[$oldId] = null;
                $this->pending('AttributeSet', $name);
                continue;
            }

            $model = $this->setFactory->create();
            $model->setEntityTypeId($this->entityTypeId());
            $model->setAttributeSetName($name);
            $model->setSortOrder((int) ($set['sort_order'] ?? 0));
            $model->validate();
            $model = $this->setRepository->save($model);

            // 從 Default 複製群組與系統屬性，複製後要再存一次才會寫入
            $model->initFromSkeleton($skeletonId);
            $model = $this->setRepository->save($model);

            $map[$oldId] = (int) $model->getId();
            $this->insert('AttributeSet', $name, $map[$oldId]);
        }

        return $map;
    }

    // ------------------------------------------------------------------
    // 2. 屬性
    // ------------------------------------------------------------------

    /**
     * @return array<string,string> 由 Migration 管理的自訂屬性 code => source model（沒有時為空字串）
     *   - 新站已存在且是自訂屬性
     *   - 本次建立 / 將建立的屬性
     *   新站已存在的系統屬性不列入（屬性集與選項由模組管理）
     */
    private function importAttributes(array $attributes): array
    {
        $managed = [];

        foreach ($attributes as $attribute) {
            $code = trim((string) ($attribute['attribute_code'] ?? ''));
            if ($code === '') {
                throw new RuntimeException('Product attribute missing attribute_code');
            }

            $type = (string) ($attribute['backend_type'] ?? 'varchar');
            $input = (string) ($attribute['frontend_input'] ?? 'text');

            $existing = $this->findAttribute($code);
            if ($existing !== null) {
                // backend_type 決定值存在哪張表，不同就無法搬商品資料
                if ($existing['backend_type'] !== $type) {
                    throw new RuntimeException(
                        "Attribute {$code} exists with different backend_type: "
                        . "old {$type}, new {$existing['backend_type']}"
                    );
                }
                // frontend_input 只影響後台輸入元件，提醒即可；任一邊沒有設定（例如 Downloadable 屬性）不提醒
                $existingInput = (string) $existing['frontend_input'];
                $sourceInput = (string) ($attribute['frontend_input'] ?? '');
                if ($existingInput !== '' && $sourceInput !== '' && $existingInput !== $sourceInput) {
                    $this->warn(
                        "Attribute {$code}: frontend_input differs (old {$sourceInput}, new {$existingInput}), kept new site setting"
                    );
                }
                if ((int) $existing['is_user_defined'] === 1) {
                    $managed[$code] = trim((string) $existing['source_model'], '\\ ');
                }
                $this->skip('Attribute', $code);
                continue;
            }

            if (!in_array($type, self::ALLOWED_TYPES, true) || !in_array($input, self::ALLOWED_INPUTS, true)) {
                $this->warn("Attribute {$code}: unsupported type {$type}/{$input}");
                continue;
            }

            $models = $this->resolveModels($code, $input, $attribute);

            // 舊站由模組建立的系統屬性：新站沒有該模組，建立成自訂屬性以保留商品值
            $note = $this->bool($attribute['is_user_defined'] ?? false)
                ? ''
                : ' [system attribute in old site, created as custom]';

            if (!empty($attribute['frontend_labels'])) {
                $this->warn("Attribute {$code}: store labels not imported");
            }

            $default = $attribute['default_value'] ?? null;
            $default = $default === '' ? null : $default;

            // select / multiselect 的預設值是舊 option ID，選項對應完成後再換成新 ID
            if (in_array($input, ['select', 'multiselect'], true)) {
                if ($default !== null) {
                    $this->pendingDefaults[$code] = (string) $default;
                }
                $default = null;
            }

            if ($this->dryRun) {
                $managed[$code] = $models['source'] ?? '';
                $this->pending('Attribute', "{$code} ({$type}/{$input}){$note}");
                continue;
            }

            $label = trim((string) ($attribute['default_frontend_label'] ?? ''));
            $applyTo = $attribute['apply_to'] ?? [];

            // 不指定 group：user_defined 屬性不會自動加入所有屬性集，由 assignToSets() 處理
            $this->setup()->addAttribute(Product::ENTITY, $code, $models + [
                'type' => $type,
                'input' => $input,
                'label' => $label !== '' ? $label : $code,
                'required' => $this->bool($attribute['is_required'] ?? false),
                'user_defined' => true,
                'visible' => $this->bool($attribute['is_visible'] ?? true),
                'default' => $default,
                'unique' => $this->bool($attribute['is_unique'] ?? false),
                'note' => $attribute['note'] ?? null,
                'frontend_class' => $attribute['frontend_class'] ?? null,
                'global' => $this->scopeValue((string) ($attribute['scope'] ?? 'global')),
                'searchable' => $this->bool($attribute['is_searchable'] ?? false),
                'filterable' => (int) ($attribute['is_filterable'] ?? 0),
                'comparable' => $this->bool($attribute['is_comparable'] ?? false),
                'visible_on_front' => $this->bool($attribute['is_visible_on_front'] ?? false),
                'wysiwyg_enabled' => $this->bool($attribute['is_wysiwyg_enabled'] ?? false),
                'is_html_allowed_on_front' => $this->bool($attribute['is_html_allowed_on_front'] ?? false),
                'visible_in_advanced_search' => $this->bool($attribute['is_visible_in_advanced_search'] ?? false),
                'filterable_in_search' => $this->bool($attribute['is_filterable_in_search'] ?? false),
                'used_in_product_listing' => $this->bool($attribute['used_in_product_listing'] ?? false),
                'used_for_sort_by' => $this->bool($attribute['used_for_sort_by'] ?? false),
                'used_for_promo_rules' => $this->bool($attribute['is_used_for_promo_rules'] ?? false),
                'is_used_in_grid' => $this->bool($attribute['is_used_in_grid'] ?? false),
                'is_visible_in_grid' => $this->bool($attribute['is_visible_in_grid'] ?? false),
                'is_filterable_in_grid' => $this->bool($attribute['is_filterable_in_grid'] ?? false),
                'position' => (int) ($attribute['position'] ?? 0),
                'apply_to' => is_array($applyTo) ? implode(',', $applyTo) : (string) $applyTo,
            ]);

            $created = $this->findAttribute($code);
            if ($created === null) {
                throw new RuntimeException("Attribute {$code} was not created");
            }

            $managed[$code] = $models['source'] ?? '';
            $this->insert('Attribute', $code . $note, (int) $created['attribute_id']);
        }

        return $managed;
    }

    /**
     * 決定新屬性的 backend / source / frontend model
     *
     * 新站沒有的 class：select / multiselect 的 source 改用 Table（選項存在資料庫），
     * 其餘不指定（使用 Magento 預設），都列在 WARN
     *
     * @return array<string,string> addAttribute 用的 backend / source / frontend
     */
    private function resolveModels(string $code, string $input, array $attribute): array
    {
        $isOptionInput = in_array($input, ['select', 'multiselect'], true);
        $models = [];

        foreach (['backend_model' => 'backend', 'source_model' => 'source', 'frontend_model' => 'frontend'] as $key => $setupKey) {
            $class = trim((string) ($attribute[$key] ?? ''), '\\ ');
            if ($class === '') {
                continue;
            }
            if (in_array($class, self::STANDARD_MODELS, true) || class_exists($class)) {
                $models[$setupKey] = $class;
                continue;
            }

            if ($setupKey === 'source' && $isOptionInput) {
                $models['source'] = self::TABLE_SOURCE;
                $this->note("Attribute {$code}: {$key} {$class} does not exist in new site, replaced with Table (options imported from API)");
            } else {
                $this->warn("Attribute {$code}: {$key} {$class} does not exist in new site, Magento default used");
            }
        }

        // 舊站沒有標明時補上 Magento 預設
        if ($input === 'multiselect' && !isset($models['backend'])) {
            $models['backend'] = self::ARRAY_BACKEND;
        }
        if ($isOptionInput && !isset($models['source'])) {
            $models['source'] = self::TABLE_SOURCE;
        }
        if ($input === 'boolean' && !isset($models['source'])) {
            $models['source'] = self::BOOLEAN_SOURCE;
        }

        return $models;
    }

    // ------------------------------------------------------------------
    // 3. 屬性加入屬性集（只處理 Migration 管理的自訂屬性）
    // ------------------------------------------------------------------

    /** @param array<string,string> $managed importAttributes() 的結果 */
    private function assignToSets(array $setAttributes, array $setMap, array $managed): void
    {
        // config 未指定時使用屬性集的預設群組（新站 Default = Product Details）
        $configGroup = $this->config->get('attribute', 'attribute_group');

        foreach ($setAttributes as $oldSetId => $codes) {
            $newSetId = $setMap[(int) $oldSetId] ?? null;

            $groupId = null;
            $groupName = $configGroup !== null ? (string) $configGroup : '(default group)';
            if ($newSetId !== null) {
                $group = $this->findGroup($newSetId, $configGroup !== null ? (string) $configGroup : null);
                if ($group === null) {
                    throw new RuntimeException("Attribute group {$groupName} not found in attribute set {$newSetId}");
                }
                $groupId = (int) $group['attribute_group_id'];
                $groupName = (string) $group['attribute_group_name'];
            }

            foreach ($codes as $code) {
                if (!isset($managed[$code])) {
                    continue;
                }

                $attribute = $this->findAttribute($code);
                $label = "{$code} => set {$oldSetId}";

                if ($attribute !== null && $newSetId !== null &&
                    $this->isInSet((int) $attribute['attribute_id'], $newSetId)) {
                    $this->skip('SetAttribute', $label);
                    continue;
                }

                if ($this->dryRun) {
                    $this->pending('SetAttribute', "{$label} / {$groupName}");
                    continue;
                }

                if ($attribute === null || $newSetId === null) {
                    throw new RuntimeException("Cannot assign {$code} to attribute set {$oldSetId}");
                }

                $this->setup()->addAttributeToSet(
                    $this->entityTypeId(),
                    $newSetId,
                    $groupId,
                    (int) $attribute['attribute_id']
                );
                $this->insert('SetAttribute', "{$label} / {$groupName}", 0);
            }
        }
    }

    // ------------------------------------------------------------------
    // 4. 選項（Migration 管理、選項存在資料庫的 select / multiselect）
    //
    //    第一輪：mappings/attribute_options.json 有對應的舊 option ID → 名稱不同就更新 Admin 名稱
    //    第二輪：其餘選項用 Admin 名稱比對 → 都找不到才新增
    //    分兩輪處理，改名不會受選項順序影響
    //
    //    舊 source model 在新站不存在、且選項 value 是代碼（例如 AstralWeb ProductTag 的 LE-特價1212）：
    //    value 當 Admin 名稱（不重複），舊 label 寫入各 Store View 的選項名稱（前台文字）
    // ------------------------------------------------------------------

    /** @param array<string,string> $managed importAttributes() 的結果 */
    private function importOptions(array $attributes, array $options, array $managed): void
    {
        $byCode = array_column($attributes, null, 'attribute_code');
        $optionMap = $this->mapStore->load('attribute_options');

        foreach ($options as $code => $sourceOptions) {
            $code = (string) $code;
            $useValue = $this->usesValueAsLabel($byCode[$code] ?? [], $sourceOptions);

            // 非 Table 的 source model：選項由程式產生，不存在資料庫
            if (!isset($managed[$code]) ||
                ($managed[$code] !== '' && $managed[$code] !== self::TABLE_SOURCE)) {
                continue;
            }

            $attribute = $this->findAttribute($code);
            [$labels, $idLabels] = $attribute !== null
                ? $this->optionIndex((int) $attribute['attribute_id'])
                : [[], []];

            $items = [];
            $displays = [];  // 舊 value => 舊 label（$useValue 時寫入 Store View）
            $position = 0;
            foreach ($sourceOptions as $sourceOption) {
                $value = (string) ($sourceOption['value'] ?? '');
                $label = trim((string) ($sourceOption['label'] ?? ''));
                if ($value === '' || $label === '') {
                    continue;
                }
                $displays[$value] = $label;
                $items[] = [
                    'value' => $value,
                    'label' => $useValue ? trim($value) : $label,
                    'position' => ++$position,
                ];
            }

            $savedMap = $optionMap[$code] ?? [];
            $resolved = [];  // 舊 option ID => 新 option ID
            $toInsert = [];  // 名稱比對也找不到的選項
            $aliases = [];   // 舊站名稱只差大小寫的選項：舊 option ID => 合併到的舊 option ID
            $counts = ['insert' => 0, 'update' => 0, 'skip' => 0];

            // 每個新選項被幾個舊 option ID 對應（只差大小寫而合併的選項會共用）
            $sharedCount = [];
            foreach ($items as $item) {
                $mappedId = (int) ($savedMap[$item['value']] ?? 0);
                if (isset($idLabels[$mappedId])) {
                    $sharedCount[$mappedId] = ($sharedCount[$mappedId] ?? 0) + 1;
                }
            }

            // 第一輪：舊 option ID 對應
            foreach ($items as $i => $item) {
                $mappedId = (int) ($savedMap[$item['value']] ?? 0);
                if (!isset($idLabels[$mappedId])) {
                    continue; // 沒有對應，或對應的選項已在新站刪除 → 第二輪
                }

                $oldLabel = $idLabels[$mappedId];
                $newLabel = $item['label'];
                $oldKey = $this->labelKey($oldLabel);
                $newKey = $this->labelKey($newLabel);

                // 合併的選項不改名（避免多個舊 ID 輪流改名）；
                // 舊站改名後已不只差大小寫 → 不再合併，交給第二輪重新比對
                if ($sharedCount[$mappedId] > 1) {
                    if ($oldKey !== $newKey) {
                        continue;
                    }
                    unset($items[$i]);
                    $resolved[$item['value']] = $mappedId;
                    $counts['skip']++;
                    continue;
                }

                unset($items[$i]);
                $resolved[$item['value']] = $mappedId;

                if ($oldLabel === $newLabel) {
                    $counts['skip']++;
                    continue;
                }

                $usedBy = array_diff($labels[$newKey] ?? [], [$mappedId]);
                if ($usedBy !== []) {
                    $this->warn(
                        "Option {$code}: cannot rename option {$mappedId} \"{$oldLabel}\" to \"{$newLabel}\", "
                        . 'label already used by option ' . implode(', ', $usedBy)
                    );
                    continue;
                }

                $counts['update']++;
                $message = "{$code} option {$mappedId}: \"{$oldLabel}\" => \"{$newLabel}\"";
                if ($this->dryRun) {
                    echo "[WOULD UPDATE] AttributeOption: {$message}\n";
                } else {
                    $this->renameOption($mappedId, $newLabel);
                    echo "[UPDATE] AttributeOption: {$message}\n";
                    $this->logger->update('AttributeOption', $code, $message);
                }

                // 更新索引，第二輪的名稱比對才會用到新名稱
                $labels[$oldKey] = array_values(array_diff($labels[$oldKey], [$mappedId]));
                if ($labels[$oldKey] === []) {
                    unset($labels[$oldKey]);
                }
                $labels[$newKey][] = $mappedId;
                $idLabels[$mappedId] = $newLabel;
            }

            // 第二輪：Admin 名稱比對（不分大小寫，與 Magento 判斷重複的方式一致）
            $seen = [];     // Admin 名稱（完全相同）=> 舊 option ID
            $seenKey = [];  // Admin 名稱（不分大小寫）=> 第一個舊 option ID
            foreach ($items as $item) {
                $value = $item['value'];
                $label = $item['label'];
                $key = $this->labelKey($label);

                if (isset($seen[$label])) {
                    throw new RuntimeException("Option {$code}: duplicate Admin label '{$label}' (old IDs {$seen[$label]}, {$value}); manual mapping required");
                }
                $seen[$label] = $value;

                // 舊站名稱只差大小寫：Magento 不允許並存，合併到第一個
                if (isset($seenKey[$key])) {
                    $aliases[$value] = $seenKey[$key];
                    $counts['skip']++;
                    $this->note("Option {$code}: \"{$label}\" (old ID {$value}) differs only in case from old ID {$seenKey[$key]}, merged into the same option");
                    continue;
                }
                $seenKey[$key] = $value;

                $ids = $labels[$key] ?? [];
                if (count($ids) > 1) {
                    throw new RuntimeException("Ambiguous duplicate option label {$code}: {$label}");
                }
                if (count($ids) === 1) {
                    $claimedBy = array_search($ids[0], $resolved, true);
                    if ($claimedBy !== false) {
                        // 名稱完全相同 = 舊站重複名稱，需要人工確認；只差大小寫 → 合併
                        if ($idLabels[$ids[0]] === $label) {
                            throw new RuntimeException(
                                "Option {$code}: '{$label}' (old ID {$value}) matches option {$ids[0]}, "
                                . "which is already mapped to old ID {$claimedBy}; manual mapping required"
                            );
                        }
                        $this->note("Option {$code}: \"{$label}\" (old ID {$value}) differs only in case from option {$ids[0]} \"{$idLabels[$ids[0]]}\" (old ID {$claimedBy}), merged into the same option");
                    }
                    $resolved[$value] = $ids[0];
                    $counts['skip']++;
                    continue;
                }

                $toInsert[] = $item;
            }

            if (!$this->dryRun) {
                foreach ($toInsert as $item) {
                    $option = $this->optionFactory->create();
                    $option->setLabel($item['label']);
                    $option->setSortOrder($item['position']);
                    $this->optionManagement->add(Product::ENTITY, $code, $option);
                }

                // 新增的選項以名稱取得新 option ID
                if ($toInsert !== []) {
                    [$labels] = $this->optionIndex((int) $this->findAttribute($code)['attribute_id']);
                    foreach ($toInsert as $item) {
                        $newIds = $labels[$this->labelKey($item['label'])] ?? [];
                        if (count($newIds) !== 1) {
                            throw new RuntimeException("Option {$code}/{$item['label']} not found after import");
                        }
                        $resolved[$item['value']] = $newIds[0];
                    }
                }
            }

            // 合併的舊 option ID 對應到同一個新選項
            foreach ($aliases as $value => $firstValue) {
                if (isset($resolved[$firstValue])) {
                    $resolved[$value] = $resolved[$firstValue];
                }
            }

            // 前台文字寫入各 Store View（dry run 只計算已存在的選項；新增的選項本身已計入 insert）
            $storeLabels = $useValue ? $this->syncStoreLabels($code, $resolved, $displays) : 0;

            $counts['insert'] = count($toInsert);
            $this->stats['skip'] += $counts['skip'];
            if ($this->dryRun) {
                $this->stats['pending'] += $counts['insert'] + $counts['update'] + $storeLabels;
            } else {
                $this->stats['insert'] += $counts['insert'];
                $this->stats['update'] += $counts['update'] + $storeLabels;
            }

            $summary = "insert {$counts['insert']}, update {$counts['update']}, skip {$counts['skip']}"
                . ($useValue ? ", store labels {$storeLabels} (Admin label = old value)" : '');
            echo '[' . ($this->dryRun ? 'WOULD SYNC' : 'SYNC') . "] AttributeOption: {$code} {$summary}\n";

            if ($this->dryRun) {
                continue;
            }

            if ($counts['insert'] > 0 || $counts['update'] > 0 || $storeLabels > 0) {
                $this->logger->insert('AttributeOption', $code, $summary);
            } elseif ($counts['skip'] > 0) {
                $this->logger->skip('AttributeOption', $code, "Already exists: {$counts['skip']}");
            }

            $optionMap[$code] = $resolved;
            // 每個 Attribute 完成後立即保存，避免中途失敗遺失對照
            $this->mapStore->save('attribute_options', $optionMap);

            $this->applyDefault($code, $resolved);
        }

        if (!$this->dryRun) {
            echo 'Option mapping saved: ' . $this->mapStore->path('attribute_options') . PHP_EOL;
        }
    }

    /**
     * 選項是否改用舊 value 當 Admin 名稱
     *
     * 條件：舊 source model 在新站不存在（已改用 Table），且所有選項 value 都不是數字 ID。
     * 這類模組的 value 是不重複的代碼，label 是前台文字、可能重複，不能當 Admin 名稱。
     */
    private function usesValueAsLabel(array $attribute, array $sourceOptions): bool
    {
        $source = trim((string) ($attribute['source_model'] ?? ''), '\\ ');
        if ($source === '' || in_array($source, self::STANDARD_MODELS, true) || class_exists($source)) {
            return false;
        }

        foreach ($sourceOptions as $sourceOption) {
            $value = trim((string) ($sourceOption['value'] ?? ''));
            if ($value !== '' && ctype_digit($value)) {
                return false;
            }
        }

        return true;
    }

    /**
     * 各 Store View 的選項名稱設為舊站前台文字（舊 label），已相同的不動
     *
     * @param array<string,int> $resolved 舊 value => 新 option ID
     * @param array<string,string> $displays 舊 value => 舊 label
     * @return int 需要寫入的選項數
     */
    private function syncStoreLabels(string $code, array $resolved, array $displays): int
    {
        if ($resolved === []) {
            return 0;
        }

        $db = $this->resource->getConnection();
        $storeIds = array_map('intval', $db->fetchCol(
            $db->select()->from($this->table('store'), ['store_id'])->where('store_id > ?', 0)
        ));
        if ($storeIds === []) {
            return 0;
        }

        $table = $this->table('eav_attribute_option_value');
        $current = [];
        $rows = $db->fetchAll(
            $db->select()->from($table, ['value_id', 'option_id', 'store_id', 'value'])
                ->where('option_id IN (?)', array_values($resolved))
                ->where('store_id IN (?)', $storeIds)
        );
        foreach ($rows as $row) {
            $current[(int) $row['option_id']][(int) $row['store_id']] = $row;
        }

        $changed = 0;
        foreach ($resolved as $oldValue => $optionId) {
            $display = $displays[(string) $oldValue] ?? null;
            if ($display === null) {
                continue;
            }

            $dirty = false;
            foreach ($storeIds as $storeId) {
                $row = $current[$optionId][$storeId] ?? null;
                if ($row !== null && trim((string) $row['value']) === $display) {
                    continue;
                }
                $dirty = true;
                if ($this->dryRun) {
                    continue;
                }
                if ($row !== null) {
                    $db->update($table, ['value' => $display], ['value_id = ?' => (int) $row['value_id']]);
                } else {
                    $db->insert($table, ['option_id' => $optionId, 'store_id' => $storeId, 'value' => $display]);
                }
            }

            if ($dirty) {
                $changed++;
            }
        }

        return $changed;
    }

    /** 只更新 Admin（store 0）名稱，保留新站的 Store View 名稱與排序 */
    private function renameOption(int $optionId, string $label): void
    {
        $db = $this->resource->getConnection();
        $updated = $db->update(
            $this->table('eav_attribute_option_value'),
            ['value' => $label],
            ['option_id = ?' => $optionId, 'store_id = ?' => 0]
        );
        if ($updated !== 1) {
            throw new RuntimeException("Option {$optionId}: Admin label not updated");
        }
    }

    /**
     * 本次建立的 select / multiselect 屬性：舊站預設值（舊 option ID）換成新 option ID
     *
     * @param array<string,int> $resolved 舊 option ID => 新 option ID
     */
    private function applyDefault(string $code, array $resolved): void
    {
        if (!isset($this->pendingDefaults[$code])) {
            return;
        }

        $newIds = [];
        foreach (explode(',', $this->pendingDefaults[$code]) as $oldId) {
            $oldId = trim($oldId);
            if ($oldId === '') {
                continue;
            }
            if (!isset($resolved[$oldId])) {
                $this->warn("Attribute {$code}: default option {$oldId} not found, default value left empty");
                return;
            }
            $newIds[] = $resolved[$oldId];
        }

        if ($newIds !== []) {
            $this->setup()->updateAttribute(Product::ENTITY, $code, 'default_value', implode(',', $newIds));
        }
        unset($this->pendingDefaults[$code]);
    }

    // ------------------------------------------------------------------
    // 查詢（直接查 DB，避免 EavSetup 快取「不存在」的結果）
    // ------------------------------------------------------------------

    private function entityTypeId(): int
    {
        if ($this->entityTypeId === null) {
            $db = $this->resource->getConnection();
            $this->entityTypeId = (int) $db->fetchOne(
                $db->select()->from($this->table('eav_entity_type'), ['entity_type_id'])
                    ->where('entity_type_code = ?', Product::ENTITY)
            );
            if ($this->entityTypeId <= 0) {
                throw new RuntimeException('Product entity type not found');
            }
        }
        return $this->entityTypeId;
    }

    private function findSetId(string $name): ?int
    {
        $db = $this->resource->getConnection();
        $id = $db->fetchOne(
            $db->select()->from($this->table('eav_attribute_set'), ['attribute_set_id'])
                ->where('entity_type_id = ?', $this->entityTypeId())
                ->where('attribute_set_name = ?', $name)
        );
        return $id === false ? null : (int) $id;
    }

    /** 依名稱找群組；名稱為 null 時取屬性集的預設群組 */
    private function findGroup(int $setId, ?string $name): ?array
    {
        $db = $this->resource->getConnection();
        $select = $db->select()
            ->from($this->table('eav_attribute_group'), ['attribute_group_id', 'attribute_group_name'])
            ->where('attribute_set_id = ?', $setId);

        if ($name !== null) {
            $select->where('attribute_group_name = ?', $name);
        } else {
            $select->where('default_id = ?', 1);
        }

        $row = $db->fetchRow($select);
        return $row === false ? null : $row;
    }

    private function findAttribute(string $code): ?array
    {
        $db = $this->resource->getConnection();
        $row = $db->fetchRow(
            $db->select()->from(
                $this->table('eav_attribute'),
                ['attribute_id', 'backend_type', 'frontend_input', 'source_model', 'is_user_defined']
            )
                ->where('entity_type_id = ?', $this->entityTypeId())
                ->where('attribute_code = ?', $code)
        );
        return $row === false ? null : $row;
    }

    private function isInSet(int $attributeId, int $setId): bool
    {
        $db = $this->resource->getConnection();
        return $db->fetchOne(
            $db->select()->from($this->table('eav_entity_attribute'), ['entity_attribute_id'])
                ->where('attribute_set_id = ?', $setId)
                ->where('attribute_id = ?', $attributeId)
        ) !== false;
    }

    /**
     * 新站選項索引
     *
     * @return array{0: array<string,int[]>, 1: array<int,string>}
     *   [labelKey(Admin 名稱) => option IDs, option ID => Admin 名稱]
     */
    private function optionIndex(int $attributeId): array
    {
        $db = $this->resource->getConnection();
        $rows = $db->fetchAll(
            $db->select()->from(['o' => $this->table('eav_attribute_option')], ['option_id'])
                ->join(['v' => $this->table('eav_attribute_option_value')], 'v.option_id = o.option_id', ['value'])
                ->where('o.attribute_id = ?', $attributeId)
                ->where('v.store_id = ?', 0)
        );

        $labels = [];
        $idLabels = [];
        foreach ($rows as $row) {
            $label = trim((string) $row['value']);
            $labels[$this->labelKey($label)][] = (int) $row['option_id'];
            $idLabels[(int) $row['option_id']] = $label;
        }
        return [$labels, $idLabels];
    }

    /** 選項名稱比對用的 key：不分大小寫，與 Magento AbstractSource::getOptionId() 一致 */
    private function labelKey(string $label): string
    {
        return mb_strtolower(trim($label), 'UTF-8');
    }

    private function table(string $name): string
    {
        return $this->resource->getTableName($name);
    }

    private function setup(): \Magento\Eav\Setup\EavSetup
    {
        return $this->eavSetupFactory->create(['setup' => $this->moduleDataSetup]);
    }

    private function scopeValue(string $scope): int
    {
        return match ($scope) {
            'global' => 1,
            'website' => 2,
            'store' => 0,
            default => throw new RuntimeException("Unsupported attribute scope: {$scope}"),
        };
    }

    private function bool(mixed $value): bool
    {
        return filter_var($value, FILTER_VALIDATE_BOOLEAN);
    }

    // ------------------------------------------------------------------
    // 輸出 / Log
    // ------------------------------------------------------------------

    private function skip(string $type, string $code): void
    {
        echo "[SKIP] {$type}: {$code}\n";
        $this->stats['skip']++;
        if (!$this->dryRun) {
            $this->logger->skip($type, $code);
        }
    }

    private function insert(string $type, string $code, int $id): void
    {
        echo "[INSERT] {$type}: {$code}" . ($id > 0 ? " => {$id}" : '') . "\n";
        $this->logger->insert($type, $code, $id > 0 ? "Created ID: {$id}" : 'Created');
        $this->stats['insert']++;
    }

    private function pending(string $type, string $code): void
    {
        echo "[WOULD INSERT] {$type}: {$code}\n";
        $this->stats['pending']++;
    }

    private function note(string $message): void
    {
        echo "[NOTE] {$message}\n";
        $this->notes[] = $message;
        if (!$this->dryRun) {
            $this->logger->insert('Note', $message, 'Handled automatically');
        }
    }

    private function warn(string $message): void
    {
        echo "[WARN] {$message}\n";
        $this->warnings[] = $message;
        $this->stats['warning']++;
        if (!$this->dryRun) {
            $this->logger->skip('Warning', $message, 'Not imported');
        }
    }
}
