<?php

declare(strict_types=1);

namespace App\Services\Documents;

use App\Contracts\People\PersonRecords;
use App\Models\People\Person;
use App\Support\Api\Caller;
use Illuminate\Http\Request;

/**
 * Who makes a version of a document (docs/design.md CNT-4): the caller's person. An integration key that calls
 * alone makes it in no person's name, and the audit trail names the key.
 */
final readonly class DocumentAuthors
{
    /**
     * @param  PersonRecords  $people  Finds the caller's person.
     */
    public function __construct(private PersonRecords $people) {}

    /**
     * The person calling; null for a key that calls alone.
     *
     * @param  Request  $request  A request that passed the API layer.
     */
    public function of(Request $request): ?Person
    {
        $personId = Caller::of($request)->personId;

        return $personId === null ? null : $this->people->find($personId->value);
    }
}
