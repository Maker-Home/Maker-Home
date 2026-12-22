<?php

declare(strict_types=1);

namespace App\Enums\Payments;

/**
 * Where a charge stands (PAY-16, docs/design.md section 8.2): ordered in the transaction of whatever
 * wanted the money, sent to the payment company by a worker, and then pending, succeeded or failed by the
 * company's answer. Only a charge nothing was taken for is dropped: an order never sent, or one the company
 * says it never had. A charge in sending is never recorded as failed by a read: it is settled by reading
 * it at the company by the system's own id for it, or by an admin by hand once it is stuck.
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

    /** Nothing was taken, and it is not sent: past the life of an order made with the payer present, or no longer one to send because its method ended, a line owes less or a line is billed elsewhere. */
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
