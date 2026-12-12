<?php

declare(strict_types=1);

namespace App\Services\People;

use App\Contracts\PathRecordResolver;
use App\Contracts\People\PersonRepository;
use App\Models\People\Person;

/**
 * Resolves `personId` and `guardianPersonId` in a path (docs/design.md SEC-10): a person who stands,
 * by their public id. A person merged into another, like one who never was, is not found. Whether the
 * caller may reach the person is the permission function's, asked next.
 */
final readonly class PersonPathResolver implements PathRecordResolver
{
    /**
     * @param  PersonRepository  $people  The people.
     */
    public function __construct(private PersonRepository $people) {}

    /**
     * The person an id names.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  The records before it, which do not narrow a person.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): ?Person
    {
        return $this->people->find($value);
    }

    /**
     * None: its id is judged as a first record.
     */
    #[\Override]
    public function parentParameter(): ?string
    {
        return null;
    }
}
