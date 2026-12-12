<?php

declare(strict_types=1);

namespace App\Enums\LegacySubscriptions;

/**
 * What a line of the comparison of the legacy subscriptions on record with the ones a payment company runs
 * counts (docs/design.md MIG-35, MIG-37), on both sides: the payment company's live subscriptions, and the active ones on record here;
 * and, of the subscriptions whose membership the import source still bills, the company's payments beside
 * the payments the listener would have recorded.
 */
enum LegacySubscriptionComparisonMeasure: string
{
    /** Every subscription. */
    case Subscriptions = 'subscriptions';

    /** The active subscriptions on record with no id of the payment company's; the company has none such. */
    case NoProviderId = 'noProviderId';

    /** The subscriptions of one amount: the company's last payment's, or the amount on record. */
    case ByAmount = 'byAmount';

    /** The subscriptions of one interval in months. */
    case ByInterval = 'byInterval';

    /** The payment company's payments of a subscription whose membership the import source bills that no payment the listener would have recorded answers (MIG-37): counted at the company. */
    case PaymentsWithoutShadowRow = 'paymentsWithoutShadowRow';

    /** The payments the listener would have recorded that no payment of the company's answers (MIG-37): counted here. */
    case ShadowRowsWithoutPayment = 'shadowRowsWithoutPayment';

    /** The payments the listener would have recorded of another amount than the company's payment they answer (MIG-37): counted on both sides. */
    case ShadowAmountsDiffer = 'shadowAmountsDiffer';
}
