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
            // No fallback: a host missing one is stopped at boot with its name (App\Providers\SupportServiceProvider).
            'host' => env('MH_DB_HOSTNAME'),
            'port' => env('MH_DB_PORT', '5432'),
            'database' => env('MH_DB'),
            'username' => env('MH_DB_USERNAME'),
            'password' => env('MH_DB_PASSWORD'),
            'charset' => 'utf8',
            'prefix' => '',
            'prefix_indexes' => true,
            // A query's bound values never reach an exception message. PostgreSQL's own message can still
            // carry a row's values (its DETAIL line), so a failure is stored and logged as
            // App\Support\Database\DatabaseFailure describes it (LOG-3).
            'mask_bindings_in_exception_messages' => true,
            'search_path' => 'public',
            // Every session reads and writes moments in UTC, whatever the server's own zone is.
            'timezone' => 'UTC',
            'sslmode' => 'prefer',
        ],
    ],
    'migrations' => [
        'table' => 'migrations',
        'update_date_on_publish' => true,
    ],
];
