<?php

declare(strict_types=1);

namespace App\Enums\LegacySubscriptions;

/**
 * What a line of the comparison of the legacy subscriptions on record with the ones a payment company runs
 * counts (docs/design.md MIG-35), on both sides: the payment company's live subscriptions, and the active ones on record here.
 */
enum LegacySubscriptionComparisonMeasure: string
{
    /** Every subscription. */
    case Subscriptions = 'subscriptions';

    /** The active subscriptions on record with no id of the payment company's; the company has none such. */
    case NoCompanyId = 'noCompanyId';

    /** The subscriptions of one amount: the company's last payment's, or the amount on record. */
    case ByAmount = 'byAmount';

    /** The subscriptions of one interval in months. */
    case ByInterval = 'byInterval';
}
