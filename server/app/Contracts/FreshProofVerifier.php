<?php

declare(strict_types=1);

namespace App\Contracts;

use App\Enums\Catalogue\FreshProof;
use App\Support\Api\Caller;

/**
 * Whether a caller has given the fresh proof an operation asks for (docs/design.md SEC-59): the sign-in
 * part's records of proofs, read by the API layer.
 *
 * A proof is given on the sign-in pages and nowhere else. One asked for `each` time is tied to one
 * operation and its records and counts for one call: answering yes names it for the call, and the call
 * claims it as the first statement of its own transaction ({@see claim()}). One asked for an operation
 * that asks for a `recent` proof counts for every such operation when it was given within the minutes a
 * setting allows; one asked for `each` never counts as recent.
 */
interface FreshProofVerifier
{
    /**
     * Whether a proof that counts is there for this call, using up a proof given for `each`.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  FreshProof  $asked  What the operation asks for; never `none`, which the layer does not ask.
     * @param  string  $operationId  The operation, as the contract names it.
     * @param  list<string>  $recordIds  The public ids in the path, in order.
     */
    public function hasProof(Caller $caller, FreshProof $asked, string $operationId, array $recordIds): bool;

    /**
     * Claim the proofs {@see hasProof()} named for this call as used, as the first statement of the
     * call's transaction, so the claim commits or rolls back with the call. A second call holding the
     * same proof waits on the first call's claim and then finds it taken.
     *
     * @return bool True when every proof named is the call's, or none was named; false when another
     *              call claimed one first, so this call is refused before its code runs.
     */
    public function claim(): bool;
}
