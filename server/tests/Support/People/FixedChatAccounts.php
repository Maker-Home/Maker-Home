<?php

declare(strict_types=1);

namespace Tests\Support\People;

use App\Contracts\People\ChatAccounts;
use App\Models\People\Person;
use App\Support\People\ReachablePoint;
use App\Support\People\UntiedChatAccountView;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;

/**
 * Chat accounts for a test of the people part: the people named here hold one, and nobody else does.
 * No account is a way to reach anyone, since no transport is installed.
 */
final readonly class FixedChatAccounts implements ChatAccounts
{
    /**
     * @param  ConnectionInterface  $database  The run's database.
     * @param  list<int>  $holders  The row keys of the people who hold an account.
     */
    public function __construct(
        private ConnectionInterface $database,
        private array $holders,
    ) {}

    /**
     * No way to reach anyone.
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
     * None untied.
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
     * The people named, as a query of their row keys.
     */
    #[\Override]
    public function holders(): Builder
    {
        return $this->database->table('people')->selectRaw('id AS person_id')->whereIn('id', $this->holders === [] ? [0] : $this->holders);
    }
}
