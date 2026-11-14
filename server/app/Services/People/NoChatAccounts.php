<?php

declare(strict_types=1);

namespace App\Services\People;

use App\Contracts\People\ChatAccounts;
use App\Models\People\Person;
use App\Support\People\ReachablePoint;
use App\Support\People\UntiedChatAccountView;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;

/**
 * The chat accounts until the messages part binds its own: nobody has one, because nothing can tie one
 * yet.
 */
final readonly class NoChatAccounts implements ChatAccounts
{
    /**
     * @param  ConnectionInterface  $database  Reads people.
     */
    public function __construct(private ConnectionInterface $database) {}

    /**
     * None.
     *
     * @param  Person  $person  The person.
     * @return list<ReachablePoint>
     */
    #[\Override]
    public function of(Person $person): array
    {
        return [];
    }

    /**
     * None.
     *
     * @param  Person  $person  The person.
     * @return list<UntiedChatAccountView>
     */
    #[\Override]
    public function untiedOf(Person $person): array
    {
        return [];
    }

    /**
     * A query that keeps nobody.
     */
    #[\Override]
    public function holders(): Builder
    {
        return $this->database->table('people')->select('id as person_id')->whereNull('id');
    }
}
