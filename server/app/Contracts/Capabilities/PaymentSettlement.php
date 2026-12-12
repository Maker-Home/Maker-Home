<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

use App\Enums\Payments\PaymentSettlementItemType;
use App\Support\Integrations\PaymentFields;
use App\Support\Memberships\Money;

/**
 * One payout of a payment company (docs/design.md PAY-14, PAY-51): what the charges it carried came to,
 * what it took back of earlier ones (refunds, and disputes lost or held back), the fees it kept, any other
 * adjustment it made, and what it paid out. What it paid out is what the charges came to, less what it
 * took back and its fees, with the adjustments: so a payout that carries refunds can come to less than
 * nothing, which the company then takes from the account.
 *
 * Its items (INT-18) are each payment, refund and dispute it carried, with its amount and fee, and any fee
 * or other change apart from them; a plugin that reads them gives them all, and their nets then add up to
 * what was paid out. A plugin that cannot read them gives none, and names the charges alone.
 */
final readonly class PaymentSettlement
{
    /**
     * @param  string  $providerReference  The payment company's own id for the payout.
     * @param  \DateTimeImmutable  $paidOutAt  When it was paid out.
     * @param  Money  $gross  What the charges it carried came to.
     * @param  Money  $fees  What the company kept.
     * @param  Money  $net  What it paid out; below nothing where it took more back than it carried.
     * @param  list<string>  $chargeProviderReferences  The payment company's own ids for the charges it carried.
     * @param  ?Money  $returned  What it took back of earlier charges, not below nothing; null for nothing.
     * @param  ?Money  $adjustments  Any other change it made to the payout, above or below nothing; null for none.
     * @param  list<PaymentSettlementItem>  $items  Its items (INT-18), all of them, or none where the plugin cannot read them.
     *
     * @throws PluginNonsense When the amounts are of more than one currency or do not add up, the items' nets do not add up to
     *                        what it paid out, or an id is not of its shape.
     */
    public function __construct(
        public string $providerReference,
        public \DateTimeImmutable $paidOutAt,
        public Money $gross,
        public Money $fees,
        public Money $net,
        public array $chargeProviderReferences = [],
        public ?Money $returned = null,
        public ?Money $adjustments = null,
        public array $items = [],
    ) {
        if (! PaymentFields::isProviderRecordId($providerReference)) {
            throw new PluginNonsense('A payout names the payment company\'s own id for it.');
        }
        $currencies = array_unique(array_map(static fn (Money $money): string => $money->currency, array_filter([$gross, $fees, $net, $returned, $adjustments])));
        if (count($currencies) !== 1 || ! self::addsUp($gross, $fees, $net, $returned, $adjustments)
            || ! PaymentFields::isAmount($gross) || ! PaymentFields::isAmount($fees) || ($returned !== null && ! PaymentFields::isAmount($returned))
            || preg_match('/^[A-Z]{3}\z/', $net->currency) !== 1) {
            throw new PluginNonsense('A payout is in one currency, and pays out what its charges came to, less what it took back and its fees, with its adjustments.');
        }
        $sum = new Money(0, $net->currency);
        foreach ($items as $item) {
            if ($item->amount->currency !== $net->currency) {
                throw new PluginNonsense('A payout\'s items are each of its currency.');
            }
            $sum = $sum->plus($item->net());
        }
        if ($items !== [] && $sum->compareTo($net) !== 0) {
            throw new PluginNonsense('A payout\'s items, each less its fee, add up to what it paid out.');
        }
        foreach ($chargeProviderReferences as $charge) {
            if (! PaymentFields::isProviderRecordId($charge)) {
                throw new PluginNonsense('A payout names each charge it carried by the payment company\'s own id.');
            }
        }
    }

    /**
     * Whether what was paid out is what the charges came to, less what was taken back and the fees, with
     * the adjustments. The amounts are of one currency; a sum too large for an integer does not add up.
     *
     * @param  Money  $gross  What the charges came to.
     * @param  Money  $fees  What the company kept.
     * @param  Money  $net  What it paid out.
     * @param  ?Money  $returned  What it took back, null for nothing.
     * @param  ?Money  $adjustments  Its other changes, null for none.
     */
    private static function addsUp(Money $gross, Money $fees, Money $net, ?Money $returned, ?Money $adjustments): bool
    {
        $nothing = new Money(0, $gross->currency);
        try {
            return $gross->minus($returned ?? $nothing)->minus($fees)->plus($adjustments ?? $nothing)->compareTo($net) === 0;
        } catch (\InvalidArgumentException) {
            return false;
        }
    }

    /**
     * The payment company's ids for the charges it carried: those it names, and each payment among its items.
     *
     * @return list<string>
     */
    public function charges(): array
    {
        $charges = $this->chargeProviderReferences;
        foreach ($this->items as $item) {
            if ($item->type === PaymentSettlementItemType::Payment) {
                $charges[] = $item->providerReference;
            }
        }

        return array_values(array_unique($charges));
    }
}
