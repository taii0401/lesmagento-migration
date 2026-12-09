<?php

declare(strict_types=1);

use Magento\Framework\App\ResourceConnection;

require_once dirname(__DIR__) . '/MigrationMapStore.php';
require_once dirname(__DIR__) . '/MigrationLogger.php';

/**
 * Product Tag（astralweb_product_tag，multiselect）：把 mappings/product_tags.json 的原始資料寫入新站。
 *
 * 舊站 API 回傳的不是選項 ID，而是標籤設定（label_text、frame_image、sort…），只能用名稱比對：
 *   1. label_text 對新站選項的 Store View 名稱（匯入屬性時寫入的舊站前台名稱），唯一就直接採用。
 *   2. 同名有多個選項（例如 LE-特價1212、OS-1212 都叫「1212」）時依舊站規律判斷：
 *      從唯一對應的標籤學習「框線圖檔名前綴（例如 1130_）=> 選項系列（Admin 名稱前綴，例如 OS）」，
 *      再用同名標籤的圖檔名前綴選出系列相同的選項；規律不一致或判斷不出來就報錯，不猜。
 *
 * - 只讀本機檔案與新站資料庫，不打舊站 API。
 * - 寫入 store 0；商品已有值就 SKIP（值不同也不覆蓋，列出筆數），可重複執行。
 * - 範圍依 SKU 排序（--offset / --limit 指的是商品筆數）。
 */
class ProductTagProcessor
{
    private const ATTRIBUTE_CODE = 'astralweb_product_tag';
    private const BATCH_SIZE = 1000;

    private MigrationConfig $config;
    private MigrationPrinter $printer;
    private MigrationLogger $logger;
    private MigrationMapStore $mapStore;
    private bool $dryRun = true;
    private int $errorCount = 0;

    private int $attributeId = 0;
    /** @var array<int,string> 選項 ID => Admin 名稱 */
    private array $adminValues = [];
    /** @var array<string,int[]> 前台名稱 => 選項 ID */
    private array $labelOptions = [];
    /** @var array<string,string> 圖檔名前綴 => 選項系列 */
    private array $imageSeries = [];
    /** @var array<string,int> 標籤 key => 選項 ID（快取） */
    private array $resolved = [];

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

    /** 目前為止失敗的商品數 */
    public function getErrorCount(): int
    {
        return $this->errorCount;
    }

