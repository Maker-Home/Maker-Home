<?php

declare(strict_types=1);

namespace App\Support\Tasks;

/**
 * One occurrence a task list that counts repeats groups (docs/design.md QUE-2): its fingerprint, its place in
 * the order the occurrences came, the id of its record, when it began and when it was last counted, and
 * how many it weighs: one for a line or a job, the count of a window of security events.
 */
final readonly class FaultOccurrence
{
    /**
     * @param  string  $fingerprint  What it shares with its repeats.
     * @param  int  $order  Its place in the order the occurrences came, as its row's key gives it.
     * @param  string  $id  The id of its record.
     * @param  \DateTimeInterface  $firstAt  When it began.
     * @param  \DateTimeInterface  $lastAt  When it was last counted; when it began, for one counted once.
     * @param  int  $weight  How many it counts for.
     */
    public function __construct(
        public string $fingerprint,
        public int $order,
        public string $id,
        public \DateTimeInterface $firstAt,
        public \DateTimeInterface $lastAt,
        public int $weight = 1,
    ) {}
}
