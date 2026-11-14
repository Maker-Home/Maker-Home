<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

use App\Enums\Integrations\PaymentFailureReason;

/**
 * What a payment provider answers when it completes a checkout (docs/design.md section 8.2): the charge
 * it made, the method it saved, or both. A checkout that charges nothing and could not save its method
 * says why, in the system's own terms.
 */
final readonly class PaymentCheckoutOutcome
{
    /**
     * @param  ?PaymentCharge  $charge  The charge it made; null when the checkout charges nothing.
     * @param  ?PaymentSavedMethod  $savedMethod  The method it saved; null when it was not asked to, or could not.
     * @param  ?PaymentFailureReason  $failureReason  Why nothing was saved, for a checkout that charges nothing; null otherwise.
     *
     * @throws ProviderNonsense When it holds neither a charge, a method nor a reason, or a reason beside them.
     */
    public function __construct(
        public ?PaymentCharge $charge,
        public ?PaymentSavedMethod $savedMethod = null,
        public ?PaymentFailureReason $failureReason = null,
    ) {
        if ($charge === null && $savedMethod === null && $failureReason === null) {
            throw new ProviderNonsense('A completed checkout made a charge, saved a method, or says why it did neither.');
        }
        if ($failureReason !== null && ($charge !== null || $savedMethod !== null)) {
            throw new ProviderNonsense('A completed checkout\'s own reason is only for one that charged nothing and saved nothing; a charge says its own.');
        }
    }
}
