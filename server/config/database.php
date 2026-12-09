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
            // Under PHP-FPM each worker keeps its connections open between requests, so a request does not
            // pay for a new connection and its authentication. PHP reuses a kept connection for a script that
            // asks with "the same credentials", and a non-numeric string as the value of
            // PDO::ATTR_PERSISTENT names a separate pool (https://www.php.net/manual/en/pdo.connections.php,
            // https://www.php.net/manual/en/features.persistent-connections.php). So each copy of this
            // connection (the stored log's, the plugins' claims') names its own pool, and stays outside this
            // one's transaction (App\Support\Database\DatabaseCopies). The command line and the queue workers
            // are `cli`, where nothing is kept. The two cares the manual names are taken. What a request
            // leaves on a kept connection is cleared at its end (App\Providers\DatabaseServiceProvider), and
            // Laravel sets the time zone and the search path each time it connects, which it does at each
            // request's first use, while the server options are the session's startup defaults. And the
            // number held: a worker holds one connection for each name it has used, three at most, so the API
            // server holds at most three times its number of workers (MH_SERVER_WORKERS, the host's, worked out
            // at install by production/serverWorkers.sh; ten in development), with the nine of the scheduler
            // and two queue workers beside them, against PostgreSQL's max_connections, which the install's
            // formula keeps the sum under.
            'options' => PHP_SAPI === 'fpm-fcgi' ? [PDO::ATTR_PERSISTENT => true] : [],
        ],
    ],
    'migrations' => [
        'table' => 'migrations',
        'update_date_on_publish' => true,
    ],
];
