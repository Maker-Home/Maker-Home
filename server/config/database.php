<?php

/*
 * The one database: PostgreSQL, from the MH_DB_* variables that compose or the host supplies
 * (docs/design.md OPS-21). A test run points MH_DB at a database of its own before the application
 * starts (tests/TestRun.php).
 */

declare(strict_types=1);
use App\Support\Database\RequestWaits;
use App\Support\JobQueue\WorkerWaits;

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
            // Under the web server a statement, and a wait for a lock, end inside the web server's limit,
            // so PHP-FPM never ends a request held on the database and logs its query string (LOG-3). In
            // a worker of the default queue connection they end in time for a job held on the database to
            // stay under the connection's retry_after (R86).
            'server_options' => RequestWaits::serverOptions(PHP_SAPI) ?: WorkerWaits::serverOptions(PHP_SAPI, array_values(array_map(strval(...), is_array($_SERVER['argv'] ?? null) ? $_SERVER['argv'] : []))),
        ],
    ],
    'migrations' => [
        'table' => 'migrations',
        'update_date_on_publish' => true,
    ],
];
