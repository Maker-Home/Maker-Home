<?php

declare(strict_types=1);

namespace App\Services\People;

use App\Contracts\PathRecordResolver;
use App\Models\People\Affiliation;
use App\Models\People\Person;

/**
 * Resolves `affiliationId` in a path (docs/design.md SEC-10, MEM-23): an affiliation of the person the path named
 * before it, ended or not. Anyone else's, like one that never was, is not found.
 */
final readonly class AffiliationPathResolver implements PathRecordResolver
{
    /**
     * @param  Affiliations  $affiliations  The affiliations.
     */
    public function __construct(private Affiliations $affiliations) {}

    /**
     * The affiliation an id names.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  The records before it: `personId`, the person.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): ?Affiliation
    {
        $person = $resolvedBefore['personId'] ?? null;

        return $person instanceof Person ? $this->affiliations->findOf($person, $value) : null;
    }

    /**
     * The record it is a part of: it narrows to the `personId` before it, and answers another's as none.
     */
    #[\Override]
    public function parentParameter(): string
    {
        return 'personId';
    }
}
