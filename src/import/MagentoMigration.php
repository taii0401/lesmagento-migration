<?php

declare(strict_types=1);

require_once __DIR__ . '/MagentoApiClient.php';
require_once __DIR__ . '/MigrationMapStore.php';
require_once __DIR__ . '/Processors/StoreViewProcessor.php';
require_once __DIR__ . '/Processors/ProductProcessor.php';
require_once __DIR__ . '/Processors/ProductRelationProcessor.php';
require_once __DIR__ . '/Processors/ProductTagProcessor.php';
require_once __DIR__ . '/Processors/InventoryProcessor.php';

class MagentoMigration
{
    /**
     * 匯入範圍：只匯入這些舊站分類 ID（含所有子分類）及分類下的商品，例如 [123, 456]
     * [] = 不限制，全部匯入
     *
     * 有指定時：
     * - categories：只匯入指定分類的整棵子樹，以及往上到根的各層上層分類
     * - products：只抓直接掛在子樹分類的商品；configurable / bundle 的子商品（通常沒有分類）另外補抓
     * - 商品掛在範圍外的分類：新站已有對應（分類已全部匯入）就照常指定；沒有對應就略過，不會在新站建立
     */
    private const SCOPE_CATEGORY_IDS = [];
    //private const SCOPE_CATEGORY_IDS = [2]; // 2 => Les Enphants Root Category

    /** 舊站網址過長會回 403（實測 1690 字元可以、2382 字元被擋），整個網址上限 */
    private const MAX_URL_LENGTH = 1800;

    /** 依 SKU / ID 分批查詢時，每批篩選值的長度上限（其餘參數約 400 字元） */
    private const MAX_FILTER_VALUE_LENGTH = 1200;

    /** @var array{subtree:int[],allowed:array<int,bool>}|null 匯入範圍的分類 ID（第一次用到時計算） */
    private ?array $categoryScope = null;

    /** @var array<string,array>|null 舊站分類屬性定義（建立缺少的分類時使用） */
    private ?array $categoryAttributeDefinitions = null;

    /** @var array<int,bool> 已嘗試建立的舊分類 ID，避免每頁重複處理 */
    private array $attemptedCategories = [];

    /** 建立缺少的分類時失敗的次數 */
    private int $categoryErrors = 0;

    /** 商品匯入範圍：略過前 N 筆（依舊站 entity_id 排序） */
    private int $productOffset = 0;

    /** 商品匯入範圍：最多處理幾筆，null = 全部 */
    private ?int $productLimit = null;

    /** 庫存：使用上次抓取存檔的舊站資料（mappings/inventory_*.json），不再打舊站 API */
    private bool $useCachedInventory = false;

    public function __construct(
        private MagentoApiClient $api,
        private StoreViewProcessor $storeViewProcessor, // 商店群組
        private AttributeProcessor $attributeProcessor, // 商品屬性
        private CategoryProcessor $categoryProcessor,  // 商品分類
        private ProductProcessor $productProcessor, // 商品資料
        private ProductRelationProcessor $productRelationProcessor, // 商品關聯
        private ProductTagProcessor $productTagProcessor, // 商品標籤
        private InventoryProcessor $inventoryProcessor // 庫存
    ) {
    }

    /**
     * 設定商品匯入範圍，例如 offset 0 + limit 100 = 第 1～100 筆，下一次 offset 100 從第 101 筆開始
     */
    public function setProductRange(int $offset, ?int $limit): void
    {
        if ($offset < 0 || ($limit !== null && $limit <= 0)) {
            throw new InvalidArgumentException('--offset must be >= 0 and --limit must be > 0');
        }

        $this->productOffset = $offset;
        $this->productLimit = $limit;
    }

    public function setUseCachedInventory(bool $useCached): void
    {
        $this->useCachedInventory = $useCached;
    }

    // 商店群組
    public function importStoreViews(): void
    {
        $endpoints = [
            'websites'     => '/rest/V1/store/websites',
            'store_groups' => '/rest/V1/store/storeGroups',
            'store_views'  => '/rest/V1/store/storeViews',
            'store_configs'=> '/rest/V1/store/storeConfigs',
        ];

        $data = [];
        foreach ($endpoints as $name => $endpoint) {
            echo "Fetching {$name}...\n";
            $data[$name] = $this->api->get($endpoint);
        }

        // Store Group 使用的根分類（新站依名稱比對或建立）
        $rootIds = array_unique(array_filter(array_map(
            static fn(array $group): int => (int) ($group['root_category_id'] ?? 0),
            $data['store_groups']
        )));

        $data['root_categories'] = [];
        foreach ($rootIds as $rootId) {
            echo "Fetching root category {$rootId}...\n";
            $data['root_categories'][$rootId] = $this->api->get(
                "/rest/V1/categories/{$rootId}"
            );
        }

        // 儲存資料
        $this->storeViewProcessor->process($data);
    }

