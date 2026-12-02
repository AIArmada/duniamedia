<?php

declare(strict_types=1);

return [
    /*
    |--------------------------------------------------------------------------
    | Database
    |--------------------------------------------------------------------------
    */
    'database' => [
        'tables' => [
            'prices' => 'prices',
            'price_lists' => 'price_lists',
            'price_tiers' => 'price_tiers',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Defaults
    |--------------------------------------------------------------------------
    */
    'defaults' => [
        'currency' => 'MYR',
    ],

    'owner' => [
        'enabled' => env('PRICING_OWNER_ENABLED', false),
        'include_global' => env('PRICING_OWNER_INCLUDE_GLOBAL', false),
        'auto_assign_on_create' => env('PRICING_OWNER_AUTO_ASSIGN_ON_CREATE', true),
    ],

    /*
    |--------------------------------------------------------------------------
    | Features/Behavior
    |--------------------------------------------------------------------------
    */
    'features' => [
        'promotional' => [
            'enabled' => env('PRICING_PROMOTIONAL_ENABLED', false),
        ],
    ],
];
