<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

use App\Enums\Integrations\PaymentProviderAbility;
use App\Support\Refusal;

/**
 * The call of {@see PaymentProviderAbility::ReceivesHandedOverMethods} (docs/design.md PAY-48): another
 * payment company handed saved methods over to this one, and each member's method now has a new token
 * here. The core reads a method by its new token to prove it is here, and to take its hints, before it
 * records the new token in place of the old. It only reads.
 */
interface PaymentMethodReceiver
{
    /**
     * Read a method that was handed over, by its new token here.
     *
     * @param  string  $token  Its token here.
     * @return PaymentSavedMethod|Refusal|null Null when no method here has that token; a refusal with code
     *                                         `unavailable` when it cannot be asked now.
     */
    public function readHandedOverMethod(#[\SensitiveParameter] string $token): PaymentSavedMethod|Refusal|null;
}
