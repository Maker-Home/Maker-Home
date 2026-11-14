<?php

declare(strict_types=1);

namespace App\Enums\Payments;

/**
 * Where a charge stands (docs/design.md PAY-16, section 8.2): ordered in the transaction of whatever
 * wanted the money, sent to the payment company by a worker, and then pending, succeeded or failed by the
 * company's answer. Only an order never sent is dropped. A charge in sending is never recorded as failed:
 * it is settled by reading it at the company by the system's own id for it.
 */
enum PaymentsChargeState: string
{
    /** Ordered and not yet sent to the payment company. */
    case Ordered = 'ordered';

    /** Sent to the payment company, whose answer is not yet recorded: it may have taken the money. */
    case Sending = 'sending';

    /** The payment company took it and has not yet said whether it went through. */
    case Pending = 'pending';

    /** The money was taken, and the payment is on the ledger. */
    case Succeeded = 'succeeded';

    /** The payment company refused it, with its reason; nothing was taken. */
    case Failed = 'failed';

    /** Never sent: an order made with the payer present that was not carried out in time, so nobody is charged long after they left. */
    case Dropped = 'dropped';

    /**
     * Whether it is settled for good: nothing more happens to it.
     */
    public function isSettled(): bool
    {
        return match ($this) {
            self::Succeeded, self::Failed, self::Dropped => true,
            self::Ordered, self::Sending, self::Pending => false,
        };
    }
}
