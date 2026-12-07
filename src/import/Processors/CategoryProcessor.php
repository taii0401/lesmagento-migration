<?php

declare(strict_types=1);

use Magento\Catalog\Model\Category;
use Magento\Catalog\Model\CategoryFactory;
use Magento\Catalog\Model\ResourceModel\Category as CategoryResource;
use Magento\Catalog\Model\ResourceModel\Category\CollectionFactory as CategoryCollectionFactory;
use Magento\Eav\Setup\EavSetupFactory;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Setup\ModuleDataSetupInterface;

require_once dirname(__DIR__) . '/MigrationMapStore.php';

/**
 * 商品分類同步（Admin / 預設值）
 *
 * - Root Catalog（ID 1）直接對應新站 ID 1；根分類對應由 StoreViewProcessor 依 Store Group 寫入
 * - 所有分類以 mappings/categories.json 的舊 ID => 新 ID 辨識
 * - 沒有 Mapping 時不自動認領同名分類：偵測到新站既有、未對應的同名分類就中止，由人工確認 Mapping
 * - 已對應的分類：舊站搬移 → 新站跟著搬移；ID 以外的欄位與舊站不同 → 更新
 * - 新站缺少的分類屬性：依舊站屬性定義自動建立
 * - 舊分類 ID => 新分類 ID 存到 mappings/categories.json，供商品匯入使用
 */
class CategoryProcessor
{
    /** 不複製的 custom_attributes：系統計算欄位，或內容是新站不存在的 ID */
    private const SKIP_ATTRIBUTES = [
        'path', 'children_count', 'url_path', 'level', 'position', 'all_children', 'children',
        'landing_page',
    ];

    /** 舊站沒有值時也不清空的欄位（必填或由 Magento 管理） */
    private const NEVER_CLEAR = ['name', 'is_active', 'include_in_menu', 'url_key'];

    private const TABLE_SOURCE = 'Magento\Eav\Model\Entity\Attribute\Source\Table';
    private const BOOLEAN_SOURCE = 'Magento\Eav\Model\Entity\Attribute\Source\Boolean';
    private const ARRAY_BACKEND = 'Magento\Eav\Model\Entity\Attribute\Backend\ArrayBackend';

    private const ALLOWED_TYPES = ['varchar', 'int', 'text', 'decimal', 'datetime'];
    private const ALLOWED_INPUTS = ['text', 'textarea', 'select', 'multiselect', 'boolean', 'date', 'datetime', 'image', 'price', 'weight', 'hidden'];

    private MigrationConfig $config;
    private MigrationPrinter $printer;
    private MigrationLogger $logger;
    private MigrationMapStore $mapStore;
    private bool $dryRun = true;
    private array $stats = ['insert' => 0, 'update' => 0, 'skip' => 0, 'pending' => 0, 'warning' => 0, 'error' => 0];
    private array $warnings = [];
    private array $notes = [];

    /** @var array<string,array> 舊站分類屬性定義（attribute_code => /V1/categories/attributes 的資料） */
    private array $attributeDefinitions = [];

    /** @var array<int,string> 新分類 ID => path */
    private array $pathCache = [];
    /** @var array<string,array>|null 新站分類屬性 code => [attribute_id, is_user_defined, source_model, frontend_input] */
    private ?array $categoryAttributes = null;
    /** @var array<string,bool> dry run 中將會建立的分類屬性 */
    private array $pendingAttributes = [];
    /** @var array<string,array<string,int>|null> 自訂 select 屬性：舊 option ID => 新 option ID（null = 不需對應） */
    private array $optionMaps = [];

    public function __construct(
        private ResourceConnection $resource,
        private CategoryFactory $categoryFactory,
        private CategoryResource $categoryResource,
        private CategoryCollectionFactory $categoryCollectionFactory,
        private EavSetupFactory $eavSetupFactory,
        private ModuleDataSetupInterface $moduleDataSetup
    ) {
        $this->logger = new MigrationLogger();
        $this->mapStore = new MigrationMapStore();
    }

