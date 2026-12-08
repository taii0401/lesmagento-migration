<?php

declare(strict_types=1);

use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\ProductFactory;
use Magento\Framework\App\ResourceConnection;

require_once dirname(__DIR__) . '/MigrationMapStore.php';

/**
 * Magento 首次商品搬遷（第一階段：先匯入商品主資料與屬性欄位）。
 *
 * 已處理：所有商品類型的主資料、一般 EAV、Table 選項映射、
 *          Attribute Set、Website、Category（缺少對應時由 MagentoMigration 先建立）、
 *          圖片（主圖等欄位 + media gallery，保留舊站路徑；有 base64 內容時另存圖檔）、
 *          Dry Run、SKIP/INSERT。
 * Product Tag：舊站 API 回傳的是標籤物件（label_text、frame_image…），不是 option ID，
 *   不寫入新站欄位；原始資料存到 mappings/product_tags.json（SKU => 標籤），之後再由另外的程式比對轉換。
 *
 * 尚未處理（不阻擋匯入，逐筆記錄於 log 的 [SKIP] [ProductData]，之後另外補）：
 *   影片、庫存、商品關聯（configurable / bundle / product_links）、自訂選項、
 *   tier price、未對應的分類、找不到選項對應或結構化的屬性值、新站沒有的屬性、
 *   來源 Store View 覆寫。
 *
 * 之後比對用的資料（每頁保存一次，dry run 不寫入）：
 *   mappings/products.json           舊商品 ID => 新商品 ID（含已存在而 SKIP 的商品）
 *   mappings/product_relations.json  SKU => configurable / bundle 關聯原始資料（內容是舊站 ID）
 *
 * 單筆商品失敗會記錄後繼續處理下一筆；全部跑完後由 getErrorCount() 回報失敗筆數。
 */
class ProductProcessor
{
    /** 不寫入屬性欄位、原始值另存檔案之後再比對的屬性：attribute_code => mappings 檔名 */
    private const RAW_VALUE_FILES = ['astralweb_product_tag' => 'product_tags'];

    private const TABLE_SOURCE = 'Magento\Eav\Model\Entity\Attribute\Source\Table';

    /** process() 會直接處理的頂層欄位；其他非空欄位都記為未匯入 */
    private const HANDLED_FIELDS = [
        'id', 'sku', 'name', 'attribute_set_id', 'price', 'status', 'visibility',
        'type_id', 'created_at', 'updated_at', 'weight',
        'extension_attributes', 'custom_attributes', 'media_gallery_entries',
    ];

    /** 商品關聯：內容是舊站 ID，不能直接寫入；原始資料存到 product_relations，全部商品匯入後再比對建立 */
    private const RELATION_EXTENSIONS = [
        'configurable_product_options', 'configurable_product_links', 'bundle_product_options',
    ];

    /** extension_attributes 中會處理的欄位 */
    private const HANDLED_EXTENSIONS = ['website_ids', 'category_links'];

    private MigrationConfig $config;
    private MigrationPrinter $printer;
    private MigrationLogger $logger;
    private MigrationMapStore $mapStore;
    private bool $dryRun = true;
    private int $errorCount = 0;

    /** @var array<int,string> */
    private array $sourceSetNames = [];
    /** @var array<int,string> */
    private array $sourceWebsiteCodes = [];
    /** @var array<string,int> */
    private array $targetSetIds = [];
    /** @var array<string,int> */
    private array $targetWebsiteIds = [];
    /** @var array<string,array<string,mixed>> */
    private array $targetAttributes = [];
    /** @var array<string,int> */
    private array $categoryMap = [];
    /** @var array<string,array<string,int|string>> */
    private array $optionMap = [];
    private bool $lookupsLoaded = false;

