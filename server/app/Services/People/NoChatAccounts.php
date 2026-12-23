<?php

declare(strict_types=1);

namespace App\Services\People;

use App\Contracts\People\ChatAccounts;
use App\Models\People\Person;
use App\Support\People\ReachablePoint;
use App\Support\People\UnlinkedChatAccountView;

/**
 * The stand-in for the chat accounts where the messages part binds none: nobody has one.
 */
final readonly class NoChatAccounts implements ChatAccounts
{
    /**
     * None.
     *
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
     * @return array<int, list<UnlinkedChatAccountView>>
     */
    #[\Override]
    public function getUnlinkedAccountsByPerson(array $people): array
    {
        return [];
    }
}
