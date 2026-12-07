<?php

declare(strict_types=1);

require_once __DIR__ . '/MagentoApiClient.php';
require_once __DIR__ . '/Processors/StoreViewProcessor.php';
require_once __DIR__ . '/Processors/ProductProcessor.php';

class MagentoMigration
{
    public function __construct(
        private MagentoApiClient $api,
        private StoreViewProcessor $storeViewProcessor, // 商店群組
        private AttributeProcessor $attributeProcessor, // 商品屬性
        private CategoryProcessor $categoryProcessor,  // 商品分類
        private ProductProcessor $productProcessor
    ) {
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

    public function importProducts(): void
    {
        $endpoint = '/rest/V1/products?' . http_build_query([
            'searchCriteria[pageSize]' => 10,
            'searchCriteria[currentPage]' => 1,
        ]);

        $data = $this->api->get($endpoint);

        $this->productProcessor->process($data);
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
