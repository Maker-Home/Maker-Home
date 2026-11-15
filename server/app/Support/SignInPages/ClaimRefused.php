<?php

declare(strict_types=1);

namespace App\Support\SignInPages;

use App\Support\Refusal;

/**
 * A claim that cannot be made, found part way through its press's transaction (docs/design.md MIG-4,
 * MEM-20): thrown so that the transaction rolls back whole, the link left unused and no password set, and
 * caught by the flow that opened it, which answers the refusal. It is an expected answer carried out of a
 * transaction, never a failure for the error log.
 */
final class ClaimRefused extends \RuntimeException
{
    /**
     * @param  Refusal  $refusal  What the claim is answered.
     */
    public function __construct(public readonly Refusal $refusal)
    {
        parent::__construct($refusal->devMessage);
    }
}
