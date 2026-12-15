<?php

declare(strict_types=1);

namespace App\Http\Resources\Sessions;

use App\Http\Resources\Calendar\Session;

/**
 * The sessions a repeat made, in order (docs/design.md EVT-15): each a session of its own, naming the first
 * session of its run, as reading it gives it to the caller.
 */
final readonly class RepeatedSessions
{
    /**
     * @param  list<Session>  $items  The sessions made.
     */
    public function __construct(public array $items) {}
}