    // 商品屬性
    public function importCatalogStructure(): void
    {
        // 注意：舊站擋掉帶 store code 的路徑（/rest/all、/rest/default 都回 403），只能用 /rest/V1
        // /rest/V1 回傳的選項名稱是預設 Store View 的值；該 Store View 有另設名稱時，會與新站 Admin 名稱比對不到
        // 屬性集
        $sets = $this->fetchAllPages(
            '/rest/V1/products/attribute-sets/sets/list',
            'attribute_sets',
            'attribute_set_id'
        );

        // 屬性群組
        $groups = $this->fetchAllPages(
            '/rest/V1/products/attribute-sets/groups/list',
            'attribute_groups',
            'attribute_group_id'
        );

        // 所有商品屬性的完整設定
        $attributes = $this->fetchAllPages(
            '/rest/V1/products/attributes',
            'attributes',
            'attribute_code'
        );

        $attributeCodes = array_flip(array_column($attributes, 'attribute_code'));

        // 每個屬性集包含哪些屬性（API 不提供屬性所在的群組）
        $setAttributes = [];

        foreach ($sets as $set) {
            $setId = (int) $set['attribute_set_id'];

            echo "Fetching attribute_set {$setId} attributes...\n";

            $result = $this->api->get(
                "/rest/V1/products/attribute-sets/{$setId}/attributes"
            );

            if (!array_is_list($result)) {
                throw new RuntimeException(
                    "Invalid attribute set attributes response: {$setId}"
                );
            }

            $codes = array_column($result, 'attribute_code');

            $unknown = array_diff($codes, array_keys($attributeCodes));
            if ($unknown !== []) {
                throw new RuntimeException(
                    "Attribute set {$setId} references attributes not in attribute list: "
                    . implode(', ', $unknown)
                );
            }

            $setAttributes[$setId] = $codes;
        }

        // Select / Multiselect 的選項：attributes list 已包含 options，不需要逐一呼叫 /options
        $options = [];

        foreach ($attributes as $attribute) {
            $code = (string) $attribute['attribute_code'];

            if (!in_array(
                (string) ($attribute['frontend_input'] ?? ''),
                ['select', 'multiselect'],
                true
            )) {
                continue;
            }

            if (!isset($attribute['options']) || !is_array($attribute['options'])) {
                throw new RuntimeException("Attribute {$code} has no options in API response");
            }

            $options[$code] = $attribute['options'];
        }

        echo 'Fetched: '
            . count($sets) . ' attribute sets, '
            . count($groups) . ' attribute groups, '
            . count($attributes) . ' attributes, '
            . array_sum(array_map('count', $options)) . ' options'
            . PHP_EOL;

        $this->attributeProcessor->process([
            'attribute_sets' => $sets,
            'attribute_groups' => $groups,
            'attributes' => $attributes,
            'set_attributes' => $setAttributes,
            'attribute_options' => $options,
        ]);
    }

    // 商品分類
    public function importCategories(): void
    {
        $categories = $this->fetchAllPages(
            '/rest/V1/categories/list',
            'categories',
            'id'
        );

        // 匯入範圍：只留指定分類的子樹與上層分類
        if (self::SCOPE_CATEGORY_IDS !== []) {
            $allowed = $this->resolveCategoryScope($categories)['allowed'];
            $categories = array_values(array_filter(
                $categories,
                static fn(array $category): bool => isset($allowed[(int) $category['id']])
            ));
            echo 'Category scope ' . implode(',', self::SCOPE_CATEGORY_IDS)
                . ': ' . count($categories) . ' categories (subtree + ancestors)' . PHP_EOL;
        }

        // categories/list 沒有 is_active，改從分類樹取得
        echo "Fetching category tree (is_active)...\n";

        $tree = $this->api->get('/rest/V1/categories?rootCategoryId=1&depth=100');

        $activeMap = [];
        $walk = static function (array $node) use (&$walk, &$activeMap): void {
            if (array_key_exists('is_active', $node)) {
                $activeMap[(int) $node['id']] = (bool) $node['is_active'];
            }

            foreach ($node['children_data'] ?? [] as $child) {
                $walk($child);
            }
        };
        $walk($tree);

        $treeCount = count($activeMap);
        $ids = [];

        // 分類樹 API 會漏掉部分深層分類，缺少的逐筆查詢
        foreach ($categories as $category) {
            $id = (int) $category['id'];
            $ids[$id] = true;

            if (!array_key_exists($id, $activeMap)) {
                echo "Fetching category {$id} (not in tree)...\n";

                $detail = $this->api->get("/rest/V1/categories/{$id}");
                if (!array_key_exists('is_active', $detail)) {
                    throw new RuntimeException("Category {$id}: is_active missing from API detail");
                }
                $activeMap[$id] = (bool) $detail['is_active'];
            }
        }

        foreach ($categories as $i => $category) {
            $id = (int) $category['id'];
            $parentId = (int) ($category['parent_id'] ?? 0);

            // 每個分類的上層都必須在資料內（Root Catalog 除外）
            if ($id !== 1 && $parentId !== 1 && !isset($ids[$parentId])) {
                throw new RuntimeException(
                    "Category {$id} parent {$parentId} not fetched"
                );
            }

            $categories[$i]['is_active'] = $activeMap[$id];
        }

        echo 'Fetched: ' . count($categories) . ' categories'
            . " (is_active from tree: {$treeCount}, fetched individually: "
            . (count($categories) - min($treeCount, count($categories)))
            . ')' . PHP_EOL;

        // 分類屬性定義：新站缺少的分類屬性依此建立，select 選項依此對應
        $attributeDefinitions = $this->fetchAllPages(
            '/rest/V1/categories/attributes',
            'category_attributes',
            'attribute_code'
        );

        $this->categoryProcessor->process(
            $categories,
            array_column($attributeDefinitions, null, 'attribute_code')
        );
    }

