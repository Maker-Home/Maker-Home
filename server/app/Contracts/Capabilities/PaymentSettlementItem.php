<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

use App\Enums\Payments\PaymentSettlementItemType;
use App\Support\Integrations\PaymentFields;
use App\Support\Memberships\Money;

/**
 * One item of a payout (docs/design.md INT-18): a payment, refund or dispute it carried, or a fee or other
 * change, with the amount it moved the payout by and the fee the company kept of it. What the item paid out
 * is its amount less its fee.
 */
final readonly class PaymentSettlementItem
{
    /**
     * @param  PaymentSettlementItemType  $type  What it is.
     * @param  string  $providerReference  The payment company's own id for it: for a payment the charge's, for a refund
     *                                     the refund's, for a dispute the dispute's, else the company's id for the entry.
     * @param  Money  $amount  What it moved the payout by, before its fee: above nothing for a payment or a dispute
     *                         given back, below nothing for a refund, a dispute taken back or a fee.
     * @param  Money  $fee  What the company kept of it, above nothing; below nothing for a fee given back.
     *
     * @throws PluginNonsense When the id is not of its shape, the two are of two currencies, or a payment's amount is below nothing.
     */
    public function __construct(
        public PaymentSettlementItemType $type,
        public string $providerReference,
        public Money $amount,
        public Money $fee,
    ) {
        if (! PaymentFields::isProviderRecordId($providerReference)) {
            throw new PluginNonsense('A payout\'s item names the payment company\'s own id for it.');
        }
        if ($amount->currency !== $fee->currency || preg_match('/^[A-Z]{3}\z/', $amount->currency) !== 1) {
            throw new PluginNonsense('A payout\'s item is in one currency.');
        }
        if ($type === PaymentSettlementItemType::Payment && $amount->amount < 0) {
            throw new PluginNonsense('A payment a payout carried is not below nothing.');
        }
    }

    /**
     * What it paid out: its amount less its fee.
     */
    public function net(): Money
    {
        return $this->amount->minus($this->fee);
    }
}
