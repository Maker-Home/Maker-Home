<?php

declare(strict_types=1);

namespace App\Support\Admin;

/**
 * What a kept form or page waits for while the dialog that confirms it is you is open (docs/design.md
 * SEC-59, SEC-21): a fresh proof for one operation, or the second factor again once a role's powers have
 * lapsed. The state the dialog carries says which waits.
 */
enum ProofKind: string
{
    /** A fresh proof, begun at the API for one operation and one record (beginFreshProof). */
    case FreshProof = 'freshProof';

    /** The second factor again, for the role's powers (beginSecondFactorAgain). */
    case SecondFactor = 'secondFactor';
}
