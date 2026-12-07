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

    // StoreViewProcessor 商店群組
    $storeViewProcessor = $objectManager->create(
        StoreViewProcessor::class
    );

    // 注入共用 Config、Printer
    $storeViewProcessor->setConfig($config);
    $storeViewProcessor->setPrinter($printer);

    // 預設正式執行，指定 --dry-run 才只檢查
    $dryRun = in_array('--dry-run', $argv, true);
    $storeViewProcessor->setDryRun($dryRun);

    echo 'Execution Mode: '
        . ($dryRun ? 'DRY RUN (Read Only)' : 'APPLY (Write Database)')
        . PHP_EOL;


    // AttributeProcessor 商品屬性
    $attributeProcessor = $objectManager->create(
        AttributeProcessor::class
    );

    $attributeProcessor->setConfig($config);
    $attributeProcessor->setPrinter($printer);
    $attributeProcessor->setDryRun($dryRun);


    // CategoryProcessor 商品分類
    $categoryProcessor = $objectManager->create(
        CategoryProcessor::class
    );

    $categoryProcessor->setConfig($config);
    $categoryProcessor->setPrinter($printer);
    $categoryProcessor->setDryRun($dryRun);


    // ProductProcessor 暫時維持原本方式
    $productProcessor = new ProductProcessor();

    // --------------------------------------
    // 4-4. 初始化 Migration
    // --------------------------------------

    $migration = new MagentoMigration(
        $api,
        $storeViewProcessor,
        $attributeProcessor,
        $categoryProcessor,
        $productProcessor
    );

    // --------------------------------------
    // 4-5. 取得執行參數
    // --------------------------------------

    // 第一個非 -- 開頭的參數為執行類型，--dry-run 放前放後都可以
    $positionalArgs = array_values(array_filter(
        array_slice($argv, 1),
        static fn(string $arg): bool => !str_starts_with($arg, '--')
    ));

    $allowedOptions = ['--dry-run'];
    foreach (array_slice($argv, 1) as $arg) {
        if (str_starts_with($arg, '--') && !in_array($arg, $allowedOptions, true)) {
            throw new InvalidArgumentException("Unknown option: {$arg}");
        }
    }

    if (count($positionalArgs) !== 1) {
        throw new InvalidArgumentException('Exactly one migration task is required');
    }

    $type = $positionalArgs[0];

    if ($type === null) {
        throw new InvalidArgumentException(
            'Please specify: store_views, catalog_structure, categories, products or all'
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
