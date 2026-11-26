<?php

declare(strict_types=1);

namespace Tests\Support\SecondFactor;

use App\Contracts\People\SecondFactorStates;
use App\Models\People\Person;
use Illuminate\Database\ConnectionInterface;

/**
 * A person's second factor as a reset that commits between two reads leaves it: set up when read outside
 * a transaction, gone when read inside one. A test of a finish that must read it again under the person's
 * lock, in its transaction, is run with it.
 */
final readonly class SetUpOutsideTransactions implements SecondFactorStates
{
    /**
     * @param  ConnectionInterface  $database  The connection whose transaction is looked at.
     */
    public function __construct(private ConnectionInterface $database) {}

    /**
     * Set up outside a transaction, not inside one.
     *
     * @param  Person  $person  The person.
     */
    #[\Override]
    public function isSetUp(Person $person): bool
    {
        return $this->database->transactionLevel() === 0;
    }

    /**
     * Everyone outside a transaction, nobody inside one.
     *
     * @param  list<Person>  $people  The people.
     * @return array<int, true>
     */
    #[\Override]
    public function setUpAmong(array $people): array
    {
        return $this->database->transactionLevel() === 0 ? array_fill_keys(array_map(static fn (Person $person): int => $person->id, $people), true) : [];
    }
}
