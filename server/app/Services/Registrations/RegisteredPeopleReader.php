<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Contracts\EventGround\RegisteredPeople;
use App\Models\Registrations\Registration;

/**
 * How many people hold a registration on some events (docs/design.md EVT-15): a registration that is not
 * canceled, its person counted once however many of the events they hold one on, answered to the events part
 * in one statement however many sets are asked.
 */
final readonly class RegisteredPeopleReader implements RegisteredPeople
{
    /**
     * For each set of events, how many people hold a registration that is not canceled on any of them.
     *
     * @param  array<string, list<int>>  $sets  The events' row keys, by a name of the caller's own.
     * @return array<string, int> By the sets' names, every set given among them.
     */
    #[\Override]
    public function countOf(array $sets): array
    {
        $eventKeys = array_values(array_unique(array_merge([], ...array_values($sets))));
        $byEvent = [];
        if ($eventKeys !== []) {
            foreach (Registration::query()->whereIn('event_id', $eventKeys)->whereNull('canceled_at')->distinct()->toBase()->get(['event_id', 'person_id'])->all() as $row) {
                $byEvent[(int) $row->event_id][] = (int) $row->person_id;
            }
        }
        $counts = [];
        foreach ($sets as $name => $keys) {
            $people = [];
            foreach ($keys as $key) {
                foreach ($byEvent[$key] ?? [] as $person) {
                    $people[$person] = true;
                }
            }
            $counts[$name] = count($people);
        }

        return $counts;
    }
}