    // 商品資料
    public function importProducts(): void
    {
        // 舊站屬性集與網站：用名稱 / 代碼對應到新站 ID
        $sets = $this->fetchAllPages(
            '/rest/V1/products/attribute-sets/sets/list',
            'attribute_sets',
            'attribute_set_id'
        );

        echo "Fetching websites...\n";
        $websites = $this->api->get('/rest/V1/store/websites');

        $this->productProcessor->setSourceCatalog($sets, $websites);

        $pageSize = 100;
        $offset = $this->productOffset;
        $limit = $this->productLimit;

        // 從 offset 所在的頁開始抓，該頁前面多出的商品略過
        $currentPage = intdiv($offset, $pageSize) + 1;
        $skipInPage = $offset % $pageSize;
        $expectedTotal = null;
        $processed = ($currentPage - 1) * $pageSize; // 已抓到第幾筆（含略過的）
        $handled = 0;                                 // 本次實際處理的筆數
        $seenSkus = [];
        $seenIds = [];   // 舊商品 ID（判斷子商品是否已抓過）
        $extraSkus = []; // 範圍模式另外補抓的子商品 SKU

        echo 'Product range: from #' . ($offset + 1)
            . ($limit !== null ? ", limit {$limit}" : ', to the end')
            . PHP_EOL;

        $searchCriteria = [
            'pageSize' => $pageSize,
            'sortOrders' => [
                [
                    // 使用 entity_id ASC 排序，以降低分頁不穩定問題
                    'field' => 'entity_id',
                    'direction' => 'ASC',
                ],
            ],
        ];

        // 匯入範圍：只抓直接掛在子樹分類的商品（category_id 不會自動包含子分類，所以帶整棵子樹）
        $scope = self::SCOPE_CATEGORY_IDS !== [] ? $this->getCategoryScope() : null;
        if ($scope !== null) {
            $searchCriteria['filterGroups'] = [[
                'filters' => [[
                    'field' => 'category_id',
                    'value' => implode(',', $scope['subtree']),
                    'conditionType' => 'in',
                ]],
            ]];
            echo 'Category scope ' . implode(',', self::SCOPE_CATEGORY_IDS)
                . ': ' . count($scope['subtree']) . ' categories in subtree' . PHP_EOL;

            $urlLength = strlen('/rest/V1/products?' . self::query(['searchCriteria' => $searchCriteria + ['currentPage' => 1]]));
            if ($urlLength > self::MAX_URL_LENGTH) {
                throw new RuntimeException(
                    "Category scope too large: products URL {$urlLength} chars > " . self::MAX_URL_LENGTH
                    . ' (old site returns 403); use smaller categories in SCOPE_CATEGORY_IDS'
                );
            }
        }

        do {
            echo "Fetching products page {$currentPage}...\n";

            $query = self::query([
                'searchCriteria' => $searchCriteria + ['currentPage' => $currentPage],
            ]);

            $response = $this->api->get(
                '/rest/V1/products?' . $query
            );

            if (
                !isset($response['items']) ||
                !is_array($response['items']) ||
                !isset($response['total_count'])
            ) {
                throw new RuntimeException(
                    "Invalid products API response at page {$currentPage}"
                );
            }

            $items = $response['items'];
            $total = (int) $response['total_count'];

            if ($expectedTotal === null) {
                $expectedTotal = $total;
                echo "Total source products: {$total}\n";
            } elseif ($total !== $expectedTotal) {
                throw new RuntimeException(
                    'Product total_count changed during migration: '
                    . "{$expectedTotal} => {$total}"
                );
            }

            if ($items === [] && $processed < $expectedTotal) {
                throw new RuntimeException(
                    "Products page {$currentPage} is unexpectedly empty"
                );
            }

            $fetchedCount = count($items);

            // 只處理範圍內的商品
            if ($skipInPage > 0) {
                $items = array_slice($items, $skipInPage);
                $skipInPage = 0;
            }
            if ($limit !== null) {
                $items = array_slice($items, 0, $limit - $handled);
            }

            $rangeCount = count($items); // 範圍內筆數（--offset / --limit 依此計算）

            // 檢查 SKU 及跨頁重複
            $kept = [];
            foreach ($items as $item) {
                $sku = (string) ($item['sku'] ?? '');

                if ($sku === '') {
                    throw new RuntimeException(
                        "Product without SKU at page {$currentPage}"
                    );
                }

                // 前面已當作子商品補抓並處理過
                if (isset($extraSkus[$sku])) {
                    continue;
                }

                if (isset($seenSkus[$sku])) {
                    throw new RuntimeException(
                        "Duplicate source SKU: {$sku}"
                    );
                }

                $seenSkus[$sku] = true;
                $seenIds[(int) ($item['id'] ?? 0)] = true;
                $kept[] = $item;
            }
            $items = $kept;

            // 匯入範圍：補抓子商品、略過範圍外的分類
            if ($scope !== null) {
                $children = $this->fetchChildProducts($items, $seenIds, $seenSkus);
                foreach ($children as $child) {
                    $seenSkus[(string) $child['sku']] = true;
                    $seenIds[(int) ($child['id'] ?? 0)] = true;
                    $extraSkus[(string) $child['sku']] = true;
                }
                if ($children !== []) {
                    echo 'Child products added (outside category scope): ' . count($children) . PHP_EOL;
                }

                $items = array_merge($items, $children);
                // 範圍內、或新站已有對應（例如分類已全部匯入）的分類都保留
                $keepCategories = $scope['allowed'] + (new MigrationMapStore())->load('categories');
                $ignoredLinks = 0;
                foreach ($items as $i => $item) {
                    $items[$i] = $this->removeOutOfScopeCategoryLinks($item, $keepCategories, $ignoredLinks);
                }
                if ($ignoredLinks > 0) {
                    echo "Out-of-scope category links ignored: {$ignoredLinks}\n";
                }
            }

            // 商品使用、但還沒有對應的分類：先建立，商品才能指定分類
            $this->createMissingCategories($items);

            $this->productProcessor->process([
                'items' => $items,
                'total_count' => $total,
            ]);

            $handled += $rangeCount;
            $processed += $fetchedCount;

            if ($processed > $expectedTotal) {
                throw new RuntimeException(
                    "Products fetched exceed total_count: {$processed}"
                );
            }

            echo 'Processed #' . ($offset + 1) . '-#' . ($offset + $handled)
                . " / {$expectedTotal}\n";

            $currentPage++;

        } while ($processed < $expectedTotal && ($limit === null || $handled < $limit));

        echo "Products fetch completed: {$handled}\n";

        if ($offset + $handled < (int) $expectedTotal) {
            echo 'Next run: --offset=' . ($offset + $handled) . PHP_EOL;
        }

        // 單筆失敗不中斷整批，全部跑完後再回報
        $errors = $this->productProcessor->getErrorCount();
        if ($errors > 0 || $this->categoryErrors > 0) {
            throw new RuntimeException(
                "{$errors} products failed to import, "
                . "{$this->categoryErrors} missing-category batches failed; "
                . 'see [ERROR] lines above or logs/'
            );
        }
    }

