<?php

declare(strict_types=1);

use Magento\Framework\App\ResourceConnection;
use Magento\InventoryApi\Api\Data\SourceInterface;
use Magento\InventoryApi\Api\Data\SourceInterfaceFactory;
use Magento\InventoryApi\Api\Data\StockInterface;
use Magento\InventoryApi\Api\Data\StockInterfaceFactory;
use Magento\InventoryApi\Api\Data\StockSourceLinkInterfaceFactory;
use Magento\InventoryApi\Api\SourceRepositoryInterface;
use Magento\InventoryApi\Api\StockRepositoryInterface;
use Magento\InventoryApi\Api\StockSourceLinksSaveInterface;
use Magento\InventorySalesApi\Api\Data\SalesChannelInterface;
use Magento\InventorySalesApi\Api\Data\SalesChannelInterfaceFactory;

require_once dirname(__DIR__) . '/MigrationMapStore.php';
require_once dirname(__DIR__) . '/MigrationLogger.php';

/**
 * 庫存（MSI）：倉庫來源、Stock 與網站對應、各倉庫庫存數量、商品庫存設定。
 *
 * 1. 結構（用 Magento MSI API 寫入，會經過 Magento 的驗證）
 *    - Source：依 source_code 比對，缺少就建立；已存在的不修改。
 *    - Stock：舊站 Stock 1 = 新站 Default Stock（ID 1，Magento 不能刪除），其餘依名稱比對或建立。
 *      網站依 website code 對應；新站有、舊站沒有指定 Stock 的網站（例如 base）留在 Stock 1。
 *    - Stock 與 Source 的連結與優先順序。
 * 2. 各倉庫庫存數量（inventory_source_item）：依 SKU + source_code 新增或更新。
 *    新站商品自動建立、舊站沒有的倉庫資料，數量為 0 才刪除（與舊站一致）。
 * 3. 商品庫存設定（cataloginventory_stock_item）：qty、is_in_stock、manage_stock、最小 / 最大購買量等。
 *    configurable / bundle 父商品的 is_in_stock 也要從舊站取：MSI 索引在父商品為 0 時，子商品有貨也不能賣。
 *
 * 新站沒有的 SKU / 商品（舊站已刪除商品留下的庫存資料）略過並計數。
 */
class InventoryProcessor
{
    private const BATCH_SIZE = 1000;

    /** cataloginventory_stock_item 從舊站複製的欄位 */
    private const STOCK_ITEM_FIELDS = [
        'qty', 'min_qty', 'use_config_min_qty', 'is_qty_decimal', 'backorders', 'use_config_backorders',
        'min_sale_qty', 'use_config_min_sale_qty', 'max_sale_qty', 'use_config_max_sale_qty', 'is_in_stock',
        'low_stock_date', 'notify_stock_qty', 'use_config_notify_stock_qty', 'manage_stock',
        'use_config_manage_stock', 'stock_status_changed_auto', 'use_config_qty_increments', 'qty_increments',
        'use_config_enable_qty_inc', 'enable_qty_increments', 'is_decimal_divided',
    ];

    private MigrationConfig $config;
    private MigrationPrinter $printer;
    private MigrationLogger $logger;
    private MigrationMapStore $mapStore;
    private bool $dryRun = true;

