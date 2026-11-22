<?php

declare(strict_types=1);

namespace App\Http\Resources\Events;

/**
 * What a cancel or a move of one range of a run would change (docs/design.md EVT-15), as the confirm shows it
 * before the press.
 */
final readonly class EventRangeCount
{
    /**
     * @param  int  $events  How many events it would change: an event that has started, is canceled or holds attendance is left as it is.
     * @param  int  $people  How many people hold a registration that is not canceled on those events, each person counted once.
     */
    public function __construct(
        public int $events,
        public int $people,
    ) {}
}
