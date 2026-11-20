<?php

declare(strict_types=1);

namespace App\Services\People;

use App\Contracts\People\ChatAccounts;
use App\Models\People\Person;
use App\Support\People\ReachablePoint;
use App\Support\People\UntiedChatAccountView;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Query\Builder;

/**
 * The chat accounts until the messages part binds its own: nobody has one, because nothing can tie one
 * yet.
 */
final readonly class NoChatAccounts implements ChatAccounts
{
    /**
     * @param  ConnectionResolverInterface  $connections  Reads people. Its default connection is asked at each call.
     */
    public function __construct(private ConnectionResolverInterface $connections) {}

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
        return $this->connections->connection()->table('people')->select('id as person_id')->whereNull('id');
    }
}
