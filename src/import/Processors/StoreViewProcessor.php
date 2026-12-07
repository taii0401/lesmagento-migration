<?php

declare(strict_types=1);

use Magento\Framework\App\ResourceConnection;
use Magento\Store\Model\WebsiteFactory;
use Magento\Store\Model\GroupFactory;
use Magento\Store\Model\StoreFactory;
use Magento\Store\Model\ResourceModel\Website as WebsiteResource;
use Magento\Store\Model\ResourceModel\Group as GroupResource;
use Magento\Store\Model\ResourceModel\Store as StoreResource;
use Magento\Store\Api\StoreConfigManagerInterface;
use Magento\Store\Api\Data\StoreConfigInterface;
use Magento\Framework\Reflection\DataObjectProcessor;
use Magento\Catalog\Model\Category;
use Magento\Catalog\Model\CategoryFactory;
use Magento\Catalog\Model\ResourceModel\Category as CategoryResource;
use Magento\Catalog\Model\ResourceModel\Category\CollectionFactory as CategoryCollectionFactory;

require_once dirname(__DIR__) . '/MigrationLogger.php';
require_once dirname(__DIR__) . '/MigrationConfig.php';
require_once dirname(__DIR__) . '/MigrationMapStore.php';

class StoreViewProcessor
{
    private MigrationConfig $config;
    private MigrationPrinter $printer;
    private MigrationLogger $logger;
    private bool $dryRun = true;
    private array $stats = ['insert' => 0, 'skip' => 0, 'pending' => 0, 'error' => 0];

    /** @var array<int,int|null> 舊 Root Category ID => 新 Root Category ID（dry run 尚未建立時為 null） */
    private array $rootCategoryMap = [];

    /**
     * @var array<int,int> 依 Store Group 結構決定的 舊 Root Category ID => 新 Root Category ID
     * 寫入 mappings/categories.json，CategoryProcessor 以此辨識根分類
     */
    private array $groupRootMap = [];

    public function __construct(
        private ResourceConnection $resource,
        private WebsiteFactory $websiteFactory,
        private WebsiteResource $websiteResource,
        private GroupFactory $groupFactory,
        private GroupResource $groupResource,
        private StoreFactory $storeFactory,
        private StoreResource $storeResource,
        private StoreConfigManagerInterface $storeConfigManager,
        private DataObjectProcessor $dataObjectProcessor,
        private CategoryFactory $categoryFactory,
        private CategoryResource $categoryResource,
        private CategoryCollectionFactory $categoryCollectionFactory
    ) {
        $this->logger = new MigrationLogger();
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

    public function process(array $data): void
    {
        if (!isset($this->config)) {
            throw new RuntimeException(
                'MigrationConfig is not initialized'
            );
        }

        if ($this->dryRun) {
            if (!isset($this->printer)) {
                throw new RuntimeException(
                    'MigrationPrinter is not initialized'
                );
            }

            $this->printTables($data);
        }

        echo "\n=== Store / Website Migration"
            . ($this->dryRun ? ' (DRY RUN)' : '')
            . " ===\n";

        try {
            $websiteMap = $this->processWebsites(
                $data['websites'] ?? []
            );

            $groupMap = $this->processGroups(
                $data['store_groups'] ?? [],
                $websiteMap,
                $data['root_categories'] ?? []
            );

            $this->processStores(
                $data['store_views'] ?? [],
                $websiteMap,
                $groupMap
            );

            $this->saveRootCategoryMapping();

            echo "\nstore_configs fetched: "
                . count($data['store_configs'] ?? [])
                . " (not imported)\n";

        } catch (Throwable $e) {
            $this->stats['error']++;

            $this->logger->error(
                'StoreMigration',
                'execution',
                $e->getMessage()
            );

            throw $e;

        } finally {
            echo "\n=== Migration Summary ===\n";

            foreach ($this->stats as $key => $count) {
                echo "{$key}: {$count}\n";
            }

            if ($this->dryRun) {
                echo "\nDRY RUN: no database changes made.\n";
            }
        }
    }

    /**
     * Dry Run：印出舊 Magento API 與新 Magento DB 的原始資料
     */
    private function printTables(array $data): void
    {
        $db = $this->resource->getConnection();

        $tables = [
            'websites' => 'store_website',
            'store_groups' => 'store_group',
            'store_views' => 'store',
        ];

        foreach ($tables as $apiKey => $tableName) {
            $table = $this->resource->getTableName($tableName);

            $newRows = $db->fetchAll(
                $db->select()->from($table)
            );

            $this->printer->printRows(
                $tableName,
                $data[$apiKey] ?? [],
                $newRows
            );
        }

        // Root Categories（Store Group 使用的根分類）
        $this->printer->printRows(
            'root_categories',
            array_map(
                static fn(array $c): array => [
                    'id' => $c['id'] ?? null,
                    'name' => $c['name'] ?? null,
                    'parent_id' => $c['parent_id'] ?? null,
                    'path' => $c['path'] ?? null,
                    'level' => $c['level'] ?? null,
                    'is_active' => $c['is_active'] ?? null,
                ],
                array_values($data['root_categories'] ?? [])
            ),
            $this->getNewRootCategories()
        );

        // store_configs 不是資料表，是各 Store View 套用 core_config_data 後的結果
        // 新站用同一支 API（StoreConfigManager）取得，欄位才能跟舊站一對一比較
        $this->printer->printRows(
            'store_configs',
            $data['store_configs'] ?? [],
            $this->getNewStoreConfigs()
        );
    }

    /**
     * 新 Magento 的 Store Configs，格式與 /rest/V1/store/storeConfigs 相同
     */
    private function getNewStoreConfigs(): array
    {
        $rows = [];

        foreach ($this->storeConfigManager->getStoreConfigs() as $storeConfig) {
            $rows[] = $this->dataObjectProcessor->buildOutputDataArray(
                $storeConfig,
                StoreConfigInterface::class
            );
        }

        return $rows;
    }

    /** @return array<int,int|null> Source website ID => local website ID (null means pending) */
    private function processWebsites(array $websites): array
    {
        $map = [0 => 0];
        foreach ($websites as $website) {
            $oldId = (int) ($website['id'] ?? -1);
            $oldCode = (string) ($website['code'] ?? '');
            if ($oldId === 0 && $oldCode === 'admin') {
                continue;
            }
            if ($oldId <= 0 || $oldCode === '') {
                throw new RuntimeException('Invalid source website');
            }

            $code = $this->config->mapCode('website', $oldCode);
            $existing = $this->findRow('store_website', $code);
            if ($existing !== null) {
                $map[$oldId] = (int) $existing['website_id'];
                $this->reportSkip('Website', $code);
                continue;
            }
            if ($this->dryRun) {
                $map[$oldId] = null;
                $this->reportPending('Website', $code, 'WOULD INSERT');
                continue;
            }

            $model = $this->websiteFactory->create();
            $model->setCode($code);
            $model->setName((string) ($website['name'] ?? $code));
            $model->setSortOrder((int) ($website['sort_order'] ?? 0));
            $model->setIsDefault(0); // 不覆蓋本機預設 Website
            $this->websiteResource->save($model);
            $newId = (int) $model->getId();
            if ($newId <= 0) {
                throw new RuntimeException("Website {$code} was not assigned an ID");
            }
            $map[$oldId] = $newId;
            $this->reportInsert('Website', $code, $newId);
        }
        return $map;
    }

    /**
     * @param array<int,int|null> $websiteMap
     * @param array<int,array> $rootCategories 舊 Root Category ID => 舊 API 分類資料
     * @return array<int,int|null>
     */
    private function processGroups(array $groups, array $websiteMap, array $rootCategories): array
    {
        $map = [0 => 0];
        foreach ($groups as $group) {
            $oldId = (int) ($group['id'] ?? -1);
            if ($oldId === 0) {
                continue;
            }
            $oldCode = (string) ($group['code'] ?? '');
            $oldWebsiteId = (int) ($group['website_id'] ?? -1);
            if ($oldId < 0 || $oldCode === '' || !array_key_exists($oldWebsiteId, $websiteMap)) {
                throw new RuntimeException("Invalid source store group: {$oldCode}");
            }
            $code = $this->config->mapCode('store_group', $oldCode);
            // null = Website 尚未建立（只會發生在 dry run），仍繼續往下檢查
            $websiteId = $websiteMap[$oldWebsiteId];
            if ($websiteId === null && !$this->dryRun) {
                throw new RuntimeException("Missing website mapping for group {$code}");
            }
            if ($websiteId !== null && $websiteId <= 0) {
                throw new RuntimeException("Invalid target website for group {$code}");
            }
            $existing = $this->findRow('store_group', $code);
            if ($existing !== null) {
                if ($websiteId === null || (int) $existing['website_id'] !== $websiteId) {
                    throw new RuntimeException("StoreGroup {$code}: website mismatch");
                }
                $map[$oldId] = (int) $existing['group_id'];
                $this->addGroupRoot($code, (int) ($group['root_category_id'] ?? 0), (int) $existing['root_category_id']);
                $this->reportSkip('StoreGroup', $code);
                continue;
            }

            $rootId = $this->resolveRootCategory(
                $code,
                (int) ($group['root_category_id'] ?? 0),
                $rootCategories
            );
            if ($this->dryRun) {
                $map[$oldId] = null;
                $this->reportPending('StoreGroup', $code, 'WOULD INSERT');
                continue;
            }

            $model = $this->groupFactory->create();
            $model->setCode($code);
            $model->setName((string) ($group['name'] ?? $code));
            $model->setWebsiteId($websiteId);
            $model->setRootCategoryId($rootId);
            $this->groupResource->save($model);
            $newId = (int) $model->getId();
            if ($newId <= 0) {
                throw new RuntimeException("StoreGroup {$code} was not assigned an ID");
            }
            $map[$oldId] = $newId;
            $this->addGroupRoot($code, (int) ($group['root_category_id'] ?? 0), (int) $rootId);

            $website = $this->websiteFactory->create();
            $this->websiteResource->load($website, $websiteId);
            if (!(int) $website->getDefaultGroupId()) {
                $website->setDefaultGroupId($newId);
                $this->websiteResource->save($website);
            }
            $this->reportInsert('StoreGroup', $code, $newId);
        }
        return $map;
    }

    /** @param array<int,int|null> $websiteMap @param array<int,int|null> $groupMap */
    private function processStores(array $stores, array $websiteMap, array $groupMap): void
    {
        foreach ($stores as $store) {
            $oldId = (int) ($store['id'] ?? -1);
            $oldCode = (string) ($store['code'] ?? '');
            if ($oldId === 0 && $oldCode === 'admin') {
                continue;
            }
            $oldWebsiteId = (int) ($store['website_id'] ?? -1);
            $oldGroupId = (int) ($store['store_group_id'] ?? $store['group_id'] ?? -1);
            if ($oldId <= 0 || $oldCode === '' ||
                !array_key_exists($oldWebsiteId, $websiteMap) ||
                !array_key_exists($oldGroupId, $groupMap)) {
                throw new RuntimeException("Invalid source store view: {$oldCode}");
            }

            $code = $this->config->mapCode('store_view', $oldCode);
            $websiteId = $websiteMap[$oldWebsiteId];
            $groupId = $groupMap[$oldGroupId];
            // null = 上層尚未建立（只會發生在 dry run），仍繼續往下檢查
            if (($websiteId === null || $groupId === null) && !$this->dryRun) {
                throw new RuntimeException("Missing website/group mapping for store {$code}");
            }
            $existing = $this->findRow('store', $code);
            if ($existing !== null) {
                if ($websiteId === null || $groupId === null ||
                    (int) $existing['website_id'] !== $websiteId ||
                    (int) $existing['group_id'] !== $groupId) {
                    throw new RuntimeException("StoreView {$code}: website/group mismatch");
                }
                $this->reportSkip('StoreView', $code);
                continue;
            }
            if ($this->dryRun) {
                $this->reportPending('StoreView', $code, 'WOULD INSERT');
                continue;
            }

            $model = $this->storeFactory->create();
            $model->setCode($code);
            $model->setName((string) ($store['name'] ?? $code));
            $model->setWebsiteId($websiteId);
            $model->setGroupId($groupId);
            $model->setIsActive((int) ($store['is_active'] ?? 1));
            $model->setSortOrder((int) ($store['sort_order'] ?? 0));
            $this->storeResource->save($model);
            $newId = (int) $model->getId();
            if ($newId <= 0) {
                throw new RuntimeException("StoreView {$code} was not assigned an ID");
            }

            $group = $this->groupFactory->create();
            $this->groupResource->load($group, $groupId);
            if (!(int) $group->getDefaultStoreId()) {
                $group->setDefaultStoreId($newId);
                $this->groupResource->save($group);
            }
            $this->reportInsert('StoreView', $code, $newId);
        }
    }

    /** 記錄 Store Group 的 舊根分類 => 新根分類；同一個舊根分類對應到不同新根分類時中止 */
    private function addGroupRoot(string $groupCode, int $oldRootId, int $newRootId): void
    {
        if ($oldRootId <= 0 || $newRootId <= 0) {
            return;
        }
        if (isset($this->groupRootMap[$oldRootId]) && $this->groupRootMap[$oldRootId] !== $newRootId) {
            throw new RuntimeException(
                "Root category {$oldRootId} maps to both {$this->groupRootMap[$oldRootId]} and {$newRootId} "
                . "(store group {$groupCode})"
            );
        }
        $this->groupRootMap[$oldRootId] = $newRootId;
    }

    /**
     * 根分類對應寫入 mappings/categories.json（供 CategoryProcessor 使用）
     * 已有不同的對應時中止，不覆蓋
     */
    private function saveRootCategoryMapping(): void
    {
        if ($this->groupRootMap === []) {
            return;
        }

        $mapStore = new MigrationMapStore();
        $categoryMap = $mapStore->load('categories');
        $changed = false;

        foreach ($this->groupRootMap as $oldRootId => $newRootId) {
            $current = isset($categoryMap[$oldRootId]) ? (int) $categoryMap[$oldRootId] : null;
            if ($current === $newRootId) {
                continue;
            }
            if ($current !== null) {
                throw new RuntimeException(
                    "mappings/categories.json: root category {$oldRootId} is mapped to {$current}, "
                    . "but store groups use {$newRootId}"
                );
            }
            echo '[' . ($this->dryRun ? 'WOULD MAP' : 'MAP') . "] RootCategory: {$oldRootId} => {$newRootId}\n";
            $categoryMap[$oldRootId] = $newRootId;
            $changed = true;
        }

        if ($changed && !$this->dryRun) {
            $mapStore->save('categories', $categoryMap);
            echo 'Root category mapping saved: ' . $mapStore->path('categories') . PHP_EOL;
        }
    }

    private function findRow(string $tableName, string $code): ?array
    {
        $db = $this->resource->getConnection();
        $table = $this->resource->getTableName($tableName);
        $row = $db->fetchRow($db->select()->from($table)->where('code = ?', $code));
        return $row === false ? null : $row;
    }

    /**
     * 取得 Store Group 要用的新 Root Category ID
     *
     * 1. config 的 root_category_map 有指定 → 使用指定 ID
     * 2. 新站已有同名的根分類 → 沿用
     * 3. 都沒有 → 依舊站根分類名稱建立（dry run 只回報，回傳 null）
     *
     * 不會修改新站原有的分類。
     */
    private function resolveRootCategory(string $groupCode, int $oldRootId, array $rootCategories): ?int
    {
        $mappedId = $this->config->getRootCategoryId($groupCode);
        if ($mappedId !== null) {
            if (!$this->categoryExists($mappedId)) {
                throw new RuntimeException("Root category {$mappedId} for {$groupCode} does not exist");
            }
            return $mappedId;
        }

        if ($oldRootId <= 0) {
            throw new RuntimeException("StoreGroup {$groupCode} has no source root category");
        }

        // 多個 Store Group 共用同一個舊根分類時，只處理一次
        if (array_key_exists($oldRootId, $this->rootCategoryMap)) {
            return $this->rootCategoryMap[$oldRootId];
        }

        $name = trim((string) ($rootCategories[$oldRootId]['name'] ?? ''));
        if ($name === '') {
            throw new RuntimeException("Source root category {$oldRootId} for {$groupCode} not found");
        }

        $existingId = $this->findRootCategoryByName($name);
        if ($existingId !== null) {
            $this->reportSkip('RootCategory', "{$name} => {$existingId}");
            return $this->rootCategoryMap[$oldRootId] = $existingId;
        }

        if ($this->dryRun) {
            $this->reportPending('RootCategory', $name, 'WOULD INSERT');
            return $this->rootCategoryMap[$oldRootId] = null;
        }

        $category = $this->categoryFactory->create();
        $category->setStoreId(0);
        $category->setAttributeSetId($category->getDefaultAttributeSetId());
        $category->setPath((string) Category::TREE_ROOT_ID);
        $category->setName($name);
        $category->setIsActive((bool) ($rootCategories[$oldRootId]['is_active'] ?? true));
        $this->categoryResource->save($category);

        $newId = (int) $category->getId();
        if ($newId <= 0) {
            throw new RuntimeException("RootCategory {$name} was not assigned an ID");
        }

        $this->reportInsert('RootCategory', $name, $newId);
        return $this->rootCategoryMap[$oldRootId] = $newId;
    }

    /**
     * 依名稱（Admin Store 的值）找新站的根分類（level 1）
     */
    private function findRootCategoryByName(string $name): ?int
    {
        $ids = $this->categoryCollectionFactory->create()
            ->setStoreId(0)
            ->addAttributeToFilter('level', 1)
            ->addAttributeToFilter('name', $name)
            ->getAllIds();

        if (count($ids) > 1) {
            throw new RuntimeException(
                "Multiple root categories named {$name}: " . implode(', ', $ids)
            );
        }

        return $ids === [] ? null : (int) $ids[0];
    }

    /**
     * 新站所有根分類（level <= 1）
     */
    private function getNewRootCategories(): array
    {
        $rows = [];
        $collection = $this->categoryCollectionFactory->create()
            ->setStoreId(0)
            ->addAttributeToSelect(['name', 'is_active'])
            ->addAttributeToFilter('level', ['lteq' => 1])
            ->setOrder('entity_id', 'ASC');

        foreach ($collection as $category) {
            $rows[] = [
                'id' => $category->getId(),
                'name' => $category->getName(),
                'parent_id' => $category->getParentId(),
                'path' => $category->getPath(),
                'level' => $category->getLevel(),
                'is_active' => $category->getIsActive(),
            ];
        }

        return $rows;
    }

    private function categoryExists(int $id): bool
    {
        $db = $this->resource->getConnection();
        $table = $this->resource->getTableName('catalog_category_entity');
        return $db->fetchOne(
            $db->select()->from($table, ['entity_id'])->where('entity_id = ?', $id)
        ) !== false;
    }

    private function reportSkip(string $type, string $code): void
    {
        echo "[SKIP] {$type}: {$code}" . PHP_EOL;
        $this->stats['skip']++;
        if (!$this->dryRun) {
            $this->logger->skip($type, $code);
        }
    }

    private function reportInsert(string $type, string $code, int $newId): void
    {
        echo "[INSERT] {$type}: {$code} => {$newId}" . PHP_EOL;
        $this->stats['insert']++;
        $this->logger->insert($type, $code, "Created ID: {$newId}");
    }

    private function reportPending(string $type, string $code, string $reason): void
    {
        echo "[{$reason}] {$type}: {$code}" . PHP_EOL;
        $this->stats['pending']++;
    }
}
