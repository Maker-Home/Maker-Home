<?php

declare(strict_types=1);

namespace App\Support\Closures;

/**
 * A closure as it is declared (docs/design.md EVT-27): its period, why, the board's announcement, and what
 * is done to each event of the period that is named.
 */
final readonly class NewClosure
{
    /**
     * @param  \DateTimeImmutable  $startsAt  When it starts.
     * @param  \DateTimeImmutable  $endsAt  When it ends, after its start.
     * @param  string  $reason  Why, as everyone registered for an event it cancels reads it.
     * @param  string  $announcement  The board's announcement, which every member is sent.
     * @param  list<ClosureEventChoice>  $events  The events named, in the order sent.
     */
    public function __construct(
        public \DateTimeImmutable $startsAt,
        public \DateTimeImmutable $endsAt,
        public string $reason,
        public string $announcement,
        public array $events,
    ) {}
}