    public function __construct(
        private ResourceConnection $resource,
        private ProductFactory $productFactory,
        private ProductRepositoryInterface $productRepository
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

    /** 目前為止匯入失敗的商品數 */
    public function getErrorCount(): int
    {
        return $this->errorCount;
    }

    /**
     * 必須在第一次 process() 前呼叫；資料來自舊站 API。
     *
     * @param array<int,array<string,mixed>> $sets
     * @param array<int,array<string,mixed>> $websites
     */
    public function setSourceCatalog(array $sets, array $websites): void
    {
        $this->sourceSetNames = [];
        $this->sourceWebsiteCodes = [];

        foreach ($sets as $set) {
            $id = (int) ($set['attribute_set_id'] ?? 0);
            $name = trim((string) ($set['attribute_set_name'] ?? ''));
            if ($id <= 0 || $name === '') {
                throw new RuntimeException('Invalid source attribute set');
            }
            $this->sourceSetNames[$id] = $name;
        }

        foreach ($websites as $website) {
            $id = (int) ($website['id'] ?? $website['website_id'] ?? -1);
            $code = trim((string) ($website['code'] ?? ''));
            if ($id < 0 || $code === '') {
                throw new RuntimeException('Invalid source website');
            }
            $this->sourceWebsiteCodes[$id] = $code;
        }

        if ($this->sourceSetNames === [] || $this->sourceWebsiteCodes === []) {
            throw new RuntimeException('Source attribute sets / websites are empty');
        }
    }

    /**
     * 每次接收 /V1/products 的單頁 items + total_count。
     */
    public function process(array $data): void
    {
        if (!isset($this->config, $this->printer)) {
            throw new RuntimeException('ProductProcessor is not initialized');
        }
        if ($this->sourceSetNames === [] || $this->sourceWebsiteCodes === []) {
            throw new RuntimeException('Call setSourceCatalog() before process()');
        }
        if (!isset($data['items']) || !is_array($data['items'])) {
            throw new RuntimeException('Invalid products API response: items missing');
        }

        $this->loadLookups();
        $items = $data['items'];
        echo "\n=== Product Migration" . ($this->dryRun ? ' (DRY RUN)' : '') . " ===\n";
        echo 'Current Page Count: ' . count($items)
            . ', Source Total: ' . (int) ($data['total_count'] ?? 0) . PHP_EOL;

        if ($this->dryRun) {
            $skus = array_values(array_filter(array_map(
                static fn(array $item): string => (string) ($item['sku'] ?? ''),
                $items
            )));
            $targetRows = [];
            if ($skus !== []) {
                $db = $this->resource->getConnection();
                $targetRows = $db->fetchAll(
                    $db->select()->from(
                        $this->resource->getTableName('catalog_product_entity')
                    )->where('sku IN (?)', $skus)
                );
            }
            $this->printer->printRows('catalog_product_entity', $items, $targetRows);
        }

        // 原始值另存檔案的屬性（Product Tag）：mappings 檔名 => [SKU => 原始值]
        $rawFiles = [];
        foreach (self::RAW_VALUE_FILES as $file) {
            $rawFiles[$file] = $this->dryRun ? [] : $this->mapStore->load($file);
        }

        // 舊商品 ID => 新商品 ID、SKU => 關聯原始資料
        $productMap = $this->dryRun ? [] : $this->mapStore->load('products');
        $relations = $this->dryRun ? [] : $this->mapStore->load('product_relations');

        // partial：已匯入（或將匯入）但有部分資料留待之後處理
        $counts = ['insert' => 0, 'skip' => 0, 'pending' => 0, 'partial' => 0, 'error' => 0];
        try {
            foreach ($items as $source) {
                $sku = (string) ($source['sku'] ?? '');
                try {
                    if ($sku === '') {
                        throw new RuntimeException('SKU is empty');
                    }
                    // 即使 SKU 已存在也先驗證來源資料，避免錯誤資料被 SKIP 隱藏。
                    $prepared = $this->prepareProduct($source);
                    $existing = $this->findProductBySku($sku);

                    // 已存在的商品也更新原始值，重跑時可補齊
                    foreach (self::RAW_VALUE_FILES as $code => $file) {
                        if (isset($prepared['raw_values'][$code])) {
                            $rawFiles[$file][$sku] = $prepared['raw_values'][$code];
                        } else {
                            unset($rawFiles[$file][$sku]);
                        }
                    }

                    $oldId = (int) ($source['id'] ?? 0);
                    if ($prepared['relations'] !== []) {
                        $relations[$sku] = ['old_id' => $oldId, 'type_id' => $prepared['type_id']]
                            + $prepared['relations'];
                    } else {
                        unset($relations[$sku]);
                    }

                    if ($existing !== null) {
                        if ($oldId > 0) {
                            $productMap[$oldId] = (int) $existing['entity_id'];
                        }
                        echo "[SKIP] Product {$sku} => {$existing['entity_id']}\n";
                        $counts['skip']++;
                        if (!$this->dryRun) {
                            $this->logger->skip('Product', $sku);
                        }
                        // 之前匯入時還沒有圖片的商品：補上圖片
                        $this->fillMissingGallery($sku, (int) $existing['entity_id'], $prepared['media']);
                        continue;
                    }

                    $deferred = implode('; ', $prepared['deferred']);

                    if ($this->dryRun) {
                        echo "[WOULD INSERT] Product {$sku} ({$prepared['type_id']})"
                            . ($prepared['media'] !== [] ? ', images ' . count($prepared['media']) : '')
                            . "\n";
                        if ($deferred !== '') {
                            echo "  [DEFERRED] {$deferred}\n";
                            $counts['partial']++;
                        }
                        $counts['pending']++;
                        continue;
                    }

                    $product = $this->productFactory->create();
                    $product->setStoreId(0);
                    $product->setSku($sku);
                    $product->setTypeId($prepared['type_id']);
                    $product->setAttributeSetId($prepared['attribute_set_id']);
                    $product->setName((string) ($source['name'] ?? ''));
                    $product->setStatus((int) ($source['status'] ?? 2));
                    $product->setVisibility((int) ($source['visibility'] ?? 1));
                    $product->setWebsiteIds($prepared['website_ids']);
                    $product->setCategoryIds($prepared['category_ids']);

                    foreach (['price' => 'setPrice', 'weight' => 'setWeight'] as $field => $method) {
                        if (array_key_exists($field, $source)) {
                            $product->{$method}($source[$field]);
                        }
                    }

                    foreach ($prepared['attributes'] as $code => $value) {
                        $product->setData($code, $value);
                    }

                    $saved = $this->productRepository->save($product);
                    $savedId = (int) $saved->getId();
                    if ($savedId <= 0) {
                        throw new RuntimeException('Repository returned product without ID');
                    }
                    if ($oldId > 0) {
                        $productMap[$oldId] = $savedId;
                    }
                    $this->logger->insert('Product', $sku, "Created ID: {$savedId}");
                    echo "[INSERT] Product {$sku} => {$savedId}\n";
                    $counts['insert']++;

                    // 商品存檔後才有 ID，再寫入圖片；失敗時重跑會由 fillMissingGallery() 補上
                    if ($prepared['media'] !== []) {
                        $this->insertGallery($savedId, $prepared['media']);
                        echo '  [INSERT] images ' . count($prepared['media']) . "\n";
                    }

                    if ($deferred !== '') {
                        echo "  [DEFERRED] {$deferred}\n";
                        $this->logger->skip('ProductData', $sku, "Not imported yet: {$deferred}");
                        $counts['partial']++;
                    }
                } catch (Throwable $e) {
                    // 單筆失敗不中斷整批，記錄後繼續下一筆
                    $counts['error']++;
                    $this->errorCount++;
                    echo "[ERROR] Product {$sku}: {$e->getMessage()}\n";
                    if (!$this->dryRun) {
                        $this->logger->error('Product', $sku, $e->getMessage());
                    }
                }
            }
        } finally {
            // 每頁保存一次，中途失敗也保留已處理商品的原始值
            if (!$this->dryRun) {
                foreach ($rawFiles as $file => $values) {
                    ksort($values, SORT_STRING);
                    $this->mapStore->save($file, $values);
                }
                ksort($productMap, SORT_NUMERIC);
                $this->mapStore->save('products', $productMap);
                ksort($relations, SORT_STRING);
                $this->mapStore->save('product_relations', $relations);
            }
        }

        echo sprintf(
            "Page Summary: insert=%d, skip=%d, pending=%d, partial=%d, error=%d\n",
            $counts['insert'], $counts['skip'], $counts['pending'], $counts['partial'], $counts['error']
        );
        if ($this->dryRun) {
            echo "DRY RUN: no database changes made.\n";
        }
    }

    /**
     * SKU 是新舊 Product ID 不同時的穩定業務鍵。
     * @return array<string,mixed>|null
     */
    private function findProductBySku(string $sku): ?array
    {
        $db = $this->resource->getConnection();
        $table = $this->resource->getTableName('catalog_product_entity');
        $row = $db->fetchRow(
            $db->select()->from($table)->where('sku = ?', $sku)
        );
        return $row === false ? null : $row;
    }

    private function loadLookups(): void
    {
        // 每頁重新讀取：匯入前可能剛建立了缺少的分類
        $this->categoryMap = $this->mapStore->load('categories');

        if ($this->lookupsLoaded) {
            return;
        }
        $this->optionMap = $this->mapStore->load('attribute_options');

        $db = $this->resource->getConnection();
        $typeId = $db->fetchOne(
            $db->select()->from(
                $this->resource->getTableName('eav_entity_type'),
                ['entity_type_id']
            )->where('entity_type_code = ?', 'catalog_product')
        );
        if ($typeId === false) {
            throw new RuntimeException('catalog_product entity type not found');
        }

        $this->targetSetIds = $db->fetchPairs(
            $db->select()->from(
                $this->resource->getTableName('eav_attribute_set'),
                ['attribute_set_name', 'attribute_set_id']
            )->where('entity_type_id = ?', (int) $typeId)
        );
        $this->targetWebsiteIds = $db->fetchPairs(
            $db->select()->from(
                $this->resource->getTableName('store_website'),
                ['code', 'website_id']
            )
        );
        $this->targetAttributes = $db->fetchAssoc(
            $db->select()->from(
                $this->resource->getTableName('eav_attribute'),
                ['attribute_code', 'frontend_input', 'backend_type', 'source_model', 'backend_model', 'attribute_id']
            )->where('entity_type_id = ?', (int) $typeId)
        );
        $this->lookupsLoaded = true;
    }

    /**
     * @return array{type_id:string,attribute_set_id:int,website_ids:array,category_ids:array,
     *               attributes:array,deferred:array<int,string>,raw_values:array<string,mixed>,
 *               media:array<int,array<string,mixed>>,relations:array<string,mixed>}
     */
    private function prepareProduct(array $source): array
    {
        $type = (string) ($source['type_id'] ?? '');
        if ($type === '') {
            throw new RuntimeException('Product type_id is missing');
        }

        $oldSetId = (int) ($source['attribute_set_id'] ?? 0);
        $setName = $this->sourceSetNames[$oldSetId] ?? null;
        if ($setName === null || !isset($this->targetSetIds[$setName])) {
            throw new RuntimeException(
                "Attribute Set mapping missing: old {$oldSetId} ({$setName})"
            );
        }
        if (!isset($source['name']) || (string) $source['name'] === '') {
            throw new RuntimeException('Product name is missing');
        }

        // 留待之後處理的資料，匯入後記錄於 log
        $deferred = [];

        $ext = $source['extension_attributes'] ?? [];
        if (!is_array($ext) || !isset($ext['website_ids']) || !is_array($ext['website_ids'])) {
            throw new RuntimeException('Source website_ids missing; do not assume target website');
        }
        $websiteIds = [];
        foreach ($ext['website_ids'] as $oldWebsiteId) {
            $code = $this->sourceWebsiteCodes[(int) $oldWebsiteId] ?? null;
            if ($code === null || !isset($this->targetWebsiteIds[$code])) {
                throw new RuntimeException("Website mapping missing: {$oldWebsiteId}");
            }
            $websiteIds[] = (int) $this->targetWebsiteIds[$code];
        }

        // 有對應到的分類才指定；沒有分類照樣匯入，未對應的分類留待之後補
        $categoryIds = [];
        $unmappedCategories = [];
        $categoryLinks = $ext['category_links'] ?? [];
        if (!is_array($categoryLinks)) {
            throw new RuntimeException('Invalid category_links');
        }
        foreach ($categoryLinks as $link) {
            $oldCategoryId = (string) (int) ($link['category_id'] ?? 0);
            if (isset($this->categoryMap[$oldCategoryId])) {
                $categoryIds[] = (int) $this->categoryMap[$oldCategoryId];
            } else {
                $unmappedCategories[] = $oldCategoryId;
            }
        }
        if ($unmappedCategories !== []) {
            $deferred[] = 'unmapped categories ' . implode(',', $unmappedCategories);
        }

        [$media, $mediaDeferred] = $this->prepareMedia($source['media_gallery_entries'] ?? []);
        array_push($deferred, ...$mediaDeferred);

        // 庫存、商品關聯等不在本階段匯入，有資料就記錄，避免無聲遺失
        foreach ($source as $field => $value) {
            if (!in_array($field, self::HANDLED_FIELDS, true) && !$this->isEmptyValue($value)) {
                $deferred[] = $this->describe((string) $field, $value);
            }
        }
        $relations = [];
        foreach ($ext as $field => $value) {
            if (in_array($field, self::HANDLED_EXTENSIONS, true) || $this->isEmptyValue($value)) {
                continue;
            }
            // 關聯原始資料另存，仍列在 DEFERRED（尚未寫入新站資料表）
            if (in_array($field, self::RELATION_EXTENSIONS, true)) {
                $relations[$field] = $value;
            }
            $deferred[] = 'extension ' . $this->describe((string) $field, $value);
        }

        if (!isset($source['custom_attributes']) || !is_array($source['custom_attributes'])) {
            throw new RuntimeException('custom_attributes missing from source; cannot ensure complete import');
        }

        $attributes = [];
        $rawValues = [];
        foreach ($source['custom_attributes'] as $attribute) {
            $code = (string) ($attribute['attribute_code'] ?? '');
            if ($code === '') {
                throw new RuntimeException('custom_attribute without attribute_code');
            }
            // 分類已由 category_links 處理
            if ($code === 'category_ids') {
                continue;
            }
            if (!isset($this->targetAttributes[$code])) {
                $deferred[] = "attribute {$code} (not in target)";
                continue;
            }
            $value = $attribute['value'] ?? null;
            $target = $this->targetAttributes[$code];
            $input = (string) $target['frontend_input'];

            // Product Tag：不寫入欄位，原始值另存檔案，之後再比對轉換
            if (isset(self::RAW_VALUE_FILES[$code])) {
                if (!$this->isEmptyValue($value)) {
                    $rawValues[$code] = $value;
                }
                continue;
            }

            if (is_array($value) || is_object($value)) {
                $deferred[] = "attribute {$code} (structured value)";
                continue;
            }

            // 只有選項存在資料庫（Table source）的屬性需要轉換 option ID；其他 source model 的值直接沿用
            $sourceModel = trim((string) ($target['source_model'] ?? ''), '\\ ');
            $usesTableOptions = $sourceModel === '' || $sourceModel === self::TABLE_SOURCE;

            if (in_array($input, ['select', 'multiselect'], true)
                && $usesTableOptions
                && $value !== null && $value !== ''
            ) {
                $oldOptionIds = $input === 'multiselect'
                    ? array_map('trim', explode(',', (string) $value))
                    : [(string) $value];
                $mappedIds = [];
                $missing = [];
                foreach ($oldOptionIds as $oldOptionId) {
                    if (isset($this->optionMap[$code][$oldOptionId])) {
                        $mappedIds[] = (string) $this->optionMap[$code][$oldOptionId];
                    } else {
                        $missing[] = $oldOptionId;
                    }
                }
                // 選項對應不完整就不寫入，避免存成錯誤的 option ID
                if ($missing !== []) {
                    $deferred[] = "attribute {$code} (option mapping missing: " . implode(',', $missing) . ')';
                    continue;
                }
                $value = $input === 'multiselect'
                    ? implode(',', $mappedIds)
                    : $mappedIds[0];
            }
            $attributes[$code] = $value;
        }

        return [
            'type_id' => $type,
            'attribute_set_id' => (int) $this->targetSetIds[$setName],
            'website_ids' => array_values(array_unique($websiteIds)),
            'category_ids' => array_values(array_unique($categoryIds)),
            'attributes' => $attributes,
            'deferred' => $deferred,
            'raw_values' => $rawValues,
            'media' => $media,
            'relations' => $relations,
        ];
    }

    /**
     * 整理舊站 media_gallery_entries：保留檔案路徑；有 base64 內容時一併保留，寫入時另存圖檔。
     *
     * @return array{0:array<int,array<string,mixed>>,1:array<int,string>} [圖片, 未匯入的說明]
     */
    private function prepareMedia(mixed $entries): array
    {
        if ($entries === null || $entries === []) {
            return [[], []];
        }
        if (!is_array($entries)) {
            throw new RuntimeException('Invalid media_gallery_entries');
        }

        $media = [];
        $deferred = [];
        $seenFiles = [];
        foreach ($entries as $entry) {
            $type = (string) ($entry['media_type'] ?? 'image');
            $file = (string) ($entry['file'] ?? '');

            // 影片需要另外的資料表（video），之後再處理
            if ($type !== 'image') {
                $deferred[] = "media {$type} {$file}";
                continue;
            }
            if ($file === '' || isset($seenFiles[$file])) {
                continue;
            }
            // 只接受 /a/b/name.jpg 這類相對路徑，避免寫到 media 目錄以外
            // 只擋「.」或「..」整段的路徑（如 /../x），檔名內含 ".." 是合法的（如 a_..jpg）
            if (!preg_match('#^/[^/]+(/[^/]+)*$#D', $file)
                || array_intersect(explode('/', $file), ['.', '..']) !== []
            ) {
                throw new RuntimeException("Invalid image path: {$file}");
            }

            $base64 = $entry['content']['base64_encoded_data'] ?? null;
            if ($base64 !== null && base64_decode((string) $base64, true) === false) {
                throw new RuntimeException("Invalid base64 image content: {$file}");
            }

            $seenFiles[$file] = true;
            $media[] = [
                'file' => $file,
                'label' => isset($entry['label']) ? (string) $entry['label'] : null,
                'position' => isset($entry['position']) ? (int) $entry['position'] : null,
                'disabled' => !empty($entry['disabled']) ? 1 : 0,
                'base64' => $base64 !== null ? (string) $base64 : null,
            ];
        }

        return [$media, $deferred];
    }

    /** 已存在但沒有任何圖片的商品，補上圖片（之前的版本不匯入圖片） */
    private function fillMissingGallery(string $sku, int $productId, array $media): void
    {
        if ($media === []) {
            return;
        }

        $db = $this->resource->getConnection();
        $count = (int) $db->fetchOne(
            $db->select()
                ->from($this->resource->getTableName('catalog_product_entity_media_gallery_value_to_entity'), ['COUNT(*)'])
                ->where('entity_id = ?', $productId)
        );
        if ($count > 0) {
            return;
        }

        if ($this->dryRun) {
            echo '  [WOULD INSERT] images ' . count($media) . "\n";
            return;
        }

        $this->insertGallery($productId, $media);
        $this->logger->insert('ProductImage', $sku, 'Images: ' . count($media));
        echo '  [INSERT] images ' . count($media) . "\n";
    }

    /**
     * 直接寫入 media gallery 資料表，保留舊站檔案路徑（實體圖檔不存在也照樣寫入）。
     * 有 base64 內容時，寫入 pub/media/catalog/product 下對應路徑（已存在的檔案不覆蓋）。
     */
    private function insertGallery(int $productId, array $media): void
    {
        $attributeId = (int) ($this->targetAttributes['media_gallery']['attribute_id'] ?? 0);
        if ($attributeId <= 0) {
            throw new RuntimeException('Target attribute media_gallery not found');
        }

        foreach ($media as $image) {
            if ($image['base64'] !== null) {
                $this->writeImageFile($image['file'], $image['base64']);
            }
        }

        $db = $this->resource->getConnection();
        $db->beginTransaction();
        try {
            foreach ($media as $image) {
                $db->insert($this->resource->getTableName('catalog_product_entity_media_gallery'), [
                    'attribute_id' => $attributeId,
                    'value' => $image['file'],
                    'media_type' => 'image',
                    'disabled' => $image['disabled'],
                ]);
                $valueId = (int) $db->lastInsertId(
                    $this->resource->getTableName('catalog_product_entity_media_gallery')
                );

                $db->insert($this->resource->getTableName('catalog_product_entity_media_gallery_value_to_entity'), [
                    'value_id' => $valueId,
                    'entity_id' => $productId,
                ]);
                $db->insert($this->resource->getTableName('catalog_product_entity_media_gallery_value'), [
                    'value_id' => $valueId,
                    'store_id' => 0,
                    'entity_id' => $productId,
                    'label' => $image['label'],
                    'position' => $image['position'],
                    'disabled' => $image['disabled'],
                ]);
            }
            $db->commit();
        } catch (Throwable $e) {
            $db->rollBack();
            throw new RuntimeException('Insert images failed: ' . $e->getMessage(), 0, $e);
        }
    }

    private function writeImageFile(string $file, string $base64): void
    {
        $path = BP . '/pub/media/catalog/product' . $file;
        if (is_file($path)) {
            return;
        }

        $dir = dirname($path);
        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new RuntimeException("Cannot create image directory: {$dir}");
        }
        if (file_put_contents($path, base64_decode($base64, true), LOCK_EX) === false) {
            throw new RuntimeException("Cannot write image file: {$file}");
        }
    }

    private function isEmptyValue(mixed $value): bool
    {
        return $value === null || $value === '' || $value === [];
    }

    /** 未匯入欄位的簡短描述，例如 media_gallery_entries(3) */
    private function describe(string $field, mixed $value): string
    {
        return is_array($value) ? "{$field}(" . count($value) . ')' : $field;
    }
}
