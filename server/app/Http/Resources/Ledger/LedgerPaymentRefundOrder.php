<?php

declare(strict_types=1);

namespace App\Http\Resources\Ledger;

use App\Enums\PaymentReports\PaymentReportsRefundState;
use App\Http\Resources\Memberships\Money;
use App\Support\Contract\Example;
use App\Support\PublicId;

/**
 * An order to give money of a payment back that is not settled yet, as the payment names it
 * (PAY-10, SEC-59): its id, which its own read takes, where it stands, what goes back and
 * when it was ordered.
 */
#[Example(['id' => 'Bs5kD8tL', 'state' => 'awaitingConfirmation', 'orderedAt' => '2030-05-04T18:30:00Z'])]
final readonly class LedgerPaymentRefundOrder
{
    /**
     * @param  PublicId  $id  The order's id.
     * @param  PaymentReportsRefundState  $state  Where it stands now: waiting for its confirmation, or confirmed and still to settle at the payment company.
     * @param  Money  $amount  What goes back in all, tax included.
     * @param  \DateTimeInterface  $orderedAt  When it was ordered.
     */
    public function __construct(
        public PublicId $id,
        public PaymentReportsRefundState $state,
        public Money $amount,
        public \DateTimeInterface $orderedAt,
    ) {}
}
