<?php

declare(strict_types=1);

namespace App\Support\SignIn;

/**
 * The proofs given for one call that the call is about to use (docs/design.md SEC-59): the API layer's
 * fresh-proof step names each here, and the claim that it is used is written as the call's own
 * transaction commits, so a call that is refused or fails afterwards leaves its proof unused.
 *
 * One per process, held in memory: a proof named here and not used by the next commit is dropped when
 * that transaction rolls back or the request ends.
 */
final class PendingProofUses
{
    /** @var list<int> The row keys of the proofs to mark used. */
    private array $proofIds = [];

    /**
     * Name a proof the call will use.
     *
     * @param  int  $proofId  The proof's row key.
     */
    public function add(int $proofId): void
    {
        $this->proofIds[] = $proofId;
    }

    /**
     * Take every proof named, and forget them.
     *
     * @return list<int>
     */
    public function take(): array
    {
        $taken = $this->proofIds;
        $this->proofIds = [];

        return $taken;
    }
}
