<?php

declare(strict_types=1);

namespace App\Contracts\Notifications;

use App\Models\People\ContactPoint;
use App\Models\People\Person;

/**
 * Whether a person may be sent texts now, and at which number (docs/design.md MSG-9): the one reader of
 * consent that every part which texts asks, a broadcast's recipients among them. A person may be texted only
 * while they hold a consent not withdrawn, at the number that is their own number for messages, and that
 * number was confirmed as theirs. It is derived when asked, and nothing stores it.
 */
interface TextConsents
{
    /**
     * The number the person may be texted at now, as its digits with its leading plus; null when they may
     * not be texted.
     *
     * @param  Person  $person  The person.
     */
    public function findNumber(Person $person): ?string;

    /**
     * Whether each of some people may be texted now, as {@see self::findNumber()} answers for one, with
     * every standing consent among them read in one statement: a page of a list costs the same however
     * many it holds.
     *
     * @param  list<Person>  $people  The people.
     * @param  array<int, ?ContactPoint>  $phones  Each one's number for messages as already read, by their row keys; a person not there has none.
     * @return array<int, bool> By the people's row keys, every one of them there.
     */
    public function canBeTextedByPerson(array $people, array $phones): array;
}
