<?php

/*
 * The job queue: Laravel's database driver on the default connection, never dispatched after commit, so
 * a job pushed inside a transaction commits with the change (the plan's decision on hooks). Failed jobs
 * are rows of failed_jobs.
 */

declare(strict_types=1);

return [
    'default' => env('MH_QUEUE_CONNECTION', 'database'),
    'connections' => [
        'sync' => [
            'driver' => 'sync',
        ],
        'database' => [
            'driver' => 'database',
            'connection' => null,
            'table' => 'jobs',
            'queue' => 'default',
            'retry_after' => 90,
            'after_commit' => false,
        ],
    ],
    'batching' => [
        'database' => 'pgsql',
        'table' => 'job_batches',
    ],
    'failed' => [
        'driver' => 'database-uuids',
        'database' => 'pgsql',
        'table' => 'failed_jobs',
    ],
];
