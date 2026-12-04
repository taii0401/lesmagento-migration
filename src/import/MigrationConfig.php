<?php

declare(strict_types=1);

class MigrationConfig
{
    private array $config;
    private array $profile;
    private string $mode;

    public function __construct(string $configPath)
    {
        if (!is_file($configPath)) {
            throw new RuntimeException(
                "Config file not found: {$configPath}"
            );
        }

        $config = require $configPath;

        if (!is_array($config)) {
            throw new RuntimeException(
                'Invalid migration config'
            );
        }

        $this->config = $config;

        $this->mode = (string) (
            $config['mode'] ?? ''
        );

        if (
            $this->mode === '' ||
            !isset($config['profiles'][$this->mode])
        ) {
            throw new RuntimeException(
                "Invalid migration mode: {$this->mode}"
            );
        }

        $this->profile =
            $config['profiles'][$this->mode];
    }

    /**
     * 取得目前 Migration Mode
     */
    public function getMode(): string
    {
        return $this->mode;
    }

    /**
     * 取得目前完整 Profile
     */
    public function getProfile(): array
    {
        return $this->profile;
    }

    /**
     * 取得指定設定值
     *
     * Example:
     * get('website', 'strategy', 'preserve')
     */
    public function get(
        string $type,
        string $key,
        mixed $default = null
    ): mixed {
        return $this->profile[$type][$key]
            ?? $default;
    }

    /**
     * 共用 Code Mapping
     *
     * Example:
     * mapCode('website', 'lesenphants')
     *
     * 沒有 Mapping 時保留原 Code
     */
    public function mapCode(
        string $type,
        string $oldCode
    ): string {
        $mappedCode = $this->profile[$type]
            ['code_map'][$oldCode]
            ?? $oldCode;

        if (
            !is_string($mappedCode) ||
            $mappedCode === ''
        ) {
            throw new RuntimeException(
                "Invalid mapping: {$type}/{$oldCode}"
            );
        }

        return $mappedCode;
    }

    /**
     * 取得 Root Category Mapping
     *
     * 尚未設定時回傳 null
     */
    public function getRootCategoryId(
        string $groupCode
    ): ?int {
        $id = $this->profile['store_group']
            ['root_category_map'][$groupCode]
            ?? null;

        return $id === null ? null : (int) $id;
    }
}
