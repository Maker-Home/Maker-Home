<?php

declare(strict_types=1);

namespace App\Support\Access;

use App\Contracts\Access\AccessUnlocks;
use App\Services\Access\AccessDecision;

/**
 * One span a door might be kept unlocked for, as {@see AccessUnlocks} reads it (docs/design.md EVT-39): a
 * meeting of an event whose access names an area with a set time, with the event's state facts as they
 * stand, the moment the meeting's window opens and the time as it is stored. It decides nothing: whether
 * the span unlocks anything, and for how long once the limit cuts it, is {@see AccessDecision}'s alone.
 */
final readonly class UnlockCandidate
{
    /**
     * @param  int  $areaKey  The area's row key.
     * @param  int  $eventKey  The event's row key.
     * @param  bool  $published  Whether the event is published.
     * @param  bool  $private  Whether it is a private use of an area.
     * @param  bool  $canceled  Whether it is canceled.
     * @param  \DateTimeImmutable  $opensAt  When the meeting's window opens: its start less the time before it that the event's access opens.
     * @param  int  $unlockSeconds  The time stored for the area, in seconds from the window's opening, before any limit.
     */
    public function __construct(
        public int $areaKey,
        public int $eventKey,
        public bool $published,
        public bool $private,
        public bool $canceled,
        public \DateTimeImmutable $opensAt,
        public int $unlockSeconds,
    ) {}
}
