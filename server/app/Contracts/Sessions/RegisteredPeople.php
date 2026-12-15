<?php

declare(strict_types=1);

namespace App\Contracts\Sessions;

/**
 * How many people hold a registration on some sessions (docs/design.md EVT-15), as the registrations part
 * answers it to the events part, so a cancel or a move of several sessions of a run can say before it is
 * made how many people it reaches.
 */
interface RegisteredPeople
{
    /**
     * For each set of sessions, how many people hold a registration that is not canceled on any of them, each
     * person counted once, in a number of statements that does not grow with the sets.
     *
     * @param  array<string, list<int>>  $sets  The sessions' row keys, by a name of the caller's own.
     * @return array<string, int> By the sets' names, every set given among them.
     */
    public function countBySet(array $sets): array;
}
