<?php

declare(strict_types=1);

namespace App\Services\People;

use App\Contracts\PathRecordResolver;
use App\Contracts\People\HouseholdRepository;
use App\Models\People\Household;

/**
 * Resolves `householdId` in a path (docs/design.md SEC-10): a household by its public id.
 */
final readonly class HouseholdPathResolver implements PathRecordResolver
{
    /**
     * @param  HouseholdRepository  $households  The households.
     */
    public function __construct(private HouseholdRepository $households) {}

    /**
     * The household an id names.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  Nothing comes before it in a path.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): ?Household
    {
        return $this->households->find($value);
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
