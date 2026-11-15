<?php

declare(strict_types=1);

namespace App\Enums\PaymentReports;

/**
 * What an admin settling a stuck refund by hand states that the payment company's own records show of it
 * (docs/design.md PAY-10, PAY-16).
 */
enum PaymentReportsRefundHandSettlement: string
{
    /** The company gave the money back: the refund is recorded on the ledger exactly as the worker would have recorded it. */
    case GivenBack = 'givenBack';

    /** The company gave nothing back: the refund is recorded as failed, and what it held of the payment can be given back again. */
    case NotGivenBack = 'notGivenBack';
}
