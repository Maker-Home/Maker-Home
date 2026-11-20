<?php

declare(strict_types=1);

namespace App\Support\PaymentReports;

use App\Services\PaymentReports\AutomaticRefunds;
use App\Support\Refusal;

/**
 * A refund ordered at once was refused part way (docs/design.md PAY-24): thrown inside its own savepoint so
 * the order it wrote is undone, and caught by {@see AutomaticRefunds}, which
 * leaves the credit awaiting the treasurer. It never leaves that class.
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
