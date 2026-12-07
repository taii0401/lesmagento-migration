<?php

declare(strict_types=1);

/**
 * 舊 ID => 新 ID Mapping，僅存於 import/mappings/，不是原始資料匯出。
 * 不要在新 Magento 資料庫重建後沿用舊 Mapping。
 */
class MigrationMapStore
{
    private string $dir;

    public function __construct(?string $dir = null)
    {
        $this->dir = $dir ?? __DIR__ . '/mappings';
    }

    public function load(string $name): array
    {
        $file = $this->path($name);

        if (!is_file($file)) {
            return [];
        }

        $contents = file_get_contents($file);
        if ($contents === false) {
            throw new RuntimeException("Cannot read mapping file: {$file}");
        }

        $data = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($data)) {
            throw new RuntimeException("Invalid mapping file: {$file}");
        }

        return $data;
    }

    public function save(string $name, array $data): void
    {
        $file = $this->path($name);

        if (!is_dir($this->dir) &&
            !mkdir($this->dir, 0700, true) &&
            !is_dir($this->dir)) {
            throw new RuntimeException("Cannot create mapping directory: {$this->dir}");
        }

        $json = json_encode(
            $data,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE
                | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
        ) . PHP_EOL;

        $tmp = tempnam($this->dir, '.mapping-');
        if ($tmp === false) {
            throw new RuntimeException("Cannot create temporary mapping file: {$name}");
        }

        try {
            if (file_put_contents($tmp, $json, LOCK_EX) === false) {
                throw new RuntimeException("Cannot write temporary mapping file: {$name}");
            }
            chmod($tmp, 0600);
            if (!rename($tmp, $file)) {
                throw new RuntimeException("Cannot replace mapping file: {$name}");
            }
        } finally {
            if (is_file($tmp)) {
                unlink($tmp);
            }
        }
    }

    public function path(string $name): string
    {
        if (!preg_match('/^[a-zA-Z0-9_]+$/D', $name)) {
            throw new InvalidArgumentException("Invalid mapping name: {$name}");
        }

        return $this->dir . '/' . $name . '.json';
    }
}
