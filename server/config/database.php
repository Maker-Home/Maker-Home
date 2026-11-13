<?php

/*
 * The one database: PostgreSQL, from the MH_DB_* variables that compose or the host supplies
 * (docs/design.md OPS-21). A test run points MH_DB at a database of its own before the application
 * starts (tests/TestRun.php).
 */

declare(strict_types=1);

return [
    'default' => 'pgsql',
    'connections' => [
        'pgsql' => [
            'driver' => 'pgsql',
            'host' => env('MH_DB_HOSTNAME', '127.0.0.1'),
            'port' => env('MH_DB_PORT', '5432'),
            'database' => env('MH_DB', 'makerhome'),
            'username' => env('MH_DB_USERNAME', 'makerhome'),
            'password' => env('MH_DB_PASSWORD', ''),
            'charset' => 'utf8',
            'prefix' => '',
            'prefix_indexes' => true,
            // A query's bound values never reach an exception message, which may be logged (LOG-3).
            'mask_bindings_in_exception_messages' => true,
            'search_path' => 'public',
            'sslmode' => 'prefer',
        ],
    ],
    'migrations' => [
        'table' => 'migrations',
        'update_date_on_publish' => true,
    ],
];
