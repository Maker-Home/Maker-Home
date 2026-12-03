<?php

declare(strict_types=1);

namespace App\Services\People;

use App\Contracts\PathRecordResolver;
use App\Models\People\Person;
use App\Models\People\Proof;

/**
 * Resolves `proofId` in a path (docs/design.md SEC-10, MEM-23): a proof of the person the path named
 * before it, ended or not. Anyone else's, like one that never was, is not found.
 */
final readonly class ProofPathResolver implements PathRecordResolver
{
    /**
     * @param  Proofs  $proofs  The proofs.
     */
    public function __construct(private Proofs $proofs) {}

    /**
     * The proof an id names.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  The records before it: `personId`, the person.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): ?Proof
    {
        $person = $resolvedBefore['personId'] ?? null;

        return $person instanceof Person ? $this->proofs->findOf($person, $value) : null;
    }

    /**
     * The record it is a part of: it narrows to the `personId` before it, and answers another's as none.
     */
    #[\Override]
    public function partOf(): string
    {
        return 'personId';
    }
}
