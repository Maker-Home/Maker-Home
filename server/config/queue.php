<?php

/*
 * The job queue: Laravel's database driver, never dispatched after commit, so a job pushed inside a
 * transaction commits with the change (docs/codingStandards.md, Scheduled jobs and background work). Its
 * two connections are one table, `jobs`, on the default database: no variable moves either elsewhere.
 * Failed jobs are rows of failed_jobs.
 *
 * A connection hands a claimed job to another worker only after its retry_after, which is above the
 * limit of every job it carries, so a job still running is never taken by a second worker. That is also
 * how long a job held by a worker that was killed waits. So a job that may run longer than the default
 * connection allows, an import run with its limit of up to an hour (ImportSettings::MOST_RUN_SECONDS),
 * goes on the long connection, with a queue and a worker of their own, and on the default connection a
 * job held by a killed worker is taken again by the restarted worker within minutes, before the health
 * address would call its queue unworked. Tests hold
 * each retry_after above the limits of its jobs and the default one below a job's limit with the health
 * address's wait.
 */

declare(strict_types=1);

use App\Support\JobQueue\LongQueue;

return [
    'default' => 'database',
    'connections' => [
        'database' => [
            'driver' => 'database',
            'connection' => null,
            'table' => 'jobs',
            'queue' => 'default',
            // The worker's own limit is 60 seconds and the longest a job here declares is a webhook
            // queue's walk (WorkIncomingWebhooks::TIMEOUT_SECONDS, 85); a call out inside one is held
            // to at most 30 by its setting (OutboundHttpSettings::MOST_TIMEOUT_SECONDS).
            'retry_after' => 180,
            'after_commit' => false,
        ],
        // The jobs that may run longer than the default connection allows (LongQueue::CONNECTION), on a
        // queue of the same name, drained by mh-long-worker. An import run is the one job on it now.
        LongQueue::CONNECTION => [
            'driver' => 'database',
            'connection' => null,
            'table' => 'jobs',
            'queue' => LongQueue::CONNECTION,
            // Above the longest a long job may run: an import run's most (ImportSettings::MOST_RUN_SECONDS, 3600).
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
