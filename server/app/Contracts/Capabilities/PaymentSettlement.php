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
     * @param  string  $providerReference  The provider's own id for the payout.
     * @param  \DateTimeImmutable  $paidOutAt  When it was paid out.
     * @param  Money  $gross  What the charges it carried came to.
     * @param  Money  $fees  What the company kept.
     * @param  Money  $net  What it paid out; below nothing where it took more back than it carried.
     * @param  list<string>  $chargeProviderReferences  The provider's own ids for the charges it carried.
     * @param  ?Money  $returned  What it took back of earlier charges, not below nothing; null for nothing.
     * @param  ?Money  $adjustments  Any other change it made to the payout, above or below nothing; null for none.
     *
     * @throws ProviderNonsense When the amounts are of more than one currency or do not add up, or an id is not of its shape.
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
    ) {
        if (! PaymentFields::isProviderReference($providerReference)) {
            throw new ProviderNonsense('A payout names the provider\'s own id for it.');
        }
        $returnedAmount = $returned === null ? 0 : $returned->amount;
        $adjustedAmount = $adjustments === null ? 0 : $adjustments->amount;
        $currencies = array_unique(array_map(static fn (Money $money): string => $money->currency, array_filter([$gross, $fees, $net, $returned, $adjustments])));
        if (count($currencies) !== 1 || $gross->amount - $returnedAmount - $fees->amount + $adjustedAmount !== $net->amount
            || ! PaymentFields::isAmount($gross) || ! PaymentFields::isAmount($fees) || ($returned !== null && ! PaymentFields::isAmount($returned))
            || preg_match('/^[A-Z]{3}\z/', $net->currency) !== 1) {
            throw new ProviderNonsense('A payout is in one currency, and pays out what its charges came to, less what it took back and its fees, with its adjustments.');
        }
        foreach ($chargeProviderReferences as $charge) {
            if (! PaymentFields::isProviderReference($charge)) {
                throw new ProviderNonsense('A payout names each charge it carried by the provider\'s own id.');
            }
        }
    }
}
