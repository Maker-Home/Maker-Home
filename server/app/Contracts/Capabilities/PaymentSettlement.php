<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

use App\Support\Integrations\PaymentFields;
use App\Support\Memberships\Money;

/**
 * One payout of a payment company (docs/design.md PAY-14, PAY-51): what the charges it carried came to,
 * what it took back of earlier ones (refunds, and disputes lost or held back), the fees it kept, any other
 * adjustment it made, and what it paid out. What it paid out is what the charges came to, less what it
 * took back and its fees, with the adjustments: so a payout that carries refunds can come to less than
 * nothing, which the company then takes from the account.
 */
final readonly class PaymentSettlement
{
    /**
     * @param  string  $companyReference  The payment company's own id for the payout.
     * @param  \DateTimeImmutable  $paidOutAt  When it was paid out.
     * @param  Money  $gross  What the charges it carried came to.
     * @param  Money  $fees  What the company kept.
     * @param  Money  $net  What it paid out; below nothing where it took more back than it carried.
     * @param  list<string>  $chargeCompanyReferences  The payment company's own ids for the charges it carried.
     * @param  ?Money  $returned  What it took back of earlier charges, not below nothing; null for nothing.
     * @param  ?Money  $adjustments  Any other change it made to the payout, above or below nothing; null for none.
     *
     * @throws PluginNonsense When the amounts are of more than one currency or do not add up, or an id is not of its shape.
     */
    public function __construct(
        public string $companyReference,
        public \DateTimeImmutable $paidOutAt,
        public Money $gross,
        public Money $fees,
        public Money $net,
        public array $chargeCompanyReferences = [],
        public ?Money $returned = null,
        public ?Money $adjustments = null,
    ) {
        if (! PaymentFields::isCompanyRecordId($companyReference)) {
            throw new PluginNonsense('A payout names the payment company\'s own id for it.');
        }
        $currencies = array_unique(array_map(static fn (Money $money): string => $money->currency, array_filter([$gross, $fees, $net, $returned, $adjustments])));
        if (count($currencies) !== 1 || ! self::addsUp($gross, $fees, $net, $returned, $adjustments)
            || ! PaymentFields::isAmount($gross) || ! PaymentFields::isAmount($fees) || ($returned !== null && ! PaymentFields::isAmount($returned))
            || preg_match('/^[A-Z]{3}\z/', $net->currency) !== 1) {
            throw new PluginNonsense('A payout is in one currency, and pays out what its charges came to, less what it took back and its fees, with its adjustments.');
        }
        foreach ($chargeCompanyReferences as $charge) {
            if (! PaymentFields::isCompanyRecordId($charge)) {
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
}
