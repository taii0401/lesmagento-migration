<?php

declare(strict_types=1);

class MagentoApiClient
{
    private string $baseUrl;
    private string $accessToken;

    public function __construct()
    {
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
            throw new RuntimeException('找不到 .env');
        }

        $config = parse_ini_file(
            $envPath,
            false,
            INI_SCANNER_RAW
        );

        if ($config === false) {
            throw new RuntimeException('.env 讀取失敗');
        }

        $this->baseUrl = rtrim(
            $config['MAGENTO_BASE_URL'] ?? '',
            '/'
        );

        $this->accessToken =
            $config['MAGENTO_ACCESS_TOKEN'] ?? '';

        if ($this->baseUrl === '' || $this->accessToken === '') {
            throw new RuntimeException('Magento API 設定不完整');
        }
    }

    /**
     * GET Magento API
     *
     * @return array<mixed>
     */
    public function get(string $endpoint): array
    {
        $url = $this->baseUrl . '/' . ltrim($endpoint, '/');

        $ch = curl_init($url);

        if ($ch === false) {
            throw new RuntimeException('cURL 初始化失敗');
        }

        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPGET => true,
            CURLOPT_HTTPHEADER => [
                'Authorization: Bearer ' . $this->accessToken,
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

        $error = curl_error($ch);

        curl_close($ch);

        if ($response === false) {
            throw new RuntimeException("cURL Error: {$error}");
        }

        // 舊站防火牆擋下或限流時會回 2xx 空內容（例如 202），不是 JSON
        if (trim($response) === '') {
            throw new RuntimeException(
                "Magento API HTTP {$httpCode}: empty response (possibly blocked or rate-limited by the old site)"
            );
        }

        if ($httpCode < 200 || $httpCode >= 300) {
            throw new RuntimeException(
                "Magento API HTTP {$httpCode}: " .
                substr($response, 0, 500)
            );
        }

        $data = json_decode(
            $response,
            true,
            512,
            JSON_THROW_ON_ERROR
        );

        if (!is_array($data)) {
            throw new RuntimeException('API 回傳資料不是 JSON Object 或 Array');
        }

        return $data;
    }

    /**
     * 將 API 資料存成 JSON
     */
    public function saveJson(array $data, string $filename): void
    {
        $exportDir = __DIR__ . '/export';

        if (!is_dir($exportDir)) {
            if (!mkdir($exportDir, 0700, true) && !is_dir($exportDir)) {
                throw new RuntimeException('無法建立 export 資料夾');
            }
        }

        // 只允許檔名，避免路徑穿越
        if (
            $filename === '' ||
            basename($filename) !== $filename ||
            !preg_match('/^[a-zA-Z0-9_-]+\.json$/', $filename)
        ) {
            throw new InvalidArgumentException('無效的 JSON 檔名');
        }

        $filePath = $exportDir . '/' . $filename;

        $json = json_encode(
            $data,
            JSON_PRETTY_PRINT |
            JSON_UNESCAPED_UNICODE |
            JSON_UNESCAPED_SLASHES |
            JSON_THROW_ON_ERROR
        );

        if (file_put_contents($filePath, $json, LOCK_EX) === false) {
            throw new RuntimeException('JSON 儲存失敗');
        }

        chmod($filePath, 0600);
    }
}
