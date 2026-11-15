<?php

declare(strict_types=1);

namespace App\Support\Events;

use Closure;

/**
 * The registry of what takes an event's seats (docs/design.md EVT-6; decision 11 of the plan): each later
 * slice adds its counter here, registrations, held seats and offered seats, and the seats taken are their
 * sum, worked out when asked and never stored. Nothing takes a seat until a counter is added, so the seats
 * taken are none and the seats left are the limit.
 */
final class SeatsTaken
{
    /** @var array<string, Closure(list<int>): array<int, int>> Each counter, by its name. */
    private array $counters = [];

    /**
     * Add a counter.
     *
     * @param  string  $name  What it counts, such as `registrations`; once each.
     * @param  Closure(list<int>): array<int, int>  $counter  The seats it takes of some events, by their row
     *                                                        keys; an event it leaves out takes none.
     *
     * @throws \LogicException When a counter of that name was added already.
     */
    public function add(string $name, Closure $counter): void
    {
        if (isset($this->counters[$name])) {
            throw new \LogicException("The counter of seats {$name} is added once.");
        }
        $this->counters[$name] = $counter;
    }

    /**
     * The seats taken of some events: the sum of every counter's, never below none.
     *
     * @param  list<int>  $eventKeys  The events' row keys.
     * @return array<int, int> By row key, every event given among them.
     */
    public function of(array $eventKeys): array
    {
        $taken = array_fill_keys($eventKeys, 0);
        foreach ($this->counters as $counter) {
            foreach ($counter($eventKeys) as $key => $count) {
                if (isset($taken[$key])) {
                    $taken[$key] += max(0, $count);
                }
            }
        }

        return $taken;
    }
}
