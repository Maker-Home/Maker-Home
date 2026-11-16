<?php

declare(strict_types=1);

namespace App\Enums\PaymentReports;

/**
 * Where an order to give money of a payment back stands (docs/design.md PAY-10, SEC-59, PAY-16): waiting
 * for the confirmation the reauthentication is given for, then carried out at the payment company that took the
 * payment, as a charge is. Whether one nobody confirmed has lapsed is worked out from its age when it is
 * read, and never stored: the answer says `lapsed` in its place.
 */
enum PaymentReportsRefundState: string
{
    /** Ordered with its amount, and not confirmed yet: nothing has moved. */
    case AwaitingConfirmation = 'awaitingConfirmation';

    /** Not confirmed, and ordered too long ago to be confirmed: nothing moved, and it is ordered again. Never stored. */
    case Lapsed = 'lapsed';

    /** Confirmed, and not yet sent to the payment company. */
    case Ordered = 'ordered';

    /** Sent to the payment company, whose answer is not yet recorded: it may have given the money back. It is sent again under the same key until it is known. */
    case Sending = 'sending';

    /** The payment company took it and has not yet said whether the money went back. */
    case Pending = 'pending';

    /** The money went back, and the refund is on the ledger. */
    case Succeeded = 'succeeded';

    /** The payment company refused it, with its reason; nothing went back. */
    case Failed = 'failed';

    /**
     * Whether it is settled for good: nothing more happens to it.
     */
    public function isSettled(): bool
    {
        return match ($this) {
            self::Succeeded, self::Failed, self::Lapsed => true,
            self::AwaitingConfirmation, self::Ordered, self::Sending, self::Pending => false,
        };
    }

    /**
     * Whether it is confirmed and not yet settled, so what it gives back is held from what is left of its
     * payment, and its plugin is not switched off under it.
     */
    public function isUnderWay(): bool
    {
        return match ($this) {
            self::Ordered, self::Sending, self::Pending => true,
            self::AwaitingConfirmation, self::Lapsed, self::Succeeded, self::Failed => false,
        };
    }
}
