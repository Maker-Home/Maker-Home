<?php

declare(strict_types=1);

namespace App\Http\Resources\Events;

/**
 * The events a repeat made, in order (docs/design.md EVT-15): each an event of its own, naming the first
 * event of its run.
 */
final readonly class RepeatedEvents
{
    /**
     * @param  list<ManagedEvent>  $items  The events made.
     */
    public function __construct(public array $items) {}
}
