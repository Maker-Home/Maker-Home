<?php

declare(strict_types=1);

namespace App\Enums\LegacySubscriptions;

/**
 * What a report of a subscription the payment company runs itself would have done, while the import source
 * still bills its membership and nothing is done here (docs/design.md MIG-37).
 */
enum LegacyShadowRowType: string
{
    /** A payment would have been recorded against the membership. */
    case PaymentRecorded = 'paymentRecorded';

    /** A refund or a reversal would have been recorded against its payment. */
    case RefundRecorded = 'refundRecorded';

    /** A case of a payment that failed, was skipped or did not come would have been opened. */
    case CaseOpened = 'caseOpened';

    /** The subscription would have been marked ended, and the membership billed here from its next term. */
    case Ended = 'ended';
}
