<?php

declare(strict_types=1);

namespace App\Contracts\NoShows;

use App\Models\People\Person;
use App\Support\NoShows\NoShow;

/**
 * The no-shows of people on the ladder (docs/design.md EVT-21), worked out and never stored (P6). Nobody
 * has a no-show here while the migration of the no-shows' records is pending.
 */
interface NoShows
{
    /**
     * Each no-show of some people, with whether it counts and its step, in a fixed number of statements.
     *
     * @param  list<Person>  $people  The people.
     * @return array<int, list<NoShow>> By the people's row keys, each person given among them; each list in
     *                                  the order their classes ended, two that ended together by the
     *                                  registration's key.
     */
    public function getByPerson(array $people): array;

    /**
     * The person's warning: their latest counted no-show at step 1 that is not acknowledged; null for none.
     *
     * @param  Person  $person  The person.
     */
    public function findWarning(Person $person): ?NoShow;
}
