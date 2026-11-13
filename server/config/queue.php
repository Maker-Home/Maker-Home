<?php

/*
 * The job queue: Laravel's database driver on the default connection, never dispatched after commit, so
 * a job pushed inside a transaction commits with the change (docs/codingStandards.md, Scheduled jobs and
 * background work). It is the only queue: no variable moves it elsewhere. Failed jobs are rows of
 * failed_jobs.
 */

declare(strict_types=1);

return [
    'default' => 'database',
    'connections' => [
        'database' => [
            'driver' => 'database',
            'connection' => null,
            'table' => 'jobs',
            'queue' => 'default',
            'retry_after' => 90,
            'after_commit' => false,
        ],
    ],
    'failed' => [
        'driver' => 'database-uuids',
        'database' => 'pgsql',
        'table' => 'failed_jobs',
    ],
];