    /**
     * 商品關聯（configurable 父子、bundle 選項）：只讀 mappings/，不打舊站 API。
     * 必須在全部商品匯入後執行；--offset / --limit 指的是父商品筆數。
     */
    public function importProductRelations(): void
    {
        $this->productRelationProcessor->process($this->productOffset, $this->productLimit);

        $errors = $this->productRelationProcessor->getErrorCount();
        if ($errors > 0) {
            throw new RuntimeException("{$errors} product relations failed; see [ERROR] lines above or logs/");
        }
    }

    /**
     * Product Tag：mappings/product_tags.json 比對新站選項後寫入，不打舊站 API。
     * --offset / --limit 指的是商品筆數（依 SKU 排序）。
     */
    public function importProductTags(): void
    {
        $this->productTagProcessor->process($this->productOffset, $this->productLimit);

        $errors = $this->productTagProcessor->getErrorCount();
        if ($errors > 0) {
            throw new RuntimeException("{$errors} product tags failed; see [ERROR] lines above or logs/");
        }
    }

    /**
     * 庫存（MSI）：倉庫來源、Stock、各倉庫數量、商品庫存設定。
     * 舊站資料抓完先存到 mappings/inventory_*.json；加 --cached 時直接用存檔，不打舊站 API。
     * 各倉庫數量只抓新站現有商品（fetchSourceItems）；商品庫存設定舊站無法依商品篩選，全部抓、寫入時略過新站沒有的商品。
     */
    public function importInventory(): void
    {
        $store = new MigrationMapStore();

        if ($this->useCachedInventory) {
            $data = [];
            foreach (['inventory_structure', 'inventory_source_items', 'inventory_stock_items'] as $name) {
                $data[$name] = $store->load($name);
                if ($data[$name] === []) {
                    throw new RuntimeException("mappings/{$name}.json is empty; run without --cached first");
                }
            }
            $structure = $data['inventory_structure'];
            $sourceItems = $data['inventory_source_items'];
            $stockItems = $data['inventory_stock_items'];

            // 存檔是依 SKU 抓的：新站商品有變動（例如又匯入其他分類）時存檔不完整，不能沿用
            $info = $store->load('inventory_fetch_info');
            if (($info['source_items'] ?? 'all') === 'by_sku'
                && ($info['sku_hash'] ?? '') !== sha1(implode("\n", $this->inventoryProcessor->getTargetSkus()))
            ) {
                throw new RuntimeException(
                    'Target products changed since cached source items were fetched; run inventory without --cached'
                );
            }
            echo 'Using cached inventory data (' . count($sourceItems) . ' source items, '
                . count($stockItems) . ' stock items)' . PHP_EOL;
        } else {
            $structure = [
                'sources' => $this->fetchAllPages('/rest/V1/inventory/sources', 'inventory_sources', 'source_code', 50),
                'stocks' => $this->fetchAllPages('/rest/V1/inventory/stocks', 'inventory_stocks', 'stock_id', 50),
                'links' => $this->fetchPages(
                    'stock_source_links',
                    static fn(int $page, int $size): string => '/rest/V1/inventory/stock-source-links?'
                        . self::query(['searchCriteria' => ['pageSize' => $size, 'currentPage' => $page]]),
                    static fn(array $item): string => $item['stock_id'] . '|' . $item['source_code'],
                    50
                ),
            ];
            $store->save('inventory_structure', $structure);

            [$sourceItems, $fetchInfo] = $this->fetchSourceItems($this->inventoryProcessor->getTargetSkus());
            $store->save('inventory_source_items', $sourceItems);
            $store->save('inventory_fetch_info', $fetchInfo);

            $fields = 'product_id,qty,is_in_stock,min_qty,use_config_min_qty,is_qty_decimal,backorders,'
                . 'use_config_backorders,min_sale_qty,use_config_min_sale_qty,max_sale_qty,use_config_max_sale_qty,'
                . 'low_stock_date,notify_stock_qty,use_config_notify_stock_qty,manage_stock,use_config_manage_stock,'
                . 'stock_status_changed_auto,use_config_qty_increments,qty_increments,use_config_enable_qty_inc,'
                . 'enable_qty_increments,is_decimal_divided';
            // lowStock = 數量 <= qty 的商品，qty 給極大值即全部商品（含 configurable / bundle 父商品）
            // 舊站沒有可依商品篩選的批次 API（商品列表不含 stock_item），只能全部抓；新站沒有的商品在寫入時略過
            $stockItems = $this->fetchPages(
                'stock_items',
                static fn(int $page, int $size): string => '/rest/V1/stockItems/lowStock/?'
                    . self::query(['scopeId' => 0, 'qty' => 999999999, 'currentPage' => $page, 'pageSize' => $size])
                    . '&fields=' . rawurlencode("items[{$fields}],total_count"),
                static fn(array $item): string => (string) $item['product_id']
            );
            $store->save('inventory_stock_items', $stockItems);
        }

        $this->inventoryProcessor->processStructure($structure['sources'], $structure['stocks'], $structure['links']);
        $this->inventoryProcessor->processSourceItems($sourceItems);
        $this->inventoryProcessor->processStockItems($stockItems);
    }

