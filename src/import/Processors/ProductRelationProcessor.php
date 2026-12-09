<?php

declare(strict_types=1);

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;

require_once dirname(__DIR__) . '/MigrationMapStore.php';
require_once dirname(__DIR__) . '/MigrationLogger.php';

/**
 * 商品關聯（configurable 父子商品、bundle 選項）。
 *
 * 必須在全部商品匯入後執行：父商品在舊站的 ID 通常比子商品小，匯入父商品時子商品還不存在。
 * 只讀本機檔案，不打舊站 API：
 *   mappings/product_relations.json  SKU => 舊站關聯原始資料（ProductProcessor 匯入商品時存的）
 *   mappings/products.json           舊商品 ID => 新商品 ID
 *   mappings/attribute_options.json  屬性代碼 => 舊選項 ID => 新選項 ID
 *
 * 舊站屬性 ID 與新站不同（例如舊 167 = 新 166 size），用選項 ID 反查屬性代碼：
 * 選項 ID 在 eav_attribute_option 是唯一主鍵，同一個選項 ID 只會屬於一個屬性。
 *
 * - 對應不到的子商品（舊站已刪除，父商品連結沒清）略過並記錄，不匯入。
 * - 父商品已有關聯（super attribute / super link / bundle option）時整筆 SKIP，可重複執行。
 * - 每個父商品一個 transaction，失敗會 rollback 後繼續下一筆。
 * - 範圍依舊站商品 ID 排序（--offset / --limit 指的是父商品筆數）。
 */
class ProductRelationProcessor
{
    private MigrationConfig $config;
    private MigrationPrinter $printer;
    private MigrationLogger $logger;
    private MigrationMapStore $mapStore;
    private bool $dryRun = true;
    private int $errorCount = 0;

    /** @var array<string,int> 舊商品 ID => 新商品 ID */
    private array $productMap = [];
    /** @var array<string,int> 新站 SKU => entity_id */
    private array $skuIds = [];
    /** @var array<int,string> 新站 entity_id => type_id */
    private array $typeIds = [];
    /** @var array<string,string> 舊屬性 ID => 屬性代碼 */
    private array $attributeCodes = [];
    /** @var array<string,int> 屬性代碼 => 新屬性 ID */
    private array $attributeIds = [];

