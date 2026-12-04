<?php

declare(strict_types=1);

class MigrationPrinter
{
    /**
     * 同時顯示舊 Magento 與新 Magento 的原始資料
     *
     * @param string $tableName 資料表名稱
     * @param array $oldRows 舊 Magento API 資料
     * @param array $newRows 新 Magento DB 資料
     */
    public function printRows(
        string $tableName,
        array $oldRows,
        array $newRows
    ): void {
        $this->printSection(
            'OLD MAGENTO',
            $tableName,
            $oldRows
        );

        $this->printSection(
            'NEW MAGENTO',
            $tableName,
            $newRows
        );
    }

    /**
     * 顯示單一來源的原始資料
     */
    private function printSection(
        string $source,
        string $tableName,
        array $rows
    ): void {
        echo "\n========== {$source} ==========\n";
        echo "\n[{$tableName}] total: " . count($rows) . "\n";

        foreach ($rows as $row) {
            if (!is_array($row)) {
                throw new InvalidArgumentException(
                    "Invalid row in {$tableName}"
                );
            }

            $fields = [];

            foreach ($row as $column => $value) {
                $fields[] = $column . ': '
                    . $this->formatValue($value);
            }

            echo implode(' | ', $fields) . PHP_EOL;
        }
    }

    /**
     * 只調整顯示格式，不更動原始資料
     */
    private function formatValue(mixed $value): string
    {
        if ($value === null) {
            return 'NULL';
        }

        if (is_bool($value)) {
            return $value ? '1' : '0';
        }

        if (is_array($value) || is_object($value)) {
            return json_encode(
                $value,
                JSON_UNESCAPED_UNICODE
                | JSON_UNESCAPED_SLASHES
                | JSON_THROW_ON_ERROR
            );
        }

        return (string) $value;
    }
}