<?php

declare(strict_types=1);

namespace App\Contracts\People;

use App\Models\People\Person;
use App\Support\People\ReachablePoint;
use App\Support\People\UnlinkedChatAccountView;

/**
 * The accounts people have tied at a chat transport (docs/design.md SLK-2, MSG-6), as the people part
 * reads them for a person's record. The messages part keeps them and binds
 * this; until it does, nobody has one.
 */
interface ChatAccounts
{
    /**
     * A person's chat accounts, each as a way to reach them.
     *
     * @param  Person  $person  The person.
     * @return list<ReachablePoint>
     */
    public function getAccounts(Person $person): array;

    /**
     * The accounts an admin untied from the person by hand, oldest first, which the match by email never
     * ties to them again.
     *
     * @param  Person  $person  The person.
     * @return list<UnlinkedChatAccountView>
     */
    public function getUnlinkedAccounts(Person $person): array;

    /**
     * The chat accounts of each of some people, as {@see getAccounts()} answers for one, in a fixed number of reads.
     *
     * @param  list<Person>  $people  The people.
     * @return array<int, list<ReachablePoint>> By the people's row keys; a person with none is not there.
     */
    public function getAccountsByPerson(array $people): array;

    /**
     * The accounts untied from each of some people, as {@see getUnlinkedAccounts()} answers for one, in a fixed
     * number of reads.
     *
     * @param  list<Person>  $people  The people.
     * @return array<int, list<UnlinkedChatAccountView>> By the people's row keys; a person with none is not there.
     */
    public function getUnlinkedAccountsByPerson(array $people): array;
}
