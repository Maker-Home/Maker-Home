<?php

declare(strict_types=1);

namespace App\Support\Access;

use App\Services\Access\AccessDecision;

/**
 * The one decider's answer that a door or a tool is kept unlocked by itself now (docs/design.md EVT-39,
 * HW-16, ACC-1): until when, the end of the joined span that holds the moment, and what it is kept unlocked
 * for, the one whose own span holds the moment and ends last: a session, or an admin's unlock of the piece. Worked out by {@see AccessDecision} at each read, and never
 * stored but as the access record's entry.
 */
final readonly class AccessUnlock
{
    /**
     * @param  \DateTimeImmutable  $until  The moment the door stops being kept unlocked, its end not included.
     * @param  ?int  $sessionKey  The row key of the session it is kept unlocked for; null where an admin's unlock is named.
     * @param  ?HandUnlock  $byHand  The admin's unlock it is kept unlocked for; null where a session is named.
     */
    public function __construct(
        public \DateTimeImmutable $until,
        public ?int $sessionKey,
        public ?HandUnlock $byHand = null,
    ) {}
}
