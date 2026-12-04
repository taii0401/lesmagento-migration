<?php

declare(strict_types=1);

/**
 * Test Old Magento REST API
 *
 * GET /rest/V1/store/storeViews
 *
 * Configuration:
 * LesmagentoMigration/.env
 */

// ======================================
// 1. 讀取專案根目錄 .env
// ======================================

// 使用專案根目錄 .env
$envPaths = [
    dirname(__DIR__) . '/import/.env',
];

$envPath = null;

foreach ($envPaths as $path) {
    if (is_readable($path)) {
        $envPath = $path;
        break;
    }
}

if ($envPath === null) {
    exit("ERROR: 找不到可讀取的 .env\n");
}

$config = parse_ini_file(
    $envPath,
    false,
    INI_SCANNER_RAW
);

if ($config === false) {
    exit("ERROR: .env 讀取失敗\n");
}


// ======================================
// 2. 取得原 Magento API 設定
// ======================================

$baseUrl = rtrim(
    trim($config['MAGENTO_BASE_URL'] ?? ''),
    '/'
);

$accessToken = trim(
    $config['MAGENTO_ACCESS_TOKEN'] ?? ''
);
echo $baseUrl;

if ($baseUrl === '' || $accessToken === '') {
    exit("ERROR: 請檢查 MAGENTO_BASE_URL 與 MAGENTO_ACCESS_TOKEN\n");
}

if (!str_starts_with($baseUrl, 'https://')) {
    exit("ERROR: Base URL 必須使用 HTTPS\n");
}

// ======================================
// 3. API Endpoint
// ======================================

$endpoint = '/rest/V1/store/storeViews';

$url = $baseUrl . $endpoint;

echo "=====================================\n";
echo "Old Magento API Test\n";
echo "=====================================\n";
echo "URL: {$url}\n";
echo "Method: GET\n\n";

// ======================================
// 4. 使用 cURL 呼叫 API
// ======================================

if (!extension_loaded('curl')) {
    exit("ERROR: PHP cURL Extension 未啟用\n");
}

$ch = curl_init($url);

curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_HTTPGET => true,
    CURLOPT_HTTPHEADER => [
        'Authorization: Bearer ' . $accessToken,
        'Accept: application/json',
    ],
    CURLOPT_CONNECTTIMEOUT => 10,
    CURLOPT_TIMEOUT => 60,
    CURLOPT_FOLLOWLOCATION => false,
]);

$response = curl_exec($ch);

$httpCode = curl_getinfo(
    $ch,
    CURLINFO_HTTP_CODE
);

$contentType = curl_getinfo(
    $ch,
    CURLINFO_CONTENT_TYPE
);

$curlError = curl_error($ch);

curl_close($ch);

// ======================================
// 5. 檢查 API Response
// ======================================

if ($response === false) {
    exit("cURL ERROR: {$curlError}\n");
}

echo "HTTP Status: {$httpCode}\n";
echo "Content-Type: {$contentType}\n\n";

if ($httpCode !== 200) {
    echo "API Request Failed\n";
    echo substr($response, 0, 2000) . "\n";
    exit(1);
}

// ======================================
// 6. JSON Decode
// ======================================

try {
    $data = json_decode(
        $response,
        true,
        512,
        JSON_THROW_ON_ERROR
    );
} catch (JsonException $e) {
    exit("JSON ERROR: {$e->getMessage()}\n");
}

if (!is_array($data) || !array_is_list($data)) {
    exit("ERROR: API Response 格式不正確\n");
}

// ======================================
// 7. 儲存資料到 import/export
// ======================================

$exportDir = __DIR__ . '/export';

if (!is_dir($exportDir)) {
    if (!mkdir($exportDir, 0700, true)) {
        exit("ERROR: 無法建立 export 資料夾\n");
    }
}

$filePath = $exportDir . '/store_views.json';

$json = json_encode(
    $data,
    JSON_PRETTY_PRINT
    | JSON_UNESCAPED_UNICODE
    | JSON_UNESCAPED_SLASHES
    | JSON_THROW_ON_ERROR
);

if (file_put_contents($filePath, $json, LOCK_EX) === false) {
    exit("ERROR: JSON 儲存失敗\n");
}

chmod($filePath, 0600);

// ======================================
// 8. 顯示結果
// ======================================

echo "API Request Successful!\n";
echo "Total Store Views: " . count($data) . "\n";
echo "Saved: {$filePath}\n\n";

foreach ($data as $store) {
    echo "-----------------------------\n";
    echo "ID: " . ($store['id'] ?? '') . "\n";
    echo "Code: " . ($store['code'] ?? '') . "\n";
    echo "Name: " . ($store['name'] ?? '') . "\n";
    echo "Website ID: " . ($store['website_id'] ?? '') . "\n";
}

echo "\nExport completed.\n";
