<?php

declare(strict_types=1);

namespace App\Support\Search;

/**
 * The queue the search part pushes its jobs onto (ADM-13, `reference/architecture.md`): the writing and
 * removing of documents after a change goes on the job queue's default queue, which the worker drains. A
 * test gives a queue of its own, so that its worker takes only its own jobs.
 */
final readonly class SearchQueue
{
    /**
     * @param  string  $name  The queue.
     */
    public function __construct(public string $name = 'default') {}
}
