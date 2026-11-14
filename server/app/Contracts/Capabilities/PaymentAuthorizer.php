<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

use App\Enums\Integrations\PaymentProviderAbility;
use App\Support\Refusal;

/**
 * The calls of {@see PaymentProviderAbility::AuthorizesWithoutCapture} (docs/design.md section 8.2): hold
 * an amount on a saved method without taking it, then take it or let it go. Each acts at the payment
 * company, carries the system's own id and an idempotency key, and moves money once however often it is
 * repeated.
 */
interface PaymentAuthorizer
{
    /**
     * Hold an amount on a saved method. What it answers has succeeded and is not captured, or failed.
     *
     * @param  PaymentChargeRequest  $request  The charge to hold.
     * @return PaymentCharge|Refusal A refusal with code `unavailable` when it cannot be asked now.
     */
    public function authorize(PaymentChargeRequest $request): PaymentCharge|Refusal;

    /**
     * Take what was held, or less.
     *
     * @param  PaymentCaptureRequest  $request  What to take.
     * @return PaymentCharge|Refusal A refusal with code `notFound` for a hold it does not have;
     *                               `unavailable` when it cannot be asked now.
     */
    public function capture(PaymentCaptureRequest $request): PaymentCharge|Refusal;

    /**
     * Let a hold go, taking nothing. Letting go one already gone is done already.
     *
     * @param  string  $reference  The system's own id for the charge that was held.
     * @param  string  $providerReference  The provider's own id for the hold.
     * @return true|Refusal A refusal with code `unavailable` when it cannot be asked now.
     */
    public function release(string $reference, string $providerReference): true|Refusal;
}
