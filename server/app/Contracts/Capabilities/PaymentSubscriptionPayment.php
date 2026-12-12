<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

use App\Support\Integrations\PaymentFields;
use App\Support\Memberships\Money;

/**
 * A payment a payment company took for a subscription it runs itself, as it lists them over a period
 * (docs/design.md MIG-35, section 8.8, P4): the subscription's own id at the company, which is the key, the
 * company's own id for the payment, what it took, when, and the payer's email address where the company
 * gives one. It carries no name, card digit or other part of a payment method.
 */
final readonly class PaymentSubscriptionPayment
{
    /**
     * @param  string  $subscriptionKey  The payment company's own id for the subscription.
     * @param  string  $paymentReference  The payment company's own id for the payment.
     * @param  Money  $amount  What it took, above nothing.
     * @param  \DateTimeImmutable  $at  When it took it, by the payment company's own time.
     * @param  ?string  $payerAddress  The payer's email address at the payment company, where it gives one.
     *
     * @throws PluginNonsense When a value is not of its shape.
     */
    public function __construct(
        public string $subscriptionKey,
        public string $paymentReference,
        public Money $amount,
        public \DateTimeImmutable $at,
        #[\SensitiveParameter] public ?string $payerAddress = null,
    ) {
        if (! PaymentFields::isProviderReference($subscriptionKey) || ! PaymentFields::isProviderRecordId($paymentReference)) {
            throw new PluginNonsense('A subscription\'s payment names the subscription, and the payment, by the payment company\'s own ids.');
        }
        if (! PaymentFields::isAmount($amount) || $amount->amount === 0) {
            throw new PluginNonsense('A subscription\'s payment took an amount above nothing, in a currency.');
        }
        if (! PaymentFields::isWords($payerAddress)) {
            throw new PluginNonsense('A subscription\'s payment gives the payer\'s address as short text.');
        }
    }
}
