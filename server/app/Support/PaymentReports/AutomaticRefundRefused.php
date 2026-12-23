<?php

declare(strict_types=1);

namespace App\Support\PaymentReports;

use App\Support\Refusal;

/**
 * A refund ordered at once was refused part way (PAY-24): thrown inside its own savepoint so
 * the order it wrote is undone and the credit is left awaiting the treasurer. It never leaves the part
 * that orders refunds at once.
 */
final class AutomaticRefundRefused extends \RuntimeException
{
    /**
     * @param  Refusal  $refusal  What was refused.
     */
    public function __construct(public readonly Refusal $refusal)
    {
        parent::__construct($refusal->devMessage);
    }
}
