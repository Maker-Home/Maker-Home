<?php

declare(strict_types=1);

namespace App\Support\Tasks;

/**
 * One task of a task list that counts repeats as the fold of its occurrences gives it (docs/design.md QUE-2):
 * the id of its newest occurrence's record, when the first it counts began, and the group.
 */
final readonly class FoldedFault
{
    /**
     * @param  string  $newestId  The id of the record of its newest occurrence.
     * @param  \DateTimeImmutable  $since  When the first occurrence it counts began.
     * @param  FaultGroup  $group  The group.
     */
    public function __construct(
        public string $newestId,
        public \DateTimeImmutable $since,
        public FaultGroup $group,
    ) {}
}
