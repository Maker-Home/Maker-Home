<?php

declare(strict_types=1);

namespace App\Support\Api;

use App\Contracts\FreshProofVerifier;
use App\Enums\Catalogue\FreshProof;

/**
 * The fresh-proof records until the sign-in part binds its own: no proof has been given, so an operation
 * that asks for one is refused.
 */
final readonly class NoFreshProofs implements FreshProofVerifier
{
    /**
     * None counts.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  FreshProof  $asked  What the operation asks for.
     * @param  string  $operationId  The operation.
     * @param  list<string>  $recordIds  The ids in the path.
     */
    #[\Override]
    public function hasProof(Caller $caller, FreshProof $asked, string $operationId, array $recordIds): bool
    {
        return false;
    }

    /**
     * Nothing to claim: no proof was named.
     */
    #[\Override]
    public function claim(): bool
    {
        return true;
    }
}
