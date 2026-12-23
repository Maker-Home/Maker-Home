<?php

declare(strict_types=1);

namespace App\Support\JobQueue;

use App\Jobs\Imports\RunImport;

/**
 * The queue connection of long jobs, and its queue, which share one name (`reference/architecture.md`,
 * OPS-20, `config/queue.php`): a job that may run longer than the default connection allows goes on it,
 * and the long worker, mh-long-worker, drains it and nothing else. The connection hands a claimed job to
 * another worker only after the longest a long job may run, so a job its worker loses is taken up again
 * only then, and nothing a person waits on goes here. An import run ({@see RunImport}) is the one job on
 * it.
 */
final readonly class LongQueue
{
    /** The connection's name, and its queue's. */
    public const string CONNECTION = 'long';
}
