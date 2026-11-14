<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

use App\Support\Integrations\PaymentFields;
use App\Support\Memberships\Money;

/**
 * A payment taken at a payment provider outside this system (docs/design.md PAY-61, PAY-62): the amount,
 * the tax the provider collected where it reports it, when, where, and who, where the provider knows the
 * customer.
 */
final readonly class PaymentOutsidePayment
{
    /**
     * @param  string  $providerReference  The provider's own id for the payment.
     * @param  ?string  $reference  The system's own id, for a payment this system started there; null otherwise.
     * @param  Money  $amount  What was taken.
     * @param  ?Money  $tax  The tax the provider collected, of the same currency; null where it does not report it.
     * @param  \DateTimeImmutable  $at  When it was taken.
     * @param  ?string  $place  The provider's name for where it was taken, such as a register's location.
     * @param  ?string  $payerAddress  The customer's email address, where the provider knows the customer.
     * @param  ?string  $providerCustomerReference  The provider's own id for the customer, where it knows one.
     *
     * @throws ProviderNonsense When a value is not of its shape.
     */
    public function __construct(
        public string $providerReference,
        public ?string $reference,
        public Money $amount,
        public ?Money $tax,
        public \DateTimeImmutable $at,
        public ?string $place = null,
        public ?string $payerAddress = null,
        public ?string $providerCustomerReference = null,
    ) {
        if (! PaymentFields::isProviderReference($providerReference) || ($reference !== null && ! PaymentFields::isReference($reference))
            || ($providerCustomerReference !== null && ! PaymentFields::isProviderReference($providerCustomerReference))) {
            throw new ProviderNonsense('An outside payment names the provider\'s own id for it, and the system\'s where it started it.');
        }
        if (! PaymentFields::isAmount($amount) || ($tax !== null && (! PaymentFields::isAmount($tax) || $tax->currency !== $amount->currency))) {
            throw new ProviderNonsense('An outside payment carries an amount, and any tax in the same currency.');
        }
        if (! PaymentFields::isWords($place) || ! PaymentFields::isWords($payerAddress)) {
            throw new ProviderNonsense('An outside payment gives its place and its payer\'s address as short text.');
        }
    }
}
