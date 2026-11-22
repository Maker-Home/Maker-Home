<?php

declare(strict_types=1);

namespace App\Support\Access;

use App\Services\Access\AccessDecision;

/**
 * The one decider's answer that an area is kept unlocked by itself now (docs/design.md EVT-39, ACC-1): until
 * when, the end of the joined span that holds the moment, and the event it is kept unlocked for, the one
 * whose own span holds the moment and ends last. Worked out by {@see AccessDecision} at each read, and never
 * stored but as the access record's entry.
 */
final readonly class AccessUnlock
{
    /**
     * @param  \DateTimeImmutable  $until  The moment the door stops being kept unlocked, its end not included.
     * @param  int  $eventKey  The row key of the event it is kept unlocked for.
     */
    public function __construct(
        public \DateTimeImmutable $until,
        public int $eventKey,
    ) {}
}