    /**
     * 舊站各倉庫庫存數量，只抓新站現有商品的 SKU。
     * 依 SKU 分批查（網址長度限制）；新站商品很多、依 SKU 查的次數比全部抓還多時，改為全部抓（寫入時略過新站沒有的 SKU）。
     *
     * @param string[] $skus 新站現有商品 SKU（已排序）
     * @return array{0:array,1:array} [source items, 抓取方式（存檔用，--cached 時檢查）]
     */
    private function fetchSourceItems(array $skus): array
    {
        if ($skus === []) {
            throw new RuntimeException('No products on target site; run products first');
        }

        $fields = '&fields=' . rawurlencode('items[sku,source_code,quantity,status],total_count');
        $keyOf = static fn(array $item): string => $item['source_code'] . '|' . $item['sku'];
        $pageSize = 500;

        // 先查舊站總筆數，比較兩種方式的請求次數
        $probe = $this->api->get('/rest/V1/inventory/source-items?'
            . self::query(['searchCriteria' => ['pageSize' => 1, 'currentPage' => 1]]) . $fields);
        if (!isset($probe['total_count'])) {
            throw new RuntimeException('source_items: invalid API response');
        }
        $bulkRequests = (int) ceil((int) $probe['total_count'] / $pageSize);
        $chunks = self::chunkFilterValues($skus); // SKU 放在網址，依長度分批

        // SKU 含逗號時無法用 in 篩選，改為全部抓
        $hasComma = array_filter($skus, static fn(string $sku): bool => str_contains($sku, ',')) !== [];

        if ($hasComma || count($chunks) >= $bulkRequests) {
            echo 'Source items: fetching all (' . count($skus) . " target products, {$bulkRequests} requests)\n";
            $items = $this->fetchPages(
                'source_items',
                static fn(int $page, int $size): string => '/rest/V1/inventory/source-items?'
                    . self::query(['searchCriteria' => ['pageSize' => $size, 'currentPage' => $page]]) . $fields,
                $keyOf,
                $pageSize
            );

            return [$items, ['source_items' => 'all', 'fetched_at' => date('c')]];
        }

        echo 'Source items: fetching by SKU (' . count($skus) . ' target products, '
            . count($chunks) . " requests instead of {$bulkRequests})\n";
        $items = [];
        foreach ($chunks as $i => $chunk) {
            usleep(300000);
            $wanted = array_flip($chunk);
            $chunkItems = $this->fetchPages(
                'source_items ' . ($i + 1) . '/' . count($chunks),
                static fn(int $page, int $size): string => '/rest/V1/inventory/source-items?'
                    . self::query(['searchCriteria' => [
                        'pageSize' => $size,
                        'currentPage' => $page,
                        'filterGroups' => [[
                            'filters' => [[
                                'field' => 'sku',
                                'value' => implode(',', $chunk),
                                'conditionType' => 'in',
                            ]],
                        ]],
                    ]]) . $fields,
                $keyOf,
                $pageSize
            );
            foreach ($chunkItems as $item) {
                // 篩選沒生效時會回傳其他商品，不能繼續
                if (!isset($wanted[(string) $item['sku']])) {
                    throw new RuntimeException('source_items: SKU filter not applied by old site');
                }
                $items[] = $item;
            }
        }

        return [$items, [
            'source_items' => 'by_sku',
            'sku_hash' => sha1(implode("\n", $skus)),
            'fetched_at' => date('c'),
        ]];
    }

