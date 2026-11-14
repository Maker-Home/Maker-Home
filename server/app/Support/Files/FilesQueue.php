<?php

declare(strict_types=1);

namespace App\Support\Files;

/**
 * The queue the files part pushes its jobs onto (docs/design.md section 5.5): the removal at the storage
 * provider of a file whose record is gone goes on the job queue's default queue, which the worker drains.
 * A test gives a queue of its own, so that its worker takes only its own jobs.
 */
final readonly class FilesQueue
{
    /**
     * @param  string  $name  The queue.
     */
    public function __construct(public string $name = 'default') {}
}
