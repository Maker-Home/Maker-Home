<?php

declare(strict_types=1);

namespace App\Support\JobQueue;

use App\Jobs\IncomingWebhooks\WorkIncomingWebhooks;
use App\Support\Database\RequestWaits;

/**
 * How long a worker of the default queue connection may wait on the database (docs/design.md R86,
 * OPS-13): one statement, and one wait for a lock, each end in time for the job's own limit and that
 * longest wait together to stay under the connection's `retry_after`.
 *
 * A job's limit is acted on only when the statement it is in returns, so a job held on the database,
 * behind a long write of another process, would run past its limit, and at `retry_after` the queue would
 * hand it to a second worker while the first still works it. Ended by the database first, the job fails
 * as any database failure does and is tried again by the queue's own rules. The long worker, on the long
 * connection, and the scheduler and every other command keep the database's defaults: a long job, such
 * as an import run, is one long piece of work by design, and its connection hands it on only after the
 * longest such job may end.
 * Each process reads the configuration for itself, which is never cached, so the answer is the process's
 * own ({@see RequestWaits}).
 */
final class WorkerWaits
{
    /** The queue connection whose workers are held to these waits: the default one, config/queue.php. */
    public const string CONNECTION = 'database';

    /**
     * The longest one statement of such a worker may run, in seconds. With the longest limit a job of
     * the connection declares ({@see WorkIncomingWebhooks::TIMEOUT_SECONDS}) it stays under `retry_after`.
     */
    public const int STATEMENT_SECONDS = 60;

    /** The longest a statement of such a worker may wait for a lock, in seconds. */
    public const int LOCK_SECONDS = 30;

    /** The artisan command that is a worker. */
    private const string WORKER_COMMAND = 'queue:work';

    /**
     * The connection's server settings for a process, as Laravel's PostgreSQL connector takes them
     * (`server_options`): the two waits for a worker that names no queue connection or names the default
     * one, and none for any other process.
     *
     * @param  string  $serverApi  PHP's name for how the process runs, as `PHP_SAPI` gives it.
     * @param  list<string>  $arguments  The process's command line, as `$_SERVER['argv']` gives it: the
     *                                   artisan script first, then the command and its arguments, each
     *                                   option written with its value after `=`, as every service's
     *                                   command writes it.
     * @return array<string, string>
     */
    public static function serverOptions(string $serverApi, array $arguments): array
    {
        if ($serverApi !== 'cli' || ($arguments[1] ?? null) !== self::WORKER_COMMAND) {
            return [];
        }
        foreach (array_slice($arguments, 2) as $argument) {
            if (! str_starts_with($argument, '-')) {
                // The first argument that is not an option is the queue connection the worker drains.
                return $argument === self::CONNECTION ? self::waits() : [];
            }
        }

        return self::waits();
    }

    /**
     * The two waits.
     *
     * @return array<string, string>
     */
    private static function waits(): array
    {
        return ['statement_timeout' => self::STATEMENT_SECONDS.'s', 'lock_timeout' => self::LOCK_SECONDS.'s'];
    }
}