    public function __construct(
        private ResourceConnection $resource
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

    /** 目前為止失敗的父商品數 */
    public function getErrorCount(): int
    {
        return $this->errorCount;
    }

    public function process(int $offset, ?int $limit): void
    {
        $relations = $this->mapStore->load('product_relations');
        $this->productMap = $this->mapStore->load('products');
        if ($relations === [] || $this->productMap === []) {
            throw new RuntimeException('product_relations.json / products.json is empty; run products first');
        }

        $this->loadLookups($relations);

        // 依舊站商品 ID 排序，與 products 匯入順序一致，offset 才固定
        $entries = [];
        foreach ($relations as $sku => $relation) {
            $entries[] = ['sku' => (string) $sku] + $relation;
        }
        usort($entries, static fn(array $a, array $b): int => (int) $a['old_id'] <=> (int) $b['old_id']);

        $total = count($entries);
        $entries = array_slice($entries, $offset, $limit);

        echo '=== Product Relations' . ($this->dryRun ? ' (DRY RUN)' : '') . ' ===' . PHP_EOL;
        echo "Total parents: {$total}, range: #" . ($offset + 1) . '-#' . ($offset + count($entries)) . PHP_EOL;

        $stats = ['link' => 0, 'skip' => 0, 'error' => 0, 'children' => 0, 'missing_children' => 0, 'no_value' => 0];

        foreach ($entries as $entry) {
            $sku = $entry['sku'];
            try {
                $result = match ($entry['type_id'] ?? null) {
                    'configurable' => $this->linkConfigurable($sku, $entry),
                    'bundle' => $this->linkBundle($sku, $entry),
                    default => throw new RuntimeException('Unknown relation type: ' . ($entry['type_id'] ?? 'null')),
                };
            } catch (Throwable $e) {
                $this->errorCount++;
                $stats['error']++;
                echo "[ERROR] {$sku}: {$e->getMessage()}" . PHP_EOL;
                $this->logger->error('ProductRelation', $sku, $e->getMessage());
                continue;
            }

            if ($result === null) {
                $stats['skip']++;
                continue;
            }
            $stats['link']++;
            $stats['children'] += $result['children'];
            $stats['missing_children'] += $result['missing'];
            $stats['no_value'] += $result['no_value'];
        }

        echo PHP_EOL . sprintf(
            "Summary: %s %d, skip (already linked) %d, error %d; children %s %d, "
                . "skipped missing children %d, children without option value %d",
            $this->dryRun ? 'would link' : 'linked',
            $stats['link'],
            $stats['skip'],
            $stats['error'],
            $this->dryRun ? 'would link' : 'linked',
            $stats['children'],
            $stats['missing_children'],
            $stats['no_value']
        ) . PHP_EOL;

        if ($offset + count($entries) < $total) {
            echo 'Next run: --offset=' . ($offset + count($entries)) . PHP_EOL;
        }
    }

    /**
     * @return array{children:int,missing:int,no_value:int}|null null = 已有關聯而略過
     */
    private function linkConfigurable(string $sku, array $entry): ?array
    {
        $parentId = $this->resolveParent($sku, $entry, 'configurable');
        $db = $this->resource->getConnection();

        if ($this->hasRows('catalog_product_super_attribute', 'product_id', $parentId)
            || $this->hasRows('catalog_product_super_link', 'parent_id', $parentId)
        ) {
            echo "[SKIP] {$sku}: already linked" . PHP_EOL;
            $this->logger->skip('ProductRelation', $sku, 'Already linked');
            return null;
        }

        $options = $entry['configurable_product_options'] ?? [];
        if (!is_array($options) || $options === []) {
            throw new RuntimeException('No configurable_product_options');
        }

        // 規格屬性：舊屬性 ID => 新屬性 ID
        $attributes = [];
        foreach ($options as $option) {
            $oldAttributeId = (string) ($option['attribute_id'] ?? '');
            $code = $this->attributeCodes[$oldAttributeId] ?? null;
            if ($code === null) {
                throw new RuntimeException("Cannot map old attribute ID {$oldAttributeId} ({$option['label']})");
            }
            $attributes[] = [
                'code' => $code,
                'attribute_id' => $this->attributeIds[$code],
                'position' => (int) ($option['position'] ?? 0),
                'label' => (string) ($option['label'] ?? ''),
            ];
        }

        // 子商品：舊 ID => 新 ID，對應不到的略過
        $childIds = [];
        $missing = [];
        foreach ($entry['configurable_product_links'] ?? [] as $oldChildId) {
            $newId = $this->productMap[(string) $oldChildId] ?? null;
            if ($newId === null) {
                $missing[] = (string) $oldChildId;
                continue;
            }
            $childIds[(int) $newId] = true;
        }
        $childIds = array_keys($childIds);

        foreach ($childIds as $childId) {
            if (($this->typeIds[$childId] ?? null) !== 'simple' && ($this->typeIds[$childId] ?? null) !== 'virtual') {
                throw new RuntimeException("Child {$childId} is " . ($this->typeIds[$childId] ?? 'missing') . ', not simple');
            }
        }

        // 子商品缺少規格屬性的值時，前台選不到，只警告不阻擋（與舊站資料一致）
        $noValue = 0;
        foreach ($attributes as $attribute) {
            $withValue = $childIds === [] ? [] : $db->fetchCol(
                $db->select()
                    ->from($this->resource->getTableName('catalog_product_entity_int'), ['entity_id'])
                    ->where('attribute_id = ?', $attribute['attribute_id'])
                    ->where('store_id = 0')
                    ->where('value IS NOT NULL')
                    ->where('entity_id IN (?)', $childIds)
            );
            $lacking = array_diff($childIds, array_map('intval', $withValue));
            if ($lacking !== []) {
                $noValue += count($lacking);
                echo "  [WARN] {$sku}: children without {$attribute['code']}: " . implode(',', $lacking) . PHP_EOL;
                $this->logger->skip('ProductRelation', $sku, "Children without {$attribute['code']} value: " . implode(',', $lacking));
            }
        }

        $codes = implode(',', array_column($attributes, 'code'));
        $summary = "attributes {$codes}, children " . count($childIds)
            . ($missing !== [] ? ', skipped missing old child IDs ' . implode(',', $missing) : '');

        if ($missing !== []) {
            $this->logger->skip('ProductRelation', $sku, 'Child not found (deleted on old site): ' . implode(',', $missing));
        }
        if ($childIds === []) {
            echo "  [WARN] {$sku}: no children left" . PHP_EOL;
        }

        if ($this->dryRun) {
            echo "[WOULD LINK] {$sku} (configurable): {$summary}" . PHP_EOL;
            return ['children' => count($childIds), 'missing' => count($missing), 'no_value' => $noValue];
        }

        $this->transaction(function (AdapterInterface $db) use ($parentId, $attributes, $childIds): void {
            foreach ($attributes as $attribute) {
                $db->insert($this->resource->getTableName('catalog_product_super_attribute'), [
                    'product_id' => $parentId,
                    'attribute_id' => $attribute['attribute_id'],
                    'position' => $attribute['position'],
                ]);
                $superId = (int) $db->lastInsertId($this->resource->getTableName('catalog_product_super_attribute'));
                $db->insert($this->resource->getTableName('catalog_product_super_attribute_label'), [
                    'product_super_attribute_id' => $superId,
                    'store_id' => 0,
                    'use_default' => 0,
                    'value' => $attribute['label'],
                ]);
            }
            if ($childIds !== []) {
                $db->insertMultiple(
                    $this->resource->getTableName('catalog_product_super_link'),
                    array_map(static fn(int $id): array => ['product_id' => $id, 'parent_id' => $parentId], $childIds)
                );
                $this->insertRelations($db, $parentId, $childIds);
            }
        });

        echo "[LINK] {$sku} (configurable): {$summary}" . PHP_EOL;
        $this->logger->insert('ProductRelation', $sku, $summary);

        return ['children' => count($childIds), 'missing' => count($missing), 'no_value' => $noValue];
    }

    /**
     * @return array{children:int,missing:int,no_value:int}|null null = 已有關聯而略過
     */
    private function linkBundle(string $sku, array $entry): ?array
    {
        $parentId = $this->resolveParent($sku, $entry, 'bundle');

        if ($this->hasRows('catalog_product_bundle_option', 'parent_id', $parentId)) {
            echo "[SKIP] {$sku}: already linked" . PHP_EOL;
            $this->logger->skip('ProductRelation', $sku, 'Already linked');
            return null;
        }

        $options = $entry['bundle_product_options'] ?? [];
        if (!is_array($options) || $options === []) {
            throw new RuntimeException('No bundle_product_options');
        }

        $prepared = [];
        $missing = [];
        $childIds = [];
        foreach ($options as $option) {
            $selections = [];
            foreach ($option['product_links'] ?? [] as $link) {
                $childSku = (string) ($link['sku'] ?? '');
                $childId = $this->skuIds[$childSku] ?? null;
                if ($childId === null) {
                    $missing[] = $childSku;
                    continue;
                }
                $childIds[$childId] = true;
                $selections[] = [
                    'product_id' => $childId,
                    'position' => (int) ($link['position'] ?? 0),
                    'is_default' => !empty($link['is_default']) ? 1 : 0,
                    'selection_price_type' => (int) ($link['price_type'] ?? 0),
                    'selection_price_value' => (float) ($link['price'] ?? 0),
                    'selection_qty' => (float) ($link['qty'] ?? 1),
                    'selection_can_change_qty' => (int) ($link['can_change_quantity'] ?? 0),
                ];
            }
            $prepared[] = [
                'title' => (string) ($option['title'] ?? ''),
                'required' => !empty($option['required']) ? 1 : 0,
                'position' => (int) ($option['position'] ?? 0),
                'type' => (string) ($option['type'] ?? 'select'),
                'selections' => $selections,
            ];
        }
        $childIds = array_keys($childIds);

        $selectionCount = array_sum(array_map(static fn(array $o): int => count($o['selections']), $prepared));
        $summary = 'options ' . count($prepared) . ", selections {$selectionCount}"
            . ($missing !== [] ? ', skipped missing child SKUs ' . implode(',', $missing) : '');

        if ($missing !== []) {
            $this->logger->skip('ProductRelation', $sku, 'Child SKU not found: ' . implode(',', $missing));
        }

        if ($this->dryRun) {
            echo "[WOULD LINK] {$sku} (bundle): {$summary}" . PHP_EOL;
            return ['children' => count($childIds), 'missing' => count($missing), 'no_value' => 0];
        }

        $this->transaction(function (AdapterInterface $db) use ($parentId, $prepared, $childIds): void {
            foreach ($prepared as $option) {
                $db->insert($this->resource->getTableName('catalog_product_bundle_option'), [
                    'parent_id' => $parentId,
                    'required' => $option['required'],
                    'position' => $option['position'],
                    'type' => $option['type'],
                ]);
                $optionId = (int) $db->lastInsertId($this->resource->getTableName('catalog_product_bundle_option'));
                $db->insert($this->resource->getTableName('catalog_product_bundle_option_value'), [
                    'option_id' => $optionId,
                    'store_id' => 0,
                    'title' => $option['title'],
                    'parent_product_id' => $parentId,
                ]);
                foreach ($option['selections'] as $selection) {
                    $db->insert(
                        $this->resource->getTableName('catalog_product_bundle_selection'),
                        ['option_id' => $optionId, 'parent_product_id' => $parentId] + $selection
                    );
                }
            }
            if ($childIds !== []) {
                $this->insertRelations($db, $parentId, $childIds);
            }
        });

        echo "[LINK] {$sku} (bundle): {$summary}" . PHP_EOL;
        $this->logger->insert('ProductRelation', $sku, $summary);

        return ['children' => count($childIds), 'missing' => count($missing), 'no_value' => 0];
    }

    /** 父商品新 ID，並確認 SKU 與類型一致 */
    private function resolveParent(string $sku, array $entry, string $type): int
    {
        $parentId = $this->productMap[(string) ($entry['old_id'] ?? '')] ?? null;
        if ($parentId === null) {
            throw new RuntimeException("Parent old ID {$entry['old_id']} not in products.json");
        }
        $parentId = (int) $parentId;
        if (($this->skuIds[$sku] ?? null) !== $parentId) {
            throw new RuntimeException("SKU / ID mismatch: products.json maps to {$parentId}");
        }
        if (($this->typeIds[$parentId] ?? null) !== $type) {
            throw new RuntimeException("Parent {$parentId} is " . ($this->typeIds[$parentId] ?? 'missing') . ", expected {$type}");
        }

        return $parentId;
    }

    /** @param int[] $childIds */
    private function insertRelations(AdapterInterface $db, int $parentId, array $childIds): void
    {
        $db->insertOnDuplicate(
            $this->resource->getTableName('catalog_product_relation'),
            array_map(static fn(int $id): array => ['parent_id' => $parentId, 'child_id' => $id], $childIds),
            ['child_id']
        );
    }

    private function hasRows(string $table, string $column, int $id): bool
    {
        $db = $this->resource->getConnection();

        return (bool) $db->fetchOne(
            $db->select()
                ->from($this->resource->getTableName($table), [new \Zend_Db_Expr('1')])
                ->where("{$column} = ?", $id)
                ->limit(1)
        );
    }

    private function transaction(callable $callback): void
    {
        $db = $this->resource->getConnection();
        $db->beginTransaction();
        try {
            $callback($db);
            $db->commit();
        } catch (Throwable $e) {
            $db->rollBack();
            throw new RuntimeException('Insert relations failed: ' . $e->getMessage(), 0, $e);
        }
    }

    private function loadLookups(array $relations): void
    {
        $db = $this->resource->getConnection();

        foreach ($db->fetchAll(
            $db->select()->from($this->resource->getTableName('catalog_product_entity'), ['entity_id', 'sku', 'type_id'])
        ) as $row) {
            $this->skuIds[(string) $row['sku']] = (int) $row['entity_id'];
            $this->typeIds[(int) $row['entity_id']] = (string) $row['type_id'];
        }

        // 舊選項 ID => 屬性代碼（只看 Table 選項屬性，選項 ID 在舊站唯一）
        $optionOwner = [];
        foreach ($this->mapStore->load('attribute_options') as $code => $options) {
            foreach (array_keys($options) as $oldOptionId) {
                $optionOwner[(string) $oldOptionId] = (string) $code;
            }
        }

        // 用 value_index 反查每個舊屬性 ID 的代碼；同一屬性對到不同代碼表示資料有問題
        foreach ($relations as $sku => $relation) {
            foreach ($relation['configurable_product_options'] ?? [] as $option) {
                $oldAttributeId = (string) ($option['attribute_id'] ?? '');
                foreach ($option['values'] ?? [] as $value) {
                    $code = $optionOwner[(string) ($value['value_index'] ?? '')] ?? null;
                    if ($code === null) {
                        continue;
                    }
                    $known = $this->attributeCodes[$oldAttributeId] ?? null;
                    if ($known !== null && $known !== $code) {
                        throw new RuntimeException(
                            "Old attribute {$oldAttributeId} maps to both {$known} and {$code} (SKU {$sku})"
                        );
                    }
                    $this->attributeCodes[$oldAttributeId] = $code;
                }
            }
        }

        // 新站屬性：必須是 global 的 select 才能當 configurable 規格
        $rows = $this->attributeCodes === [] ? [] : $db->fetchAll(
            $db->select()
                ->from(['a' => $this->resource->getTableName('eav_attribute')], ['attribute_id', 'attribute_code', 'frontend_input'])
                ->join(['c' => $this->resource->getTableName('catalog_eav_attribute')], 'c.attribute_id = a.attribute_id', ['is_global'])
                ->join(['t' => $this->resource->getTableName('eav_entity_type')], 't.entity_type_id = a.entity_type_id', [])
                ->where('t.entity_type_code = ?', 'catalog_product')
                ->where('a.attribute_code IN (?)', array_values(array_unique($this->attributeCodes)))
        );
        foreach ($rows as $row) {
            if ($row['frontend_input'] !== 'select' || (int) $row['is_global'] !== 1) {
                throw new RuntimeException("Attribute {$row['attribute_code']} must be a global select for configurable products");
            }
            $this->attributeIds[(string) $row['attribute_code']] = (int) $row['attribute_id'];
        }
        foreach (array_unique($this->attributeCodes) as $code) {
            if (!isset($this->attributeIds[$code])) {
                throw new RuntimeException("Attribute {$code} not found on target site");
            }
        }

        foreach ($this->attributeCodes as $oldId => $code) {
            echo "Super attribute: old {$oldId} => {$code} (new {$this->attributeIds[$code]})" . PHP_EOL;
        }
    }
}
