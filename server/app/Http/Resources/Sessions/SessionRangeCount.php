<?php

declare(strict_types=1);

namespace App\Http\Resources\Sessions;

use App\Support\Contract\Example;

/**
 * What a cancel or a move of one range of a run would change (EVT-15), told before it is done.
 */
#[Example(['sessions' => 4, 'people' => 11])]
final readonly class SessionRangeCount
{
    /**
     * @param  int  $sessions  How many sessions it would change: a session that has started, is canceled or holds attendance is left as it is.
     * @param  int  $people  How many people hold a registration that is not canceled on those sessions, each person counted once.
     */
    public function __construct(
        public int $sessions,
        public int $people,
    ) {}
}
