<?php

declare(strict_types=1);

namespace App\Support\Payments;

use App\Http\Resources\Reference;
use App\Models\Payments\Charge;
use App\Models\People\Person;
use App\Support\PublicId;

/**
 * A charge with what an answer names of it (docs/design.md PAY-16): its payer, each line it pays with
 * its invoice, the method it is charged to, the payment it made, the admin who ordered it and the
 * purchase it pays, and whether it is stuck.
 */
final readonly class ChargeView
{
    /**
     * @param  Charge  $charge  The charge.
     * @param  ?Person  $payer  Whose money; null for a purchase's charge whose buyer is not on record yet.
     * @param  list<array{invoiceId: PublicId, lineId: PublicId, amount: int}>  $lines  What it pays, in order, in minor units.
     * @param  ?PublicId  $paymentMethodId  The method it is charged to.
     * @param  ?PublicId  $paymentId  The payment it made on the ledger.
     * @param  ?PublicId  $orderedById  The admin who ordered it for the payer.
     * @param  ?Reference  $orderedByKey  The integration key that ordered it for the payer; null where a person, the payer or the system did.
     * @param  ?PublicId  $purchaseId  The purchase whose checkout's charge it is; null for a charge of no purchase.
     * @param  bool  $stuck  Whether it is stuck, sent or pending past the setting's age.
     */
    public function __construct(
        public Charge $charge,
        public ?Person $payer,
        public array $lines,
        public ?PublicId $paymentMethodId,
        public ?PublicId $paymentId,
        public ?PublicId $orderedById,
        public ?Reference $orderedByKey,
        public ?PublicId $purchaseId,
        public bool $stuck,
    ) {}
}
