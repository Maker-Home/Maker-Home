<?php

declare(strict_types=1);

namespace App\Enums\LegacySubscriptions;

/**
 * How a legacy subscription on record and the payment company's own differ (docs/design.md MIG-35, MIG-37), each to
 * be explained before the move. A subscription is live at the company while its last payment is no more
 * than its interval and the days a payment may be late behind.
 */
enum LegacySubscriptionDifferenceType: string
{
    /** Active on record with the company's id, and not live at the company, whether the company took any payment of it or not. */
    case NotActiveAtProvider = 'notActiveAtProvider';

    /** Active on record with no id of the company's. */
    case NoProviderId = 'noProviderId';

    /** Active on record and live at the company, with another amount. */
    case AmountDiffers = 'amountDiffers';

    /** Active on record and live at the company, with another interval. */
    case IntervalDiffers = 'intervalDiffers';

    /** Live at the company, and no subscription on record has its id. */
    case NoRecordHere = 'noRecordHere';

    /** Ended on record, and live at the company with a payment after its end. */
    case LiveAfterEnded = 'liveAfterEnded';

    /** A payment the company took of a subscription whose membership the import source bills, that no payment the listener would have recorded answers (MIG-37). */
    case NoShadowRow = 'noShadowRow';

    /** A payment the listener would have recorded of such a subscription, that no payment the company took answers (MIG-37). */
    case ShadowRowWithoutPayment = 'shadowRowWithoutPayment';

    /** A payment the listener would have recorded of another amount than the company's payment it answers (MIG-37). */
    case ShadowAmountDiffers = 'shadowAmountDiffers';
}
