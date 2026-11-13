<?php

/*
 * Laravel's cache, which also holds the rate limiter's counters: the database store, on the one
 * database (no Redis). The test runs use the array store (phpunit.xml).
 */

declare(strict_types=1);

return [
    'default' => env('MH_CACHE_STORE', 'database'),
    'stores' => [
        'array' => [
            'driver' => 'array',
            'serialize' => false,
        ],
        'database' => [
            'driver' => 'database',
            'connection' => null,
            'table' => 'cache',
            'lock_connection' => null,
            'lock_table' => 'cache_locks',
        ],
    ],
    'prefix' => 'mh-cache-',
];
