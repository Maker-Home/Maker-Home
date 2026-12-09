<?php

declare(strict_types=1);

namespace App\Support\Reimbursements;

use App\Support\Refusal;

/**
 * A refusal part way through making or voiding a reimbursement request (docs/design.md PAY-74, PAY-77), thrown
 * so the whole transaction is undone, a request and the receipts kept before it among it, and caught to answer
 * the refusal.
 */
final class ReimbursementRefused extends \RuntimeException
{
    /**
     * @param  Refusal  $refusal  The refusal.
     */
    public function __construct(public readonly Refusal $refusal)
    {
        parent::__construct($refusal->devMessage);
    }
}