    public function setConfig(MigrationConfig $config): void
    {
        $this->config = $config;
    }

    public function setPrinter(MigrationPrinter $printer): void
    {
        $this->printer = $printer;
    }

    public function setDryRun(bool $dryRun): void
    {
        $this->dryRun = $dryRun;
    }

    /**
     * @param array $categories 舊站分類（categories/list + is_active）
     * @param array<string,array> $attributeDefinitions 舊站分類屬性定義，key 為 attribute_code
     */
    public function process(array $categories, array $attributeDefinitions = []): void
    {
        if (!isset($this->config, $this->printer)) {
            throw new RuntimeException('CategoryProcessor is not initialized');
        }

        $this->attributeDefinitions = $attributeDefinitions;

        if ($this->dryRun) {
            $this->printTables($categories);
        }

        echo "\n=== Category Migration" . ($this->dryRun ? ' (DRY RUN)' : '') . " ===\n";

        // 舊 ID => 新 ID（dry run 尚未建立時為 null）
        $map = $this->mapStore->load('categories');

        $map[1] = 1;

        try {
            $this->importCategories($categories, $map);
        } catch (Throwable $e) {
            $this->stats['error']++;
            if (!$this->dryRun) {
                $this->logger->error('CategoryMigration', 'execution', $e->getMessage());
            }
            throw $e;
        } finally {
            // 中途失敗也保存已建立的對應，重跑時可接續
            if (!$this->dryRun) {
                $this->mapStore->save(
                    'categories',
                    array_filter($map, static fn(?int $id): bool => $id !== null)
                );
                echo "\nCategory mapping saved: " . $this->mapStore->path('categories') . PHP_EOL;
            }

            echo "\n=== Category Migration Summary ===\n";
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
                echo "\nWarnings:\n";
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

    private function printTables(array $categories): void
    {
        // API 欄位名稱保留原樣（例如 id、custom_attributes）
        // DB 欄位名稱也保留原樣（例如 entity_id、parent_id、path）
        $db = $this->resource->getConnection();
        $newRows = $db->fetchAll(
            $db->select()
                ->from($this->resource->getTableName('catalog_category_entity'))
                ->order('level ASC')
                ->order('entity_id ASC')
        );

        $this->printer->printRows(
            'catalog_category_entity',
            $categories,
            $newRows
        );
    }

    // ------------------------------------------------------------------
    // 匯入 / 同步
    // ------------------------------------------------------------------

    /** @param array<int,int|null> $map */
    private function importCategories(array $categories, array &$map): void
    {
        // 上層一定先處理
        usort($categories, static fn(array $a, array $b): int =>
            [(int) $a['level'], (int) ($a['position'] ?? 0), (int) $a['id']]
            <=> [(int) $b['level'], (int) ($b['position'] ?? 0), (int) $b['id']]);

        // 已對應的新分類 ID（碰撞檢查時，這些是同步建立的分類，不是新站手動建立的）
        $mappedNewIds = [];
        foreach ($map as $newId) {
            if ($newId !== null) {
                $mappedNewIds[(int) $newId] = true;
            }
        }

        $imageCount = 0;
        $landingCount = 0;

        foreach ($categories as $category) {
            $oldId = (int) $category['id'];
            if ($oldId === 1) {
                continue;
            }

            $oldParentId = (int) ($category['parent_id'] ?? 0);
            $name = trim((string) ($category['name'] ?? ''));
            $urlKey = $this->customAttribute($category, 'url_key');
            $label = "{$oldId} {$name}";

            if ($name === '') {
                throw new RuntimeException("Category {$oldId} has no name");
            }
            if (!array_key_exists($oldParentId, $map)) {
                throw new RuntimeException("Category {$oldId}: parent {$oldParentId} not processed");
            }

            if ($this->customAttribute($category, 'image') !== null) {
                $imageCount++;
            }
            if ($this->customAttribute($category, 'landing_page') !== null) {
                $landingCount++;
            }

            $newParentId = $map[$oldParentId];
            if ($newParentId === null && !$this->dryRun) {
                throw new RuntimeException("Category {$oldId}: parent {$oldParentId} was not created");
            }

            // 有 Mapping 時只使用來源 ID 辨識，不能以 name / url_key 重新認領
            if (array_key_exists($oldId, $map) && $map[$oldId] !== null) {
                $existingId = (int) $map[$oldId];
                if (!$this->categoryExists($existingId)) {
                    throw new RuntimeException("Category mapping invalid: {$oldId} => {$existingId} (not found in new site)");
                }

                if ($newParentId === null) {
                    // dry run：上層尚未建立，無法比對
                    $this->skip('Category', "{$label} => {$existingId} (parent pending)");
                    continue;
                }

                $this->syncCategory($existingId, $category, (int) $newParentId, $label);
                continue;
            }

            // 沒有 Mapping 但新站有未對應的同名 / 同 url_key 分類時，禁止自動綁定或重複建立
            if ($newParentId !== null) {
                $candidateId = $this->findChild((int) $newParentId, $name, $urlKey, $mappedNewIds);
                if ($candidateId !== null) {
                    throw new RuntimeException(
                        "Category {$oldId} ({$name}) has no ID mapping, "
                        . "but candidate {$candidateId} exists under parent {$newParentId}. "
                        . 'Verify it and add an explicit entry to mappings/categories.json.'
                    );
                }
            }

            if ($this->dryRun) {
                $this->desiredValues($category); // 檢查屬性（缺少的屬性會列出 WOULD CREATE）
                $map[$oldId] = null;
                $this->pending('Category', $label);
                continue;
            }

            $map[$oldId] = $this->createCategory($category, (int) $newParentId, $name);
            $mappedNewIds[$map[$oldId]] = true;
            // 每新增一筆就保存 Mapping，避免中斷後遺失已建立的 ID
            $this->mapStore->save('categories', array_filter(
                $map,
                static fn(?int $id): bool => $id !== null
            ));
            $this->insert('Category', $label, $map[$oldId]);
        }

        if ($imageCount > 0) {
            $this->warn(
                "{$imageCount} source categories reference images; "
                . "image paths are synced, but physical image files are not migrated yet."
            );
        }
        if ($landingCount > 0) {
            $this->warn("{$landingCount} categories use a CMS block (landing_page); CMS block IDs differ, left empty");
        }
    }

    private function createCategory(array $source, int $parentId, string $name): int
    {
        $model = $this->categoryFactory->create();
        $model->setStoreId(0);
        $model->setAttributeSetId($model->getDefaultAttributeSetId());
        $model->setParentId($parentId);
        $model->setPath($this->categoryPath($parentId));

        foreach ($this->desiredValues($source) as $code => $value) {
            $model->setData($code, $value);
        }

        try {
            $this->categoryResource->save($model);
        } catch (Throwable $e) {
            throw new RuntimeException(
                "Category {$source['id']} {$name}: " . $e->getMessage(),
                0,
                $e
            );
        }

        $newId = (int) $model->getId();
        if ($newId <= 0) {
            throw new RuntimeException("Category {$source['id']} {$name} was not assigned an ID");
        }

        $this->pathCache[$newId] = (string) $model->getPath();

        return $newId;
    }

    /**
     * 已對應的分類：上層不同就搬移，ID 以外的欄位不同就更新
     */
    private function syncCategory(int $newId, array $source, int $newParentId, string $label): void
    {
        $category = $this->loadCategory($newId);
        $changes = [];

        // 1. 搬移
        $currentParentId = (int) $category->getParentId();
        if ($currentParentId !== $newParentId) {
            $changes[] = "parent {$currentParentId} => {$newParentId}";
            if (!$this->dryRun) {
                try {
                    $category->move($newParentId, null);
                } catch (Throwable $e) {
                    throw new RuntimeException("Category {$label} => {$newId}: move failed: " . $e->getMessage(), 0, $e);
                }
                // 整棵子樹的 path 已改變
                $this->pathCache = [];
                $category = $this->loadCategory($newId);
            }
        }

        // 2. 欄位
        $desired = $this->desiredValues($source);
        $updates = [];
        foreach ($desired as $code => $value) {
            if ($this->normalize($category->getData($code)) !== $this->normalize($value)) {
                $updates[$code] = $value;
            }
        }

        // 舊站已清空的欄位（API 不回傳沒有值的 custom_attributes）
        foreach ($this->clearableCodes() as $code) {
            if (array_key_exists($code, $desired)) {
                continue;
            }
            $current = $this->normalize($category->getData($code));
            if ($current !== '' && $current !== '0') {
                $updates[$code] = null;
            }
        }

        foreach (array_keys($updates) as $code) {
            $changes[] = $code;
        }

        if ($changes === []) {
            $this->skip('Category', "{$label} => {$newId}");
            return;
        }

        $summary = "{$label} => {$newId}: " . implode(', ', $changes);

        if ($this->dryRun) {
            echo "[WOULD UPDATE] Category: {$summary}\n";
            $this->stats['pending']++;
            return;
        }

        if ($updates !== []) {
            foreach ($updates as $code => $value) {
                $category->setData($code, $value);
            }
            // url_key 改變時保留舊網址的 301 轉址
            $category->setData('save_rewrites_history', true);

            try {
                $this->categoryResource->save($category);
            } catch (Throwable $e) {
                throw new RuntimeException("Category {$label} => {$newId}: " . $e->getMessage(), 0, $e);
            }
        }

        echo "[UPDATE] Category: {$summary}\n";
        $this->logger->update('Category', "{$label} => {$newId}", implode(', ', $changes));
        $this->stats['update']++;
    }

    /**
     * 舊站分類要寫入新站的欄位（ID、上層、系統計算欄位除外）
     *
     * @return array<string,mixed> attribute code => 值
     */
    private function desiredValues(array $source): array
    {
        $values = [
            'name' => trim((string) ($source['name'] ?? '')),
            'is_active' => (int) (bool) ($source['is_active'] ?? false),
            'include_in_menu' => (int) (bool) ($source['include_in_menu'] ?? true),
            'position' => (int) ($source['position'] ?? 0),
        ];

        $available = $source['available_sort_by'] ?? null;
        if ($available !== null && $available !== [] && $available !== '') {
            $values['available_sort_by'] = $available;
        }

        foreach ($source['custom_attributes'] ?? [] as $attribute) {
            $code = (string) ($attribute['attribute_code'] ?? '');

            // 由 Magento 重新計算，或內容是新站不存在的 ID
            if ($code === '' || in_array($code, self::SKIP_ATTRIBUTES, true)) {
                continue;
            }

            // 舊站有欄位，新站卻沒有：依舊站定義建立
            if (!$this->ensureCategoryAttribute($code)) {
                continue;
            }

            $values[$code] = $this->mapOptionValue($code, $attribute['value'] ?? null);
        }

        return $values;
    }

    /** 舊站沒有值時要清空的分類屬性：舊站有定義、新站存在、可由使用者編輯 */
    private function clearableCodes(): array
    {
        $codes = [];
        foreach (array_keys($this->attributeDefinitions) as $code) {
            if (in_array($code, self::SKIP_ATTRIBUTES, true) ||
                in_array($code, self::NEVER_CLEAR, true) ||
                !isset($this->categoryAttributes()[$code])) {
                continue;
            }
            $codes[] = $code;
        }
        return $codes;
    }

    /** 比對用：null / '' 相同，bool 轉 0 / 1，陣列轉逗號字串 */
    private function normalize(mixed $value): string
    {
        if ($value === null) {
            return '';
        }
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }
        if (is_array($value)) {
            return implode(',', array_map(fn($v): string => $this->normalize($v), $value));
        }
        return trim((string) $value);
    }

    // ------------------------------------------------------------------
    // 分類屬性：新站缺少時依舊站定義建立
    // ------------------------------------------------------------------

    /**
     * 確認分類屬性存在，不存在就依舊站定義建立
     *
     * @return bool 屬性存在（dry run：將會建立也算）
     */
    private function ensureCategoryAttribute(string $code): bool
    {
        if (isset($this->categoryAttributes()[$code]) || isset($this->pendingAttributes[$code])) {
            return true;
        }

        $definition = $this->attributeDefinitions[$code] ?? null;
        if ($definition === null) {
            throw new RuntimeException("Category attribute {$code} is missing in new site and has no definition from old site API");
        }

        $type = (string) ($definition['backend_type'] ?? 'varchar');
        $input = (string) ($definition['frontend_input'] ?? 'text');
        if (!in_array($type, self::ALLOWED_TYPES, true) || !in_array($input, self::ALLOWED_INPUTS, true)) {
            throw new RuntimeException("Category attribute {$code}: unsupported type {$type}/{$input}");
        }

        $models = $this->resolveModels($code, $input, $definition);

        // Table 選項：以舊站 Admin 名稱建立
        $optionLabels = [];
        if (($models['source'] ?? '') === self::TABLE_SOURCE) {
            foreach ($definition['options'] ?? [] as $option) {
                $label = trim((string) ($option['label'] ?? ''));
                if ((string) ($option['value'] ?? '') !== '' && $label !== '') {
                    $optionLabels[] = $label;
                }
            }
        }

        $note = $this->bool($definition['is_user_defined'] ?? false) ? '' : ' [system attribute in old site, created as custom]';

        if ($this->dryRun) {
            $this->pendingAttributes[$code] = true;
            echo "[WOULD CREATE] CategoryAttribute: {$code} ({$type}/{$input}){$note}\n";
            $this->stats['pending']++;
            return true;
        }

        $label = trim((string) ($definition['default_frontend_label'] ?? ''));
        $attributeData = $models + [
            'type' => $type,
            'input' => $input,
            'label' => $label !== '' ? $label : $code,
            'required' => false, // 既有分類沒有值，設為必填會導致分類無法儲存
            'user_defined' => true,
            'visible' => $this->bool($definition['is_visible'] ?? true),
            'global' => $this->scopeValue((string) ($definition['scope'] ?? 'store')),
            'wysiwyg_enabled' => $this->bool($definition['is_wysiwyg_enabled'] ?? false),
            'is_html_allowed_on_front' => $this->bool($definition['is_html_allowed_on_front'] ?? false),
            'sort_order' => (int) ($definition['position'] ?? 0),
            'group' => 'General Information',
        ];
        if ($optionLabels !== []) {
            $attributeData['option'] = ['values' => $optionLabels];
        }

        $this->setup()->addAttribute(Category::ENTITY, $code, $attributeData);

        $this->categoryAttributes = null;
        if (!isset($this->categoryAttributes()[$code])) {
            throw new RuntimeException("Failed to create Category Attribute: {$code}");
        }

        echo "[INSERT] CategoryAttribute: {$code} ({$type}/{$input}){$note}\n";
        $this->logger->insert('CategoryAttribute', $code, "Created ({$type}/{$input}){$note}");
        $this->stats['insert']++;
        $this->note("Category attribute {$code} created; it is not shown in the admin category form unless added to category_form.xml");

        return true;
    }

    /**
     * 新屬性的 backend / source / frontend model：新站沒有的 class，
     * select / multiselect 的 source 改用 Table，其餘使用 Magento 預設
     */
    private function resolveModels(string $code, string $input, array $definition): array
    {
        $isOptionInput = in_array($input, ['select', 'multiselect'], true);
        $models = [];

        foreach (['backend_model' => 'backend', 'source_model' => 'source', 'frontend_model' => 'frontend'] as $key => $setupKey) {
            $class = trim((string) ($definition[$key] ?? ''), '\\ ');
            if ($class === '') {
                continue;
            }
            if (class_exists($class)) {
                $models[$setupKey] = $class;
                continue;
            }
            if ($setupKey === 'source' && $isOptionInput) {
                $models['source'] = self::TABLE_SOURCE;
                $this->note("Category attribute {$code}: {$key} {$class} does not exist in new site, replaced with Table");
            } else {
                $this->warn("Category attribute {$code}: {$key} {$class} does not exist in new site, Magento default used");
            }
        }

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

    /**
     * 自訂 select / multiselect（Table 選項）的值是 option ID，以 Admin 名稱換成新站 option ID
     * 系統屬性（例如 display_mode、default_sort_by）的值不是 ID，原樣使用
     */
    private function mapOptionValue(string $code, mixed $value): mixed
    {
        if ($value === null || $value === '' || $value === []) {
            return $value;
        }

        $map = $this->optionMap($code);
        if ($map === null) {
            return $value;
        }

        $oldIds = is_array($value) ? $value : explode(',', (string) $value);
        $newIds = [];
        foreach ($oldIds as $oldId) {
            $oldId = trim((string) $oldId);
            if ($oldId === '') {
                continue;
            }
            if (!isset($map[$oldId])) {
                if ($this->dryRun) {
                    return $value; // 選項將在正式執行時建立
                }
                throw new RuntimeException("Category attribute {$code}: option {$oldId} not found in old site definition");
            }
            $newIds[] = $map[$oldId];
        }

        return implode(',', $newIds);
    }

    /** @return array<string,int>|null 舊 option ID => 新 option ID；不是自訂 Table 選項時為 null */
    private function optionMap(string $code): ?array
    {
        if (array_key_exists($code, $this->optionMaps)) {
            return $this->optionMaps[$code];
        }

        $attribute = $this->categoryAttributes()[$code] ?? null;
        $source = trim((string) ($attribute['source_model'] ?? ''), '\\ ');
        if ($attribute === null ||
            (int) $attribute['is_user_defined'] !== 1 ||
            !in_array((string) $attribute['frontend_input'], ['select', 'multiselect'], true) ||
            ($source !== '' && $source !== self::TABLE_SOURCE)) {
            return $this->optionMaps[$code] = null;
        }

        $attributeId = (int) $attribute['attribute_id'];
        $labels = $this->optionLabels($attributeId);
        $map = [];

        foreach ($this->attributeDefinitions[$code]['options'] ?? [] as $option) {
            $oldId = (string) ($option['value'] ?? '');
            $label = trim((string) ($option['label'] ?? ''));
            if ($oldId === '' || $label === '') {
                continue;
            }

            $key = mb_strtolower($label, 'UTF-8');
            if (!isset($labels[$key])) {
                if ($this->dryRun) {
                    continue;
                }
                // 舊站新增的選項
                $this->setup()->addAttributeOption(['attribute_id' => $attributeId, 'values' => [$label]]);
                $labels = $this->optionLabels($attributeId);
                if (!isset($labels[$key])) {
                    throw new RuntimeException("Category attribute {$code}: option {$label} not created");
                }
                echo "[INSERT] CategoryAttributeOption: {$code} {$label}\n";
                $this->logger->insert('CategoryAttributeOption', $code, $label);
            }
            $map[$oldId] = $labels[$key];
        }

        return $this->optionMaps[$code] = $map;
    }

    /** @return array<string,int> 小寫 Admin 名稱 => option ID */
    private function optionLabels(int $attributeId): array
    {
        $db = $this->resource->getConnection();
        $rows = $db->fetchAll(
            $db->select()->from(['o' => $this->resource->getTableName('eav_attribute_option')], ['option_id'])
                ->join(['v' => $this->resource->getTableName('eav_attribute_option_value')], 'v.option_id = o.option_id', ['value'])
                ->where('o.attribute_id = ?', $attributeId)
                ->where('v.store_id = ?', 0)
        );

        $labels = [];
        foreach ($rows as $row) {
            $labels[mb_strtolower(trim((string) $row['value']), 'UTF-8')] = (int) $row['option_id'];
        }
        return $labels;
    }

    // ------------------------------------------------------------------
    // 查詢
    // ------------------------------------------------------------------

    private function loadCategory(int $id): Category
    {
        $category = $this->categoryFactory->create();
        $category->setStoreId(0);
        $this->categoryResource->load($category, $id);
        if (!$category->getId()) {
            throw new RuntimeException("Category {$id} not found");
        }
        return $category;
    }

    /**
     * 碰撞偵測：上層分類下未對應的同 url_key / 同名分類
     * 已在 Mapping 內的分類是同步建立的兄弟分類，不算碰撞
     *
     * @param array<int,bool> $mappedNewIds
     */
    private function findChild(int $parentId, string $name, ?string $urlKey, array $mappedNewIds): ?int
    {
        foreach (array_filter(['url_key' => $urlKey, 'name' => $name]) as $field => $value) {
            $ids = array_values(array_filter(
                array_map('intval', $this->categoryCollectionFactory->create()
                    ->setStoreId(0)
                    ->addAttributeToFilter('parent_id', $parentId)
                    ->addAttributeToFilter($field, $value)
                    ->getAllIds()),
                static fn(int $id): bool => !isset($mappedNewIds[$id])
            ));

            if (count($ids) > 1) {
                throw new RuntimeException(
                    "Multiple categories under {$parentId} with {$field} {$value}: " . implode(', ', $ids)
                );
            }
            if (count($ids) === 1) {
                return $ids[0];
            }
        }

        return null;
    }

    private function categoryExists(int $id): bool
    {
        return $this->categoryPath($id, false) !== '';
    }

    private function categoryPath(int $id, bool $required = true): string
    {
        if (!isset($this->pathCache[$id])) {
            $db = $this->resource->getConnection();
            $path = $db->fetchOne(
                $db->select()->from($this->resource->getTableName('catalog_category_entity'), ['path'])
                    ->where('entity_id = ?', $id)
            );
            if ($path === false) {
                if ($required) {
                    throw new RuntimeException("Category {$id} not found in new site");
                }
                return '';
            }
            $this->pathCache[$id] = (string) $path;
        }

        return $this->pathCache[$id];
    }

    /** @return array<string,array> 新站分類屬性 code => 屬性資料 */
    private function categoryAttributes(): array
    {
        if ($this->categoryAttributes === null) {
            $db = $this->resource->getConnection();
            $rows = $db->fetchAll(
                $db->select()->from(
                    ['a' => $this->resource->getTableName('eav_attribute')],
                    ['attribute_code', 'attribute_id', 'is_user_defined', 'source_model', 'frontend_input']
                )
                    ->join(['t' => $this->resource->getTableName('eav_entity_type')], 't.entity_type_id = a.entity_type_id', [])
                    ->where('t.entity_type_code = ?', Category::ENTITY)
            );
            $this->categoryAttributes = array_column($rows, null, 'attribute_code');
        }

        return $this->categoryAttributes;
    }

    private function customAttribute(array $category, string $code): ?string
    {
        foreach ($category['custom_attributes'] ?? [] as $attribute) {
            if (($attribute['attribute_code'] ?? null) === $code) {
                $value = $attribute['value'] ?? null;
                if (is_array($value)) {
                    return $value === [] ? null : implode(',', $value);
                }
                return $value === null || $value === '' ? null : (string) $value;
            }
        }

        return null;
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
        echo "[INSERT] {$type}: {$code} => {$id}\n";
        $this->logger->insert($type, $code, "Created ID: {$id}");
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