    public function __construct(
        private ResourceConnection $resource,
        private SourceRepositoryInterface $sourceRepository,
        private SourceInterfaceFactory $sourceFactory,
        private StockRepositoryInterface $stockRepository,
        private StockInterfaceFactory $stockFactory,
        private SalesChannelInterfaceFactory $salesChannelFactory,
        private StockSourceLinkInterfaceFactory $linkFactory,
        private StockSourceLinksSaveInterface $linksSave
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
     * 新站現有商品的 SKU（排序後），抓舊站庫存時只抓這些商品
     *
     * @return string[]
     */
    public function getTargetSkus(): array
    {
        $db = $this->resource->getConnection();
        $skus = array_map('strval', $db->fetchCol(
            $db->select()->from($this->resource->getTableName('catalog_product_entity'), ['sku'])
        ));
        sort($skus, SORT_STRING);

        return $skus;
    }

    // ------------------------------------------------------------------
    // 1. 結構
    // ------------------------------------------------------------------

    /**
     * @param array<int,array<string,mixed>> $sources 舊站 /V1/inventory/sources
     * @param array<int,array<string,mixed>> $stocks  舊站 /V1/inventory/stocks
     * @param array<int,array<string,mixed>> $links   舊站 /V1/inventory/stock-source-links
     */
    public function processStructure(array $sources, array $stocks, array $links): void
    {
        echo '=== Inventory structure' . ($this->dryRun ? ' (DRY RUN)' : '') . ' ===' . PHP_EOL;

        $db = $this->resource->getConnection();

        // Source
        $existingSources = array_flip($db->fetchCol(
            $db->select()->from($this->resource->getTableName('inventory_source'), ['source_code'])
        ));
        foreach ($sources as $source) {
            $code = (string) $source['source_code'];
            if (isset($existingSources[$code])) {
                echo "[SKIP] Source {$code}: already exists" . PHP_EOL;
                continue;
            }
            if ($this->dryRun) {
                echo "[WOULD INSERT] Source {$code} ({$source['name']})" . PHP_EOL;
                continue;
            }
            $this->sourceRepository->save($this->buildSource($source));
            echo "[INSERT] Source {$code} ({$source['name']})" . PHP_EOL;
            $this->logger->insert('InventorySource', $code, (string) $source['name']);
        }

        // Stock：先決定每個舊 Stock 對應的新 Stock 與網站
        $websiteCodes = array_flip($db->fetchCol(
            $db->select()->from($this->resource->getTableName('store_website'), ['code'])->where('website_id > 0')
        ));
        $newStocks = $db->fetchPairs(
            $db->select()->from($this->resource->getTableName('inventory_stock'), ['name', 'stock_id'])
        );

        $plan = [];
        $assigned = [];
        foreach ($stocks as $stock) {
            $oldId = (int) $stock['stock_id'];
            $channels = [];
            foreach ($stock['extension_attributes']['sales_channels'] ?? [] as $channel) {
                if (($channel['type'] ?? '') !== SalesChannelInterface::TYPE_WEBSITE) {
                    continue;
                }
                $code = (string) $channel['code'];
                if (!isset($websiteCodes[$code])) {
                    echo "  [WARN] Stock {$stock['name']}: website {$code} not on target site" . PHP_EOL;
                    continue;
                }
                $channels[] = $code;
                $assigned[$code] = true;
            }
            $plan[$oldId] = [
                'name' => (string) $stock['name'],
                'new_id' => $oldId === 1 ? 1 : (isset($newStocks[$stock['name']]) ? (int) $newStocks[$stock['name']] : null),
                'channels' => $channels,
            ];
        }
        if (!isset($plan[1])) {
            throw new RuntimeException('Old site has no stock 1 (default stock)');
        }
        // 舊站沒有指定 Stock 的網站留在 Default Stock
        foreach (array_keys($websiteCodes) as $code) {
            if (!isset($assigned[$code])) {
                $plan[1]['channels'][] = $code;
            }
        }

        // Default Stock 先存（移出的網站才能指定給其他 Stock）
        uksort($plan, static fn(int $a, int $b): int => $a === 1 ? -1 : ($b === 1 ? 1 : $a <=> $b));

        $stockIdMap = [];
        foreach ($plan as $oldId => $item) {
            sort($item['channels']);
            $label = "Stock {$item['name']} (old {$oldId}" . ($item['new_id'] ? ", new {$item['new_id']}" : ', new') . '): '
                . implode(',', $item['channels']);

            if ($this->dryRun) {
                echo '[WOULD SAVE] ' . $label . PHP_EOL;
                $stockIdMap[$oldId] = $item['new_id'];
                continue;
            }

            $stock = $item['new_id'] !== null ? $this->stockRepository->get($item['new_id']) : $this->stockFactory->create();
            $stock->setName($item['name']);
            $extension = $stock->getExtensionAttributes();
            $extension->setSalesChannels(array_map(function (string $code) {
                $channel = $this->salesChannelFactory->create();
                $channel->setType(SalesChannelInterface::TYPE_WEBSITE);
                $channel->setCode($code);
                return $channel;
            }, $item['channels']));
            $stock->setExtensionAttributes($extension);
            $stockIdMap[$oldId] = (int) $this->stockRepository->save($stock);

            echo '[SAVE] ' . $label . " => stock {$stockIdMap[$oldId]}" . PHP_EOL;
            $this->logger->insert('InventoryStock', $item['name'], implode(',', $item['channels']));
        }

        // Stock ↔ Source
        $existingLinks = [];
        foreach ($db->fetchAll(
            $db->select()->from($this->resource->getTableName('inventory_source_stock_link'), ['stock_id', 'source_code', 'priority'])
        ) as $row) {
            $existingLinks[$row['stock_id'] . '|' . $row['source_code']] = (int) $row['priority'];
        }

        $save = [];
        foreach ($links as $link) {
            $oldStockId = (int) $link['stock_id'];
            $newStockId = $stockIdMap[$oldStockId] ?? null;
            $label = "Link stock {$oldStockId} ({$plan[$oldStockId]['name']}) <- {$link['source_code']} priority {$link['priority']}";
            if ($newStockId !== null && ($existingLinks[$newStockId . '|' . $link['source_code']] ?? null) === (int) $link['priority']) {
                echo "[SKIP] {$label}: already linked" . PHP_EOL;
                continue;
            }
            echo ($this->dryRun ? '[WOULD SAVE] ' : '[SAVE] ') . $label . PHP_EOL;
            if (!$this->dryRun) {
                $entity = $this->linkFactory->create();
                $entity->setStockId((int) $newStockId);
                $entity->setSourceCode((string) $link['source_code']);
                $entity->setPriority((int) $link['priority']);
                $save[] = $entity;
            }
        }
        if ($save !== []) {
            $this->linksSave->execute($save);
        }
    }

    private function buildSource(array $data): SourceInterface
    {
        $source = $this->sourceFactory->create();
        $source->setSourceCode((string) $data['source_code']);
        $source->setName((string) $data['name']);
        $source->setEnabled((bool) ($data['enabled'] ?? true));
        $source->setDescription($data['description'] ?? null);
        $source->setCountryId((string) ($data['country_id'] ?? 'TW'));
        $source->setRegion($data['region'] ?? null);
        $source->setPostcode((string) ($data['postcode'] ?? '00000'));
        $source->setLatitude(isset($data['latitude']) ? (float) $data['latitude'] : null);
        $source->setLongitude(isset($data['longitude']) ? (float) $data['longitude'] : null);
        $source->setUseDefaultCarrierConfig((bool) ($data['use_default_carrier_config'] ?? true));

        $extension = $source->getExtensionAttributes();
        if ($extension !== null) {
            if (method_exists($extension, 'setFrontendName') && isset($data['extension_attributes']['frontend_name'])) {
                $extension->setFrontendName((string) $data['extension_attributes']['frontend_name']);
            }
            if (method_exists($extension, 'setIsPickupLocationActive')) {
                $extension->setIsPickupLocationActive((bool) ($data['extension_attributes']['is_pickup_location_active'] ?? false));
            }
            $source->setExtensionAttributes($extension);
        }

        return $source;
    }

    // ------------------------------------------------------------------
    // 2. 各倉庫庫存數量
    // ------------------------------------------------------------------

    /** @param array<int,array<string,mixed>> $items 舊站 source items：sku、source_code、quantity、status */
    public function processSourceItems(array $items): void
    {
        echo PHP_EOL . '=== Source items' . ($this->dryRun ? ' (DRY RUN)' : '') . ' ===' . PHP_EOL;

        $db = $this->resource->getConnection();
        $table = $this->resource->getTableName('inventory_source_item');

        $skus = array_flip($db->fetchCol(
            $db->select()->from($this->resource->getTableName('catalog_product_entity'), ['sku'])
        ));
        $sources = array_flip($db->fetchCol(
            $db->select()->from($this->resource->getTableName('inventory_source'), ['source_code'])
        ));

        $existing = [];
        foreach ($db->fetchAll($db->select()->from($table, ['source_code', 'sku', 'quantity', 'status'])) as $row) {
            $existing[$row['source_code'] . '|' . $row['sku']] = [(float) $row['quantity'], (int) $row['status']];
        }

        $stats = ['insert' => 0, 'update' => 0, 'same' => 0, 'missing_sku' => 0, 'delete' => 0, 'keep' => 0];
        $bySource = [];
        $rows = [];
        $sourceKeys = [];
        $missingSkus = [];

        foreach ($items as $item) {
            $sku = (string) $item['sku'];
            $code = (string) $item['source_code'];
            if (!isset($skus[$sku])) {
                $stats['missing_sku']++;
                $missingSkus[] = $sku;
                continue;
            }
            if (!isset($sources[$code]) && !$this->dryRun) {
                throw new RuntimeException("Source {$code} not on target site; run structure first");
            }

            $key = $code . '|' . $sku;
            $sourceKeys[$key] = true;
            $qty = (float) $item['quantity'];
            $status = (int) $item['status'];
            $bySource[$code] = ($bySource[$code] ?? 0) + 1;

            if (!isset($existing[$key])) {
                $stats['insert']++;
            } elseif ($existing[$key] === [$qty, $status]) {
                $stats['same']++;
                continue;
            } else {
                $stats['update']++;
            }
            $rows[] = ['source_code' => $code, 'sku' => $sku, 'quantity' => $qty, 'status' => $status];
        }

        // 新站有、舊站沒有的倉庫資料（新站建立商品時自動產生）：數量 0 才刪除
        $delete = [];
        foreach ($existing as $key => [$qty, $status]) {
            if (isset($sourceKeys[$key])) {
                continue;
            }
            if ($qty == 0.0) {
                $delete[] = $key;
            } else {
                $stats['keep']++;
                echo "  [WARN] {$key}: not on old site but quantity {$qty}, kept" . PHP_EOL;
            }
        }
        $stats['delete'] = count($delete);

        if ($missingSkus !== []) {
            $this->logger->skip('InventorySourceItem', 'missing SKUs', implode(',', $missingSkus));
        }

        if (!$this->dryRun) {
            foreach (array_chunk($rows, self::BATCH_SIZE) as $chunk) {
                $db->insertOnDuplicate($table, $chunk, ['quantity', 'status']);
            }
            foreach (array_chunk($delete, self::BATCH_SIZE) as $chunk) {
                $where = [];
                foreach ($chunk as $key) {
                    [$code, $sku] = explode('|', $key, 2);
                    $where[] = $db->quoteInto('(source_code = ?', $code) . $db->quoteInto(' AND sku = ?)', $sku);
                }
                $db->delete($table, implode(' OR ', $where));
            }
        }

        $legacy = $this->syncLegacyStockStatus();

        ksort($bySource);
        foreach ($bySource as $code => $count) {
            echo "  {$code}: {$count}" . PHP_EOL;
        }
        echo ($this->dryRun ? 'Would sync' : 'Synced')
            . " legacy stock status from default source: {$legacy} rows" . PHP_EOL;
        echo sprintf(
            'Summary: %s insert %d, update %d, unchanged %d, delete (not on old site, qty 0) %d, kept %d, skipped (SKU not on target) %d',
            $this->dryRun ? 'would' : 'done',
            $stats['insert'],
            $stats['update'],
            $stats['same'],
            $stats['delete'],
            $stats['keep'],
            $stats['missing_sku']
        ) . PHP_EOL;
    }

    /**
     * default 倉庫的數量 / 狀態同步到 cataloginventory_stock_status（比照 MSI SetDataToLegacyStockStatus）。
     * 直接寫 inventory_source_item 不會經過 MSI 的同步；而預設 Stock 的索引在這張表已有狀態時會沿用舊值，
     * 不同步的話 reindex 後可售數量仍是 0。
     *
     * @return int 需要 / 已經更新的筆數（dry run 時：狀態或數量與 default 倉庫不同的筆數）
     */
    private function syncLegacyStockStatus(): int
    {
        $db = $this->resource->getConnection();
        $status = $this->resource->getTableName('cataloginventory_stock_status');
        $product = $this->resource->getTableName('catalog_product_entity');
        $sourceItem = $this->resource->getTableName('inventory_source_item');

        $join = "{$status} AS css"
            . " INNER JOIN {$product} AS e ON e.entity_id = css.product_id"
            . " INNER JOIN {$sourceItem} AS isi ON isi.sku = e.sku AND isi.source_code = 'default'";
        $where = 'css.website_id = 0 AND (css.qty <> isi.quantity OR css.stock_status <> isi.status)';

        if ($this->dryRun) {
            return (int) $db->fetchOne("SELECT COUNT(*) FROM {$join} WHERE {$where}");
        }

        return $db->query(
            "UPDATE {$join} SET css.qty = isi.quantity, css.stock_status = isi.status WHERE {$where}"
        )->rowCount();
    }

    // ------------------------------------------------------------------
    // 3. 商品庫存設定
    // ------------------------------------------------------------------

    /** @param array<int,array<string,mixed>> $items 舊站 /V1/stockItems/lowStock 的 stock items */
    public function processStockItems(array $items): void
    {
        echo PHP_EOL . '=== Stock items' . ($this->dryRun ? ' (DRY RUN)' : '') . ' ===' . PHP_EOL;

        $productMap = $this->mapStore->load('products');
        if ($productMap === []) {
            throw new RuntimeException('products.json is empty; run products first');
        }

        $db = $this->resource->getConnection();
        $table = $this->resource->getTableName('cataloginventory_stock_item');
        $types = $db->fetchPairs(
            $db->select()->from($this->resource->getTableName('catalog_product_entity'), ['entity_id', 'type_id'])
        );
        $current = $db->fetchAssoc(
            $db->select()->from($table, array_merge(['product_id'], self::STOCK_ITEM_FIELDS))
                ->where('stock_id = 1')->where('website_id = 0')
        );

        $rows = [];
        $stats = ['update' => 0, 'insert' => 0, 'same' => 0, 'missing' => 0];
        $inStock = [];
        $missing = [];

        foreach ($items as $item) {
            $newId = $productMap[(string) $item['product_id']] ?? null;
            if ($newId === null || !isset($types[$newId])) {
                $stats['missing']++;
                $missing[] = (string) $item['product_id'];
                continue;
            }
            $newId = (int) $newId;

            $row = ['product_id' => $newId, 'stock_id' => 1, 'website_id' => 0];
            foreach (self::STOCK_ITEM_FIELDS as $field) {
                $value = $item[$field] ?? null;
                $row[$field] = is_bool($value) ? (int) $value : $value;
            }

            $type = (string) $types[$newId];
            $inStock[$type][(int) $row['is_in_stock']] = ($inStock[$type][(int) $row['is_in_stock']] ?? 0) + 1;

            if (!isset($current[$newId])) {
                $stats['insert']++;
            } elseif ($this->sameStockItem($current[$newId], $row)) {
                $stats['same']++;
                continue;
            } else {
                $stats['update']++;
            }
            $rows[] = $row;
        }

        if ($missing !== []) {
            $this->logger->skip('InventoryStockItem', 'missing old product IDs', implode(',', $missing));
        }

        if (!$this->dryRun) {
            $updateFields = self::STOCK_ITEM_FIELDS;
            foreach (array_chunk($rows, self::BATCH_SIZE) as $chunk) {
                $db->insertOnDuplicate($table, $chunk, $updateFields);
            }
        }

        ksort($inStock);
        foreach ($inStock as $type => $counts) {
            echo "  {$type}: in stock " . ($counts[1] ?? 0) . ', out of stock ' . ($counts[0] ?? 0) . PHP_EOL;
        }
        echo sprintf(
            'Summary: %s update %d, insert %d, unchanged %d, skipped (product not on target) %d',
            $this->dryRun ? 'would' : 'done',
            $stats['update'],
            $stats['insert'],
            $stats['same'],
            $stats['missing']
        ) . PHP_EOL;
    }

    private function sameStockItem(array $current, array $row): bool
    {
        foreach (self::STOCK_ITEM_FIELDS as $field) {
            $a = $current[$field];
            $b = $row[$field];
            if ($a === null || $b === null) {
                if ($a !== $b) {
                    return false;
                }
                continue;
            }
            if (is_numeric($a) && is_numeric($b) ? (float) $a !== (float) $b : (string) $a !== (string) $b) {
                return false;
            }
        }

        return true;
    }
}
