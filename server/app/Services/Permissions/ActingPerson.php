<?php

declare(strict_types=1);

namespace App\Services\Permissions;

use App\Contracts\People\PersonRecords;
use App\Models\People\Person;
use App\Support\Api\Caller;
use Illuminate\Http\Request;

/**
 * The person making a change to roles (docs/design.md PRM-7): the caller's person. The global admin
 * permission is for a person only (PRM-14), so the permission function never lets a key alone this far.
 */
final readonly class ActingPerson
{
    /**
     * @param  PersonRecords  $people  Finds the caller's person.
     */
    public function __construct(private PersonRecords $people) {}

    /**
     * The person calling.
     *
     * @param  Request  $request  A request that passed the API layer.
     *
     * @throws \LogicException When the caller has no person who stands, which the permission function
     *                         never lets through to a change of roles.
     */
    public function of(Request $request): Person
    {
        $personId = Caller::of($request)->personId;
        $person = $personId === null ? null : $this->people->find($personId->value);
        if ($person === null) {
            throw new \LogicException('system.globalAdmin is for a person only: the permission step refuses a caller with no person who stands.');
        }

        return $person;
    }
}
