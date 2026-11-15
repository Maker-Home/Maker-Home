<?php

declare(strict_types=1);

namespace App\Enums\Integrations;

/**
 * What a payment plugin reports about a subscription its payment company runs itself (docs/design.md section 8.8,
 * PAY-56), as it hands it to the core's SubscriptionReports.
 */
enum SubscriptionReportKind: string
{
    /** A payment of the subscription was received. */
    case PaymentReceived = 'paymentReceived';

    /** A payment of the subscription failed or was skipped. */
    case PaymentFailed = 'paymentFailed';

    /** The subscription was canceled or ended. */
    case Ended = 'ended';

    /** A payment of the subscription was refunded or reversed. */
    case Refunded = 'refunded';

    /** Anything else the payment company says about it, kept with its history and acted on by nobody. */
    case Other = 'other';
}
