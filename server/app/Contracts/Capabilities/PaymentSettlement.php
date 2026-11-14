<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

use App\Support\Integrations\PaymentFields;
use App\Support\Memberships\Money;

/**
 * One payout of a payment company (docs/design.md PAY-51): what the charges it carried came to, the fees
 * it kept and what it paid out, which is the one less the other.
 */
final readonly class PaymentSettlement
{
    /**
     * @param  string  $providerReference  The provider's own id for the payout.
     * @param  \DateTimeImmutable  $paidOutAt  When it was paid out.
     * @param  Money  $gross  What the charges it carried came to.
     * @param  Money  $fees  What the company kept.
     * @param  Money  $net  What it paid out.
     * @param  list<string>  $chargeProviderReferences  The provider's own ids for the charges it carried.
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
    ) {
        if (! PaymentFields::isProviderReference($providerReference)) {
            throw new ProviderNonsense('A payout names the provider\'s own id for it.');
        }
        if ($gross->currency !== $fees->currency || $gross->currency !== $net->currency || $gross->amount - $fees->amount !== $net->amount
            || ! PaymentFields::isAmount($gross) || ! PaymentFields::isAmount($fees)) {
            throw new ProviderNonsense('A payout is in one currency, and pays out what its charges came to less its fees.');
        }
        foreach ($chargeProviderReferences as $charge) {
            if (! PaymentFields::isProviderReference($charge)) {
                throw new ProviderNonsense('A payout names each charge it carried by the provider\'s own id.');
            }
        }
    }
}
