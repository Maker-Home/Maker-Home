<?php

declare(strict_types=1);

namespace App\Support\Billing;

use App\Support\Refusal;

/**
 * Thrown inside a billing run's transaction where its price or its charge is refused, so the transaction
 * rolls back whole and no invoice stands without what it was raised to do. The run catches it, writes
 * its row and answers the refusal; it never leaves the billing part.
 */
final class RenewalNotRaised extends \RuntimeException
{
    /**
     * @param  Refusal  $refusal  What was refused.
     */
    public function __construct(public readonly Refusal $refusal)
    {
        parent::__construct($refusal->devMessage);
    }
}
