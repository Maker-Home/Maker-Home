<?php

declare(strict_types=1);

namespace App\Services\NoShows;

use App\Contracts\People\PersonRecords;
use App\Models\People\Person;
use App\Support\Api\Caller;

/**
 * The admin who makes a decision on a block from registering or a no-show (docs/design.md EVT-21): the
 * person signed in, since deciding is for a person only, so every decision names who made it.
 */
final readonly class DecidingAdmin
{
    /**
     * @param  PersonRecords  $people  The caller's person.
     */
    public function __construct(private PersonRecords $people) {}

    /**
     * The person who calls.
     *
     * @param  Caller  $caller  Who is calling.
     *
     * @throws \LogicException When no person calls, which the permission step never lets through.
     */
    public function of(Caller $caller): Person
    {
        $signedIn = $caller->signedInPersonId();

        return ($signedIn === null ? null : $this->people->find($signedIn->value))
            ?? throw new \LogicException('events.registrationBlock.decide is for a person: the permission step refuses a call without one.');
    }
}