    public function process(int $offset, ?int $limit): void
    {
        $tags = $this->mapStore->load('product_tags');
        if ($tags === []) {
            throw new RuntimeException('product_tags.json is empty; run products first');
        }
        ksort($tags, SORT_STRING);

        $this->loadOptions();
        $this->learnImageSeries($tags);

        $total = count($tags);
        $tags = array_slice($tags, $offset, $limit, true);

        echo '=== Product Tags' . ($this->dryRun ? ' (DRY RUN)' : '') . ' ===' . PHP_EOL;
        echo "Total products with tags: {$total}, range: #" . ($offset + 1) . '-#' . ($offset + count($tags)) . PHP_EOL;

        $db = $this->resource->getConnection();
        $table = $this->resource->getTableName('catalog_product_entity_text');

        $skuIds = $db->fetchPairs(
            $db->select()->from($this->resource->getTableName('catalog_product_entity'), ['sku', 'entity_id'])
        );

        $rows = [];
        $stats = ['write' => 0, 'skip' => 0, 'differ' => 0, 'error' => 0];
        $optionUsage = [];

        foreach ($tags as $sku => $productTags) {
            $sku = (string) $sku;
            try {
                $productId = (int) ($skuIds[$sku] ?? 0);
                if ($productId <= 0) {
                    throw new RuntimeException('Product not found on target site');
                }
                if (!is_array($productTags) || $productTags === []) {
                    throw new RuntimeException('Empty tag data');
                }

                $optionIds = [];
                foreach ($productTags as $tag) {
                    $optionIds[$this->resolveOption($tag)] = true;
                }
                $optionIds = array_keys($optionIds);
                sort($optionIds);
                $rows[$productId] = ['sku' => $sku, 'value' => implode(',', $optionIds)];
                foreach ($optionIds as $id) {
                    $optionUsage[$id] = ($optionUsage[$id] ?? 0) + 1;
                }
            } catch (Throwable $e) {
                $this->errorCount++;
                $stats['error']++;
                echo "[ERROR] {$sku}: {$e->getMessage()}" . PHP_EOL;
                $this->logger->error('ProductTag', $sku, $e->getMessage());
            }
        }

        foreach (array_chunk($rows, self::BATCH_SIZE, true) as $chunk) {
            $existing = $db->fetchPairs(
                $db->select()
                    ->from($table, ['entity_id', 'value'])
                    ->where('attribute_id = ?', $this->attributeId)
                    ->where('store_id = 0')
                    ->where('entity_id IN (?)', array_keys($chunk))
            );

            $insert = [];
            foreach ($chunk as $productId => $row) {
                if (array_key_exists($productId, $existing)) {
                    $stats['skip']++;
                    if ((string) $existing[$productId] !== $row['value']) {
                        $stats['differ']++;
                        echo "[SKIP] {$row['sku']}: already has {$existing[$productId]}, source {$row['value']} (not overwritten)" . PHP_EOL;
                        $this->logger->skip('ProductTag', $row['sku'], "Already has {$existing[$productId]}, source {$row['value']}");
                    }
                    continue;
                }
                $insert[] = [
                    'attribute_id' => $this->attributeId,
                    'store_id' => 0,
                    'entity_id' => $productId,
                    'value' => $row['value'],
                ];
            }

            if ($insert !== [] && !$this->dryRun) {
                $db->beginTransaction();
                try {
                    $db->insertMultiple($table, $insert);
                    $db->commit();
                } catch (Throwable $e) {
                    $db->rollBack();
                    throw new RuntimeException('Insert product tags failed: ' . $e->getMessage(), 0, $e);
                }
                foreach ($insert as $row) {
                    $this->logger->insert('ProductTag', $chunk[$row['entity_id']]['sku'], $row['value']);
                }
            }
            $stats['write'] += count($insert);
        }

        echo PHP_EOL . 'Option usage (products):' . PHP_EOL;
        arsort($optionUsage);
        foreach ($optionUsage as $id => $count) {
            echo "  {$this->adminValues[$id]} ({$id}): {$count}" . PHP_EOL;
        }

        echo PHP_EOL . sprintf(
            'Summary: %s %d, skip (already has value) %d (different value %d), error %d',
            $this->dryRun ? 'would write' : 'written',
            $stats['write'],
            $stats['skip'],
            $stats['differ'],
            $stats['error']
        ) . PHP_EOL;

        if ($offset + count($tags) < $total) {
            echo 'Next run: --offset=' . ($offset + count($tags)) . PHP_EOL;
        }
    }

    /** 標籤 => 新站選項 ID */
    private function resolveOption(array $tag): int
    {
        $key = $this->tagKey($tag);
        if (isset($this->resolved[$key])) {
            return $this->resolved[$key];
        }

        $label = trim((string) ($tag['label_text'] ?? ''));
        $candidates = $this->labelOptions[$label] ?? [];

        if (count($candidates) === 1) {
            return $this->resolved[$key] = $candidates[0];
        }
        if ($candidates === []) {
            throw new RuntimeException("No option with store label '{$label}'");
        }

        // 同名多個選項：用圖檔名前綴對應的系列判斷
        $prefix = $this->imagePrefix($tag);
        $series = $prefix !== null ? ($this->imageSeries[$prefix] ?? null) : null;
        if ($series === null) {
            throw new RuntimeException("Label '{$label}' matches several options and image prefix '{$prefix}' has no known series");
        }

        $matched = array_values(array_filter(
            $candidates,
            fn(int $id): bool => $this->series($this->adminValues[$id]) === $series
        ));
        if (count($matched) !== 1) {
            throw new RuntimeException("Label '{$label}' with series {$series} matches " . count($matched) . ' options');
        }

        echo "Resolved '{$label}' (image {$prefix}_, sort {$tag['sort']}) => {$this->adminValues[$matched[0]]} by series {$series}" . PHP_EOL;

        return $this->resolved[$key] = $matched[0];
    }

