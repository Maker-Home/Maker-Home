<?php

declare(strict_types=1);

namespace App\Services\People;

use App\Contracts\PathRecordResolver;
use App\Models\People\AffiliationType;

/**
 * Resolves `affiliationTypeId` in a path, and in an input (docs/design.md SEC-10, MEM-23): an affiliation type by
 * its public id, retired or not, since a retired type is still read and renamed. An operation that takes
 * a type for a new affiliation or a discount refuses a retired one itself. Whether the caller may reach it is
 * the permission function's, asked next.
 */
final readonly class AffiliationTypePathResolver implements PathRecordResolver
{
    /**
     * @param  AffiliationTypes  $types  The types.
     */
    public function __construct(private AffiliationTypes $types) {}

    /**
     * The type an id names.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  Nothing comes before it in a path.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): ?AffiliationType
    {
        return $this->types->find($value);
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
