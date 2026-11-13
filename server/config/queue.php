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
            // Longer than any job may run, so a job still running is never taken by a second worker: the
            // worker's own limit is 60 seconds, a call out is held to at most 30 by its setting
            // (OutboundHttpSettings::MOST_TIMEOUT_SECONDS), and an import run, the longest, to at most
            // ImportSettings::MOST_RUN_SECONDS (3600). A test holds this above every job's limit.
            'retry_after' => 3660,
            'after_commit' => false,
        ],
    ],
    'failed' => [
        'driver' => 'database-uuids',
        'database' => 'pgsql',
        'table' => 'failed_jobs',
    ],
];
