<?php

declare(strict_types=1);

class ProductProcessor
{
    public function process(array $data): void
    {
        // Magento /V1/products 回傳 items 陣列
        $products = $data['items'] ?? [];

        echo "\n========== Products ==========\n";
        echo "Current Page Count: " . count($products) . "\n";
        echo "Total Products: " . ($data['total_count'] ?? 0) . "\n\n";

        foreach ($products as $product) {
            echo "---------------------------------\n";
            echo "ID: " . ($product['id'] ?? '') . "\n";
            echo "SKU: " . ($product['sku'] ?? '') . "\n";
            echo "Name: " . ($product['name'] ?? '') . "\n";
            echo "Price: " . ($product['price'] ?? '') . "\n";
            echo "Type: " . ($product['type_id'] ?? '') . "\n";
            echo "Status: " . ($product['status'] ?? '') . "\n";
            echo "Attribute Set ID: " . ($product['attribute_set_id'] ?? '') . "\n";
        }

        echo "\nProducts processed.\n";
    }
}
