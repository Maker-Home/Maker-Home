<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

use App\Support\Integrations\PaymentFields;

/**
 * A saved method that already exists in a provider's account, as it lists one to be adopted
 * (docs/design.md MIG-12): the method, and who it belongs to there, so the core can tie it to a person.
 */
final readonly class PaymentAdoptableMethod
{
    /**
     * @param  PaymentSavedMethod  $method  The method.
     * @param  string  $providerCustomerReference  The provider's own id for the customer it belongs to.
     * @param  ?string  $payerAddress  The customer's email address there, where it holds one.
     * @param  ?string  $payerName  The customer's name there, where it holds one.
     *
     * @throws ProviderNonsense When a value is not of its shape.
     */
    public function __construct(
        public PaymentSavedMethod $method,
        public string $providerCustomerReference,
        public ?string $payerAddress = null,
        public ?string $payerName = null,
    ) {
        if (! PaymentFields::isProviderReference($providerCustomerReference) || ! PaymentFields::isWords($payerAddress) || ! PaymentFields::isWords($payerName)) {
            throw new ProviderNonsense('A method to adopt names its customer at the provider, and gives the customer\'s address and name as short text.');
        }
    }
}