    /** 從唯一對應的標籤學習：圖檔名前綴 => 選項系列；同一前綴出現不同系列就報錯 */
    private function learnImageSeries(array $tags): void
    {
        $seen = [];
        foreach ($tags as $productTags) {
            foreach ((array) $productTags as $tag) {
                $key = $this->tagKey($tag);
                if (isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;

                $candidates = $this->labelOptions[trim((string) ($tag['label_text'] ?? ''))] ?? [];
                $prefix = $this->imagePrefix($tag);
                if (count($candidates) !== 1 || $prefix === null) {
                    continue;
                }

                $series = $this->series($this->adminValues[$candidates[0]]);
                $known = $this->imageSeries[$prefix] ?? null;
                if ($known !== null && $known !== $series) {
                    throw new RuntimeException("Image prefix {$prefix}_ is used by both series {$known} and {$series}; cannot decide by pattern");
                }
                $this->imageSeries[$prefix] = $series;
            }
        }

        ksort($this->imageSeries);
        foreach ($this->imageSeries as $prefix => $series) {
            echo "Pattern: image {$prefix}_ => {$series}" . PHP_EOL;
        }
    }

    /** 框線圖檔名第一段，例如 .../frame/1130_2_8_.png => 1130 */
    private function imagePrefix(array $tag): ?string
    {
        $file = basename((string) parse_url((string) ($tag['frame_image'] ?? ''), PHP_URL_PATH));
        if ($file === '' || !preg_match('/^([^_]+)_/', $file, $m)) {
            return null;
        }

        return $m[1];
    }

    /** 選項系列 = Admin 名稱的前綴，例如 OS-1212 => OS、【OS】官網獨家 => OS、AD PM-outlet專區 => AD PM */
    private function series(string $adminValue): string
    {
        if (preg_match('/^【([^】]+)】/u', $adminValue, $m)) {
            return $m[1];
        }

        return trim((string) preg_replace('/\s*-.*$/su', '', $adminValue));
    }

    private function tagKey(array $tag): string
    {
        ksort($tag);

        return json_encode($tag, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    private function loadOptions(): void
    {
        $db = $this->resource->getConnection();

        $attribute = $db->fetchRow(
            $db->select()
                ->from(['a' => $this->resource->getTableName('eav_attribute')], ['attribute_id', 'backend_type', 'frontend_input'])
                ->join(['t' => $this->resource->getTableName('eav_entity_type')], 't.entity_type_id = a.entity_type_id', [])
                ->where('t.entity_type_code = ?', 'catalog_product')
                ->where('a.attribute_code = ?', self::ATTRIBUTE_CODE)
        );
        if (!$attribute || $attribute['backend_type'] !== 'text' || $attribute['frontend_input'] !== 'multiselect') {
            throw new RuntimeException('Attribute ' . self::ATTRIBUTE_CODE . ' must exist as a text-backed multiselect');
        }
        $this->attributeId = (int) $attribute['attribute_id'];

        $rows = $db->fetchAll(
            $db->select()
                ->from(['o' => $this->resource->getTableName('eav_attribute_option')], ['option_id'])
                ->join(['v' => $this->resource->getTableName('eav_attribute_option_value')], 'v.option_id = o.option_id', ['store_id', 'value'])
                ->where('o.attribute_id = ?', $this->attributeId)
        );

        foreach ($rows as $row) {
            $id = (int) $row['option_id'];
            $value = trim((string) $row['value']);
            if ((int) $row['store_id'] === 0) {
                $this->adminValues[$id] = $value;
            } elseif ($value !== '' && !in_array($id, $this->labelOptions[$value] ?? [], true)) {
                $this->labelOptions[$value][] = $id;
            }
        }

        if ($this->adminValues === []) {
            throw new RuntimeException('No options found for ' . self::ATTRIBUTE_CODE);
        }
    }
}
