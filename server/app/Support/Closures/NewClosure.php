<?php

declare(strict_types=1);

namespace App\Support\Closures;

use App\Support\Announcements\AnnouncementWriting;

/**
 * A closure as it is declared (docs/design.md EVT-27): its period, why, its announcement, and what is done
 * to each session of the period that is named.
 */
final readonly class NewClosure
{
    /**
     * @param  \DateTimeImmutable  $startsAt  When it starts.
     * @param  \DateTimeImmutable  $endsAt  When it ends, after its start.
     * @param  string  $reason  Why, as everyone registered for a session it cancels reads it.
     * @param  AnnouncementWriting  $announcement  Its announcement (MSG-12), posted with it: no start, so shown from the moment it is posted, and its end the closure's end.
     * @param  list<ClosureSessionChoice>  $sessions  The sessions named, in the order sent.
     */
    public function __construct(
        public \DateTimeImmutable $startsAt,
        public \DateTimeImmutable $endsAt,
        public string $reason,
        public AnnouncementWriting $announcement,
        public array $sessions,
    ) {}
}
