<?php

/*
 * The search engine, a service of the system's own as the database is (docs/design.md ADM-13, D261), from
 * the MH_SEARCH_* variables of the server's environment block. With the host name or the key empty, search
 * is not set up: the server starts and answers a search as not set up (App\Support\Search\SearchEngineConfiguration).
 * A test run sets both empty (tests/TestRun.php).
 */

declare(strict_types=1);

return [
    'hostname' => env('MH_SEARCH_HOSTNAME'),
    'port' => env('MH_SEARCH_PORT', '8108'),
    'key' => env('MH_SEARCH_KEY'),
];
