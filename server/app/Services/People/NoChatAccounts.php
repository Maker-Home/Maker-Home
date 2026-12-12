<?php

declare(strict_types=1);

namespace App\Services\People;

use App\Contracts\People\ChatAccounts;
use App\Models\People\Person;
use App\Support\People\ReachablePoint;
use App\Support\People\UnlinkedChatAccountView;

/**
 * The chat accounts until the messages part binds its own: nobody has one, because nothing can tie one
 * yet.
 */
final readonly class NoChatAccounts implements ChatAccounts
{
    /**
     * None.
     *
     * @param  Person  $person  The person.
     * @return list<ReachablePoint>
     */
    #[\Override]
    public function getAccounts(Person $person): array
    {
        return [];
    }

    /**
     * None.
     *
     * @param  Person  $person  The person.
     * @return list<UnlinkedChatAccountView>
     */
    #[\Override]
    public function getUnlinkedAccounts(Person $person): array
    {
        return [];
    }

    /**
     * None.
     *
     * @param  list<Person>  $people  The people.
     * @return array<int, list<ReachablePoint>>
     */
    #[\Override]
    public function getAccountsByPerson(array $people): array
    {
        return [];
    }

    /**
     * None.
     *
     * @param  list<Person>  $people  The people.
     * @return array<int, list<UnlinkedChatAccountView>>
     */
    #[\Override]
    public function getUnlinkedAccountsByPerson(array $people): array
    {
        return [];
    }
}
