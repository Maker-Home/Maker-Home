<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

use App\Enums\Integrations\PaymentTransactionType;
use App\Support\Integrations\PaymentFields;
use App\Support\Memberships\Money;

/**
 * One charge or refund a payment company made, as it lists them one by one (docs/design.md PAY-14, P4):
 * the company's own id for it, whether it took money or gave it back, the charge a refund gives back from
 * where the company names one, what moved, when, and the system's own id where it carries one. It carries
 * no name, email address, card digit or other part of a payment method.
 */
final readonly class PaymentTransaction
{
    /**
     * @param  string  $providerReference  The payment company's own id for it.
     * @param  PaymentTransactionType  $type  A charge, or a refund.
     * @param  ?string  $chargeProviderReference  The company's id for the charge a refund gives back from; null
     *                                            for a refund that names none, and always for a charge.
     * @param  Money  $amount  What moved, above nothing.
     * @param  \DateTimeImmutable  $at  When the company made it.
     * @param  ?string  $referenceId  The system's own id, where it carries one; null otherwise.
     *
     * @throws PluginNonsense When a value is not of its shape.
     */
    public function __construct(
        public string $providerReference,
        public PaymentTransactionType $type,
        public ?string $chargeProviderReference,
        public Money $amount,
        public \DateTimeImmutable $at,
        public ?string $referenceId = null,
    ) {
        if (! PaymentFields::isProviderRecordId($providerReference)
            || ($chargeProviderReference !== null && ($type !== PaymentTransactionType::Refund || ! PaymentFields::isProviderRecordId($chargeProviderReference)))) {
            throw new PluginNonsense('A transaction names the payment company\'s own id for it, and a refund the charge it gives back from where it names one.');
        }
        if (! PaymentFields::isAmount($amount) || $amount->amount === 0) {
            throw new PluginNonsense('A transaction moved an amount above nothing, in a currency.');
        }
        if ($referenceId !== null && ! PaymentFields::isReference($referenceId)) {
            throw new PluginNonsense('A transaction carries the system\'s own id, or none.');
        }
    }
}