    /**
     * 匯入範圍的分類 ID；products 單獨執行時從舊站分類列表計算
     *
     * @return array{subtree:int[],allowed:array<int,bool>}
     */
    private function getCategoryScope(): array
    {
        return $this->categoryScope ??= $this->resolveCategoryScope(
            $this->fetchAllPages('/rest/V1/categories/list', 'categories', 'id')
        );
    }

    /**
     * 依分類 path（例如 1/2/10/123）計算：
     *   subtree = 指定分類及所有子分類（商品依此篩選）
     *   allowed = subtree + 往上到根的各層上層分類（會匯入的分類）
     *
     * @return array{subtree:int[],allowed:array<int,bool>}
     */
    private function resolveCategoryScope(array $categories): array
    {
        $scopeIds = array_map('intval', self::SCOPE_CATEGORY_IDS);
        $subtree = [];
        $ancestors = [];
        $found = [];

        foreach ($categories as $category) {
            $id = (int) $category['id'];
            $path = (string) ($category['path'] ?? '');
            if ($path === '') {
                throw new RuntimeException("Category {$id}: path missing from categories/list");
            }
            $segments = array_map('intval', explode('/', $path));

            foreach ($scopeIds as $scopeId) {
                if (!in_array($scopeId, $segments, true)) {
                    continue;
                }
                $subtree[$id] = true;
                if ($id === $scopeId) {
                    $found[$scopeId] = true;
                    foreach ($segments as $ancestorId) {
                        $ancestors[$ancestorId] = true;
                    }
                }
            }
        }

        $notFound = array_diff($scopeIds, array_keys($found));
        if ($notFound !== []) {
            throw new RuntimeException('Scope categories not found in old site: ' . implode(',', $notFound));
        }

        return $this->categoryScope = [
            'subtree' => array_keys($subtree),
            'allowed' => $subtree + $ancestors,
        ];
    }

    /**
     * 本頁商品的子商品中，還沒抓過的：configurable 用 configurable_product_links（舊商品 ID），
     * bundle 用 bundle_product_options[].product_links[].sku。依網址長度分批查詢。
     *
     * @param array<int,bool>    $seenIds
     * @param array<string,bool> $seenSkus
     */
    private function fetchChildProducts(array $items, array $seenIds, array $seenSkus): array
    {
        $ids = [];
        $skus = [];
        foreach ($items as $item) {
            $ext = $item['extension_attributes'] ?? [];
            foreach ($ext['configurable_product_links'] ?? [] as $childId) {
                if (!isset($seenIds[(int) $childId])) {
                    $ids[(int) $childId] = true;
                }
            }
            foreach ($ext['bundle_product_options'] ?? [] as $option) {
                foreach ($option['product_links'] ?? [] as $link) {
                    $sku = (string) ($link['sku'] ?? '');
                    if ($sku !== '' && !isset($seenSkus[$sku])) {
                        $skus[$sku] = true;
                    }
                }
            }
        }

        $children = [];
        foreach (['entity_id' => array_keys($ids), 'sku' => array_keys($skus)] as $field => $values) {
            foreach (self::chunkFilterValues($values) as $chunk) {
                foreach ($this->fetchProductsIn($field, $chunk) as $child) {
                    $sku = (string) ($child['sku'] ?? '');
                    if ($sku === '') {
                        throw new RuntimeException('Child product without SKU');
                    }
                    if (!isset($seenSkus[$sku])) {
                        $children[$sku] = $child;
                    }
                }
            }
        }

        return array_values($children);
    }

