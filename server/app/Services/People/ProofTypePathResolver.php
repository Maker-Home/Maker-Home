<?php

declare(strict_types=1);

namespace App\Services\People;

use App\Contracts\PathRecordResolver;
use App\Models\People\ProofType;

/**
 * Resolves `proofTypeId` in a path, and in an input (docs/design.md SEC-10, MEM-23): a type of proof by
 * its public id, retired or not, since a retired type is still read and renamed. An operation that takes
 * a type for a new proof or a discount refuses a retired one itself. Whether the caller may reach it is
 * the permission function's, asked next.
 */
final readonly class ProofTypePathResolver implements PathRecordResolver
{
    /**
     * @param  ProofTypes  $types  The types.
     */
    public function __construct(private ProofTypes $types) {}

    /**
     * The type an id names.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  Nothing comes before it in a path.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): ?ProofType
    {
        return $this->types->find($value);
    }

    /**
     * None: its id is judged as a first record.
     */
    #[\Override]
    public function partOf(): ?string
    {
        return null;
    }
}
