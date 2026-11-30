<?php

declare(strict_types=1);

namespace App\Support\PaymentReports;

use App\Enums\PaymentReports\PaymentReportsRefundState;
use App\Http\Resources\Reference;
use App\Models\PaymentReports\RefundOrder;
use App\Models\People\Person;
use App\Support\PublicId;

/**
 * An order to give money back as it is read (docs/design.md PAY-10): the order, its payer, its payment,
 * what it gives back of each line, where it stands now and whether it is stuck, the refund it made on the
 * ledger, and its admins.
 */
final readonly class RefundOrderView
{
    /**
     * @param  RefundOrder  $order  The order.
     * @param  Person  $payer  The person the money goes back to.
     * @param  PublicId  $paymentId  The payment it gives back of.
     * @param  list<array{lineId: PublicId, amount: int}>  $lines  What goes back of each line, in order.
     * @param  PaymentReportsRefundState  $state  Where it stands now, lapsed worked out.
     * @param  ?PublicId  $refundId  The refund on the ledger; null unless the money went back.
     * @param  ?PublicId  $orderedBy  The admin who ordered it; null for a refund the system ordered itself.
     * @param  ?PublicId  $confirmedBy  The admin who confirmed it; null while it waits, and for a refund the system confirmed itself.
     * @param  ?Reference  $orderedByKey  The integration key that ordered it; null where a person or the system did.
     * @param  ?Reference  $confirmedByKey  The integration key that confirmed it; null where a person or the system did, and while it waits.
     * @param  bool  $stuck  Whether it is stuck, sent or pending past the setting's age.
     */
    public function __construct(
        public RefundOrder $order,
        public Person $payer,
        public PublicId $paymentId,
        public array $lines,
        public PaymentReportsRefundState $state,
        public ?PublicId $refundId,
        public ?PublicId $orderedBy,
        public ?PublicId $confirmedBy,
        public ?Reference $orderedByKey,
        public ?Reference $confirmedByKey,
        public bool $stuck,
    ) {}
}
