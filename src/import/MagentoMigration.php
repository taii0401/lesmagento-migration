<?php

declare(strict_types=1);

require_once __DIR__ . '/MagentoApiClient.php';
require_once __DIR__ . '/Processors/StoreViewProcessor.php';
require_once __DIR__ . '/Processors/ProductProcessor.php';

class MagentoMigration
{
    public function __construct(
        private MagentoApiClient $api,
        private StoreViewProcessor $storeViewProcessor,
        private ProductProcessor $productProcessor
    ) {
    }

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

    public function importProducts(): void
    {
        $endpoint = '/rest/V1/products?' . http_build_query([
            'searchCriteria[pageSize]' => 10,
            'searchCriteria[currentPage]' => 1,
        ]);

        $data = $this->api->get($endpoint);

        $this->productProcessor->process($data);
    }
}