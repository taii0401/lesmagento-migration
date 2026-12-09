<?php

declare(strict_types=1);

// ==========================================
// 1. 載入 Magento Bootstrap
// ==========================================

require_once dirname(__DIR__) . '/app/bootstrap.php';

$bootstrap = \Magento\Framework\App\Bootstrap::create(
    BP,
    $_SERVER
);

$objectManager = $bootstrap->getObjectManager();

// ==========================================
// 2. 設定 Magento Area Code
// ==========================================

$appState = $objectManager->get(
    \Magento\Framework\App\State::class
);

try {
    $appState->setAreaCode('adminhtml');
} catch (\Magento\Framework\Exception\LocalizedException $e) {
    // Area Code 已設定時沿用
}

// ==========================================
// 3. 載入 Migration Classes
// ==========================================

require_once __DIR__ . '/MagentoApiClient.php';
require_once __DIR__ . '/MagentoMigration.php';
require_once __DIR__ . '/MigrationConfig.php';
require_once __DIR__ . '/MigrationPrinter.php';
require_once __DIR__ . '/MigrationLogger.php';

require_once __DIR__ . '/Processors/StoreViewProcessor.php';
require_once __DIR__ . '/Processors/AttributeProcessor.php';
require_once __DIR__ . '/Processors/CategoryProcessor.php';
require_once __DIR__ . '/Processors/ProductProcessor.php';
require_once __DIR__ . '/Processors/ProductRelationProcessor.php';
require_once __DIR__ . '/Processors/ProductTagProcessor.php';
require_once __DIR__ . '/Processors/InventoryProcessor.php';


// ==========================================
// 4. 執行 Migration
// ==========================================

try {

    // --------------------------------------
    // 4-1. 載入共用 Migration Config、Printer
    // --------------------------------------

    $config = new MigrationConfig(
        __DIR__ . '/config.php'
    );

    $printer = new MigrationPrinter();

    echo "Migration Mode: "
        . $config->getMode()
        . PHP_EOL;

    // --------------------------------------
    // 4-2. 初始化 API Client
    // --------------------------------------

    $api = new MagentoApiClient();

    // --------------------------------------
    // 4-3. 初始化 Processors
    // --------------------------------------

    $dryRun = in_array('--dry-run', $argv, true);
    echo 'Execution Mode: '
        . ($dryRun ? 'DRY RUN (Read Only)' : 'APPLY (Write Database)')
        . PHP_EOL;

    // 建立 Processor，並注入共用 Config、Printer、DryRun
    $createProcessor = static function (string $class) use ($objectManager, $config, $printer, $dryRun) {
        $processor = $objectManager->create($class);
        $processor->setConfig($config);
        $processor->setPrinter($printer);
        $processor->setDryRun($dryRun);

        return $processor;
    };

    $storeViewProcessor = $createProcessor(StoreViewProcessor::class); // 商店群組
    $attributeProcessor = $createProcessor(AttributeProcessor::class); // 商品屬性
    $categoryProcessor  = $createProcessor(CategoryProcessor::class);  // 商品分類
    $productProcessor   = $createProcessor(ProductProcessor::class);   // 商品資料
    $productRelationProcessor = $createProcessor(ProductRelationProcessor::class); // 商品關聯
    $productTagProcessor = $createProcessor(ProductTagProcessor::class); // Product Tag
    $inventoryProcessor = $createProcessor(InventoryProcessor::class); // 庫存

    // --------------------------------------
    // 4-4. 初始化 Migration
    // --------------------------------------

    $migration = new MagentoMigration(
        $api,
        $storeViewProcessor,
        $attributeProcessor,
        $categoryProcessor,
        $productProcessor,
        $productRelationProcessor,
        $productTagProcessor,
        $inventoryProcessor
    );

    // --------------------------------------
    // 4-5. 取得執行參數
    // --------------------------------------

    // 第一個非 -- 開頭的參數為執行類型，--dry-run 放前放後都可以
    $positionalArgs = array_values(array_filter(
        array_slice($argv, 1),
        static fn(string $arg): bool => !str_starts_with($arg, '--')
    ));

    // --offset=N 略過前 N 筆、--limit=N 最多處理 N 筆（僅 products、product-relations、product-tags）
    // --cached：庫存使用上次抓取存檔的舊站資料（僅 inventory）
    $offset = 0;
    $limit = null;
    $cached = false;
    foreach (array_slice($argv, 1) as $arg) {
        if (!str_starts_with($arg, '--') || $arg === '--dry-run') {
            continue;
        }
        if ($arg === '--cached') {
            $cached = true;
            continue;
        }
        if (preg_match('/^--(offset|limit)=(\d+)$/D', $arg, $m)) {
            if ($m[1] === 'offset') {
                $offset = (int) $m[2];
            } else {
                $limit = (int) $m[2];
            }
            continue;
        }
        throw new InvalidArgumentException("Unknown option: {$arg}");
    }

    if (count($positionalArgs) !== 1) {
        throw new InvalidArgumentException('Exactly one migration task is required');
    }

    $type = $positionalArgs[0];

    if ($type === null) {
        throw new InvalidArgumentException(
            'Please specify: store_views, catalog_structure, categories, products, product-relations, product-tags, inventory or all'
        );
    }

    // --------------------------------------
    // 4-6. 定義 Migration Tasks
    // --------------------------------------

    $tasks = [
        'store_views' => 'importStoreViews',
        'catalog_structure' => 'importCatalogStructure',
        'categories'        => 'importCategories',
        'products'    => 'importProducts',
        'product-relations' => 'importProductRelations', // 需在 products 全部匯入後執行
        'product-tags' => 'importProductTags', // 需在 products 全部匯入後執行
        'inventory' => 'importInventory', // 庫存（倉庫、Stock、數量），需在 products 全部匯入後執行
    ];

    // --------------------------------------
    // 4-7. 驗證參數
    // --------------------------------------

    if (
        $type !== 'all' &&
        !isset($tasks[$type])
    ) {
        throw new InvalidArgumentException(
            'Invalid migration type: ' . $type
        );
    }

    // --------------------------------------
    // 4-8. 決定執行項目
    // --------------------------------------

    $selectedTasks = $type === 'all'
        ? $tasks
        : [$type => $tasks[$type]];

    if ($offset > 0 || $limit !== null) {
        if (!in_array($type, ['products', 'product-relations', 'product-tags'], true)) {
            throw new InvalidArgumentException('--offset / --limit can only be used with products, product-relations or product-tags');
        }
        $migration->setProductRange($offset, $limit);
    }

    if ($cached) {
        if ($type !== 'inventory') {
            throw new InvalidArgumentException('--cached can only be used with inventory');
        }
        $migration->setUseCachedInventory(true);
    }

    // --------------------------------------
    // 4-9. 執行 Migration
    // --------------------------------------

    foreach ($selectedTasks as $name => $method) {

        echo "=================================\n";
        echo "Starting: {$name}\n";
        echo "=================================\n";

        $migration->{$method}();

        echo "Completed: {$name}\n\n";
    }

    echo "All selected migrations completed.\n";

} catch (Throwable $e) {

    fwrite(
        STDERR,
        "ERROR: {$e->getMessage()}\n"
    );

    exit(1);
}