    /**
     * 依欄位值（entity_id / sku）查商品，單頁取回；舊站已刪除的商品只警告
     */
    private function fetchProductsIn(string $field, array $values): array
    {
        usleep(300000);
        echo "Fetching child products by {$field} (" . count($values) . ")...\n";

        $response = $this->api->get('/rest/V1/products?' . self::query([
            'searchCriteria' => [
                'pageSize' => count($values),
                'currentPage' => 1,
                'filterGroups' => [[
                    'filters' => [[
                        'field' => $field,
                        'value' => implode(',', $values),
                        'conditionType' => 'in',
                    ]],
                ]],
            ],
        ]));

        if (!isset($response['items'], $response['total_count']) || !is_array($response['items'])) {
            throw new RuntimeException("Invalid child products API response ({$field})");
        }
        // 篩選沒生效時會回傳全部商品，不能繼續
        if ((int) $response['total_count'] > count($values)) {
            throw new RuntimeException("Child products filter by {$field} not applied by old site");
        }

        $key = $field === 'entity_id' ? 'id' : 'sku';
        $returned = array_map('strval', array_column($response['items'], $key));
        $missing = array_diff(array_map('strval', $values), $returned);
        if ($missing !== []) {
            echo "[WARN] Child products not found in old site ({$field}): " . implode(',', $missing) . PHP_EOL;
        }

        return $response['items'];
    }

    /**
     * 移除商品掛在範圍外、且新站還沒有對應的分類的 category_links，
     * 避免 createMissingCategories 在新站建立這些分類
     *
     * @param array<int,mixed> $allowed 要保留的舊分類 ID（key）
     */
    private function removeOutOfScopeCategoryLinks(array $item, array $allowed, int &$ignored): array
    {
        $links = $item['extension_attributes']['category_links'] ?? null;
        if (!is_array($links)) {
            return $item;
        }

        $kept = array_values(array_filter(
            $links,
            static fn($link): bool => isset($allowed[(int) ($link['category_id'] ?? 0)])
        ));
        $ignored += count($links) - count($kept);
        $item['extension_attributes']['category_links'] = $kept;

        return $item;
    }

    /**
     * 組 query string；[ ] , 不編碼（舊站可正常解析），網址較短。
     * 舊站網址過長會回 403：實測 1690 字元可以、2382 字元被擋，所以篩選值另外依 MAX_FILTER_VALUE_LENGTH 分批。
     */
    private static function query(array $params): string
    {
        return str_replace(
            ['%5B', '%5D', '%2C'],
            ['[', ']', ','],
            http_build_query($params, '', '&', PHP_QUERY_RFC3986)
        );
    }

    /**
     * 篩選值（SKU、ID）依總長度分批，每批用逗號連接後不超過 MAX_FILTER_VALUE_LENGTH
     *
     * @return array<int,array<int,string|int>>
     */
    private static function chunkFilterValues(array $values): array
    {
        $chunks = [];
        $chunk = [];
        $length = 0;
        foreach ($values as $value) {
            $add = strlen((string) $value) + ($chunk === [] ? 0 : 1);
            if ($chunk !== [] && $length + $add > self::MAX_FILTER_VALUE_LENGTH) {
                $chunks[] = $chunk;
                $chunk = [];
                $add = strlen((string) $value);
                $length = 0;
            }
            $chunk[] = $value;
            $length += $add;
        }
        if ($chunk !== []) {
            $chunks[] = $chunk;
        }

        return $chunks;
    }

    /**
     * 分頁抓取，每頁間隔 0.3 秒避免觸發舊站流量限制；檢查總數不變、資料不重複、筆數完整。
     *
     * @param callable(int,int):string $url    頁碼、每頁筆數 => endpoint
     * @param callable(array):string   $keyOf  資料唯一鍵
     */
    private function fetchPages(string $label, callable $url, callable $keyOf, int $pageSize = 500): array
    {
        $all = [];
        $seen = [];
        $total = null;
        $page = 1;

        do {
            if ($page > 1) {
                usleep(300000);
            }
            $response = $this->api->get($url($page, $pageSize));
            if (!isset($response['items'], $response['total_count']) || !is_array($response['items'])) {
                throw new RuntimeException("{$label}: invalid API response at page {$page}");
            }

            $pageTotal = (int) $response['total_count'];
            if ($total === null) {
                $total = $pageTotal;
            } elseif ($pageTotal !== $total) {
                throw new RuntimeException("{$label}: total_count changed during fetch ({$total} => {$pageTotal})");
            }
            if ($response['items'] === [] && count($all) < $total) {
                throw new RuntimeException("{$label}: incomplete pagination (" . count($all) . " / {$total})");
            }

            foreach ($response['items'] as $item) {
                $key = $keyOf($item);
                if (isset($seen[$key])) {
                    throw new RuntimeException("{$label}: duplicate {$key} at page {$page}");
                }
                $seen[$key] = true;
                $all[] = $item;
            }

            if ($page % 20 === 0 || count($all) >= $total) {
                echo "Fetching {$label}: " . count($all) . " / {$total}\n";
            }
            if ($page > intdiv($total, $pageSize) + 1) {
                throw new RuntimeException("{$label}: too many pages");
            }
            $page++;
        } while (count($all) < $total);

        return $all;
    }

