<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

use App\Support\Integrations\PaymentFields;

/**
 * A saved method that already exists in a payment company's account, as it lists one to be adopted
 * (docs/design.md MIG-12): the method, and who it belongs to there, so the core can tie it to a person.
 */
final readonly class PaymentAdoptableMethod
{
    /**
     * @param  PaymentSavedMethod  $method  The method.
     * @param  string  $companyCustomerReference  The payment company's own id for the customer it belongs to.
     * @param  ?string  $payerAddress  The customer's email address there, where it holds one.
     * @param  ?string  $payerName  The customer's name there, where it holds one.
     *
     * @throws PluginNonsense When a value is not of its shape.
     */
    public function __construct(
        public PaymentSavedMethod $method,
        public string $companyCustomerReference,
        public ?string $payerAddress = null,
        public ?string $payerName = null,
    ) {
        if (! PaymentFields::isCompanyReference($companyCustomerReference) || ! PaymentFields::isWords($payerAddress) || ! PaymentFields::isWords($payerName)) {
            throw new PluginNonsense('A method to adopt names its customer at the payment company, and gives the customer\'s address and name as short text.');
        }
    }
}
