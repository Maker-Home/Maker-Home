<?php

declare(strict_types=1);

namespace App\Support\Ledger;

use App\Enums\Ledger\LedgerPayoutOrderState;
use App\Http\Resources\Reference;
use App\Models\Ledger\CreditPayout;
use App\Models\Ledger\CreditPayoutOrder;
use App\Models\People\Person;
use App\Support\PublicId;

/**
 * An order to pay credit out as read (docs/design.md PAY-41): the order, its payer, who ordered it, its
 * confirmation and who made it, and where it stands now.
 */
final readonly class PayoutOrderView
{
    /**
     * @param  CreditPayoutOrder  $order  The order.
     * @param  Person  $payer  Whose credit it pays out.
     * @param  ?PublicId  $orderedBy  The admin who ordered it; null where an integration key did.
     * @param  ?Reference  $orderedByIntegrationKey  The integration key that ordered it; null where a person did.
     * @param  ?CreditPayout  $payout  Its confirmation; null while it is not confirmed.
     * @param  ?PublicId  $confirmedBy  The admin who confirmed it; null while it is not confirmed, and where an integration key did.
     * @param  ?Reference  $confirmedByIntegrationKey  The integration key that confirmed it; null otherwise.
     * @param  LedgerPayoutOrderState  $state  Where it stands now.
     */
    public function __construct(
        public CreditPayoutOrder $order,
        public Person $payer,
        public ?PublicId $orderedBy,
        public ?Reference $orderedByIntegrationKey,
        public ?CreditPayout $payout,
        public ?PublicId $confirmedBy,
        public ?Reference $confirmedByIntegrationKey,
        public LedgerPayoutOrderState $state,
    ) {}
}