    /**
     * 本頁商品的 category_links 中，mappings/categories.json 沒有對應的分類：
     * 從舊站逐筆取得（含尚未對應的上層分類），交給 CategoryProcessor 建立並寫入 Mapping。
     * 建立失敗不中斷商品匯入，該分類會列在商品的 [DEFERRED]。
     */
    private function createMissingCategories(array $items): void
    {
        $map = (new MigrationMapStore())->load('categories');

        $missing = [];
        foreach ($items as $item) {
            $links = $item['extension_attributes']['category_links'] ?? [];
            if (!is_array($links)) {
                continue;
            }
            foreach ($links as $link) {
                $id = (int) ($link['category_id'] ?? 0);
                if ($id > 1 && !isset($map[$id]) && !isset($this->attemptedCategories[$id])) {
                    $missing[$id] = true;
                }
            }
        }

        if ($missing === []) {
            return;
        }

        echo 'Missing category mappings: ' . implode(', ', array_keys($missing)) . PHP_EOL;

        try {
            $categories = [];
            $queue = array_keys($missing);

            while ($queue !== []) {
                $id = array_shift($queue);
                if (isset($categories[$id])) {
                    continue;
                }
                $this->attemptedCategories[$id] = true;

                echo "Fetching category {$id}...\n";
                $detail = $this->api->get("/rest/V1/categories/{$id}");
                if (!array_key_exists('is_active', $detail)) {
                    throw new RuntimeException("Category {$id}: is_active missing from API detail");
                }
                $categories[$id] = $detail;

                // 上層也沒有對應時一併建立（dry run 時上層不會寫入 Mapping，所以每次都要帶上）
                $parentId = (int) ($detail['parent_id'] ?? 0);
                if ($parentId > 1 && !isset($map[$parentId]) && !isset($categories[$parentId])) {
                    $queue[] = $parentId;
                }
            }

            if ($this->categoryAttributeDefinitions === null) {
                $this->categoryAttributeDefinitions = array_column(
                    $this->fetchAllPages(
                        '/rest/V1/categories/attributes',
                        'category_attributes',
                        'attribute_code'
                    ),
                    null,
                    'attribute_code'
                );
            }

            $this->categoryProcessor->process(
                array_values($categories),
                $this->categoryAttributeDefinitions
            );
        } catch (Throwable $e) {
            $this->categoryErrors++;
            echo "[ERROR] Create missing categories: {$e->getMessage()}\n";
        }
    }

    /**
     * 分頁取得 Magento API 資料，確認筆數與 total_count 一致且沒有重複
     */
    private function fetchAllPages(
        string $endpoint,
        string $label,
        string $idKey,
        int $pageSize = 100
    ): array {
        $allItems = [];
        $seen = [];
        $total = null;
        $page = 1;

        do {
            $separator = str_contains($endpoint, '?') ? '&' : '?';

            $url = $endpoint
                . $separator
                . 'searchCriteria[pageSize]=' . $pageSize
                . '&searchCriteria[currentPage]=' . $page;

            echo "Fetching {$label} page {$page}...\n";

            $response = $this->api->get($url);

            if (
                !isset($response['items']) ||
                !is_array($response['items']) ||
                !isset($response['total_count'])
            ) {
                throw new RuntimeException("Invalid API response: {$endpoint}");
            }

            $pageTotal = (int) $response['total_count'];

            if ($total === null) {
                $total = $pageTotal;
            } elseif ($pageTotal !== $total) {
                throw new RuntimeException(
                    "{$label}: total_count changed during fetch ({$total} => {$pageTotal})"
                );
            }

            $items = $response['items'];

            if ($items === [] && count($allItems) < $total) {
                throw new RuntimeException(
                    "{$label}: incomplete pagination (" . count($allItems) . " / {$total})"
                );
            }

            foreach ($items as $item) {
                $key = (string) ($item[$idKey] ?? '');

                if ($key === '') {
                    throw new RuntimeException("{$label}: item without {$idKey}");
                }

                if (isset($seen[$key])) {
                    throw new RuntimeException("{$label}: duplicate {$idKey} {$key}");
                }

                $seen[$key] = true;
                $allItems[] = $item;
            }

            if ($page > intdiv($total, $pageSize) + 1) {
                throw new RuntimeException("{$label}: too many pages");
            }

            $page++;
        } while (count($allItems) < $total);

        if (count($allItems) !== $total) {
            throw new RuntimeException(
                "{$label}: fetched " . count($allItems) . " / {$total}"
            );
        }

        echo "{$label}: fetched {$total} / {$total}\n";

        return $allItems;
    }
}
