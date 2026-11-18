<?php

declare(strict_types=1);

namespace App\Support\Closures;

use App\Enums\Closures\ClosureEventAction;

/**
 * What the board chose for one event of a closure's period (docs/design.md EVT-27): the event, by its
 * public id, and whether it is canceled or its instructors are asked.
 */
final readonly class ClosureEventChoice
{
    /**
     * @param  string  $eventId  The event's public id, as sent.
     * @param  ClosureEventAction  $action  What is done to it.
     */
    public function __construct(
        public string $eventId,
        public ClosureEventAction $action,
    ) {}
}
