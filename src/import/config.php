<?php

declare(strict_types=1);

return [
    // 本次要使用哪一個遷移模式
    'mode' => 'clone',

    'profiles' => [

        // 模式一：完整複製舊 Magento 架構
        'clone' => [
            'website' => [
                'strategy' => 'preserve',
                'include' => '*',
                'code_map' => [],
            ],

            'store_group' => [
                'strategy' => 'preserve',
                'code_map' => [],
                'root_category_map' => [],
            ],

            'store_view' => [
                'strategy' => 'preserve',
                'code_map' => [],
            ],
        ],

        // 模式二：依國家建立網站
        'multi_country' => [
            'website' => [
                'strategy' => 'mapped',
                'include' => [
                    'lesenphants',
                    'openforkids',
                    'cartersoshkosh',
                    'moodytiger',
                    'postpartum_ec',
                    'bonpoint',
                ],
                'code_map' => [],
            ],

            'store_group' => [
                'strategy' => 'mapped',
                'code_map' => [],
                'root_category_map' => [],
            ],

            'store_view' => [
                'strategy' => 'mapped',
                'code_map' => [],
            ],
        ],
    ],
];
