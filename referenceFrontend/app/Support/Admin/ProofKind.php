<?php

declare(strict_types=1);

namespace App\Support\Admin;

/**
 * What a kept form or page waits for on the server's sign-in pages (docs/design.md SEC-59, SEC-21):
 * a fresh proof for one operation, or the second factor again once a role's powers have lapsed. Both
 * come back to the frontend's one return address, and the state says which waits.
 */
enum ProofKind: string
{
    /** A fresh proof, asked of the API for one operation and one record (requestFreshProof). */
    case FreshProof = 'freshProof';

    /** The second factor again, at the server's own address for it, for the role's powers. */
    case SecondFactor = 'secondFactor';
}
