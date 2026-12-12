<?php

declare(strict_types=1);

namespace App\Services\People;

use App\Contracts\People\PersonRepository;
use App\Models\People\Person;
use App\Support\Api\Caller;
use Illuminate\Http\Request;

/**
 * The person making a call, for an operation that names who did what: who suspended a person, who saw
 * an ID. Such an operation is declared for a person's token alone, so the API layer never lets a key
 * calling by itself this far.
 */
final readonly class CallingPerson
{
    /**
     * @param  PersonRepository  $people  Finds the caller's person.
     */
    public function __construct(private PersonRepository $people) {}

    /**
     * The person calling, or null for a key calling by itself.
     *
     * @param  Request  $request  A request that passed the API layer.
     */
    public function find(Request $request): ?Person
    {
        $personId = Caller::of($request)->personId;

        return $personId === null ? null : $this->people->find($personId->value);
    }

    /**
     * The person calling, who must be one.
     *
     * @param  Request  $request  A request that passed the API layer.
     *
     * @throws \LogicException When the caller has no person who stands, which an operation declared for
     *                         a person's token never lets through.
     */
    public function of(Request $request): Person
    {
        $person = $this->find($request);
        if ($person === null) {
            throw new \LogicException('This operation is declared for a person\'s token, and the caller has no person who stands.');
        }

        return $person;
    }
}
