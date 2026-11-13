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
 * operation and its records and counts for one call: answering yes uses it up. One asked for `recent`
 * counts when it was given within the minutes a setting allows.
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
}
