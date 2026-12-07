<?php

declare(strict_types=1);

namespace App\Support\Tasks;

/**
 * What a task list holds now for one caller, in brief (docs/design.md QUE-1, QUE-3, P6): how many of its tasks
 * the caller is given, and when the fact of the oldest of them began. Both are read from the task list's
 * reader when asked, and never kept.
 */
final readonly class TasksSummary
{
    /**
     * @param  int  $count  How many tasks the caller is given.
     * @param  ?\DateTimeImmutable  $oldestSince  When the fact of the oldest of them began; null while there are none.
     */
    public function __construct(
        public int $count,
        public ?\DateTimeImmutable $oldestSince,
    ) {}
}
