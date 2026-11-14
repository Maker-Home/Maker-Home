<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

use App\Enums\Integrations\PaymentFailureReason;
use App\Enums\Integrations\PaymentProviderAbility;
use App\Support\Refusal;

/**
 * The calls of {@see PaymentProviderAbility::AuthorizesWithoutCapture} (docs/design.md section 8.2): hold
 * an amount on a saved method without taking it, then take it or let it go. Each acts at the payment
 * company, carries the system's own id and an idempotency key, and moves money once however often it is
 * repeated. A hold, taken or let go, is kept under the system's reference, so a repeat of any of the
 * three, and a read of the charge, answers it as it now stands: a hold let go reads as released, and is
 * never held again or taken.
 */
interface PaymentAuthorizer
{
    /**
     * Hold an amount on a saved method. What it answers has succeeded and is not captured, or failed; a
     * method it no longer holds is a failed hold with {@see PaymentFailureReason::NeverWorks}.
     *
     * @param  PaymentChargeRequest  $request  The charge to hold.
     * @return PaymentCharge|Refusal A refusal with code `unavailable` when nothing was done.
     */
    public function authorize(PaymentChargeRequest $request): PaymentCharge|Refusal;

    /**
     * Take what was held, or less, in the hold's currency; a repeat takes once.
     *
     * @param  PaymentCaptureRequest  $request  What to take.
     * @return PaymentCharge|Refusal A refusal with code `notFound` for a hold it does not have under that
     *                               reference and id; `malformed` for one let go, or for more than it
     *                               holds; `unavailable` when nothing was done.
     */
    public function capture(PaymentCaptureRequest $request): PaymentCharge|Refusal;

    /**
     * Let a hold go, taking nothing. Letting go one already let go is done already, and answers the same.
     *
     * @param  string  $reference  The system's own id for the charge that was held.
     * @param  string  $providerReference  The provider's own id for the hold.
     * @return true|Refusal A refusal with code `notFound` for a hold it does not have under that
     *                      reference and id; `malformed` for one already taken, which is never let go;
     *                      `unavailable` when nothing was done.
     */
    public function release(string $reference, string $providerReference): true|Refusal;
}
