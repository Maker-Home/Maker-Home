<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

use App\Enums\Integrations\PaymentAbility;
use App\Enums\Integrations\PaymentFailureReason;
use App\Support\Refusal;

/**
 * The calls of {@see PaymentAbility::AuthorizesWithoutCapture} (docs/design.md section 8.2): hold
 * an amount on a saved method without taking it, then capture it or void it. Each acts at the payment
 * company, carries the system's own id and an idempotency key, and moves money once however often it is
 * repeated. A hold, captured or voided, is kept under the system's reference, so a repeat of any of the
 * three, and a read of the charge, answers it as it now stands: a voided hold reads as voided, and is
 * never held again or captured.
 */
interface PaymentAuthorization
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
     *                               reference and id; `invalidArgument` for one voided, or for more than it
     *                               holds; `unavailable` when nothing was done.
     */
    public function capture(PaymentCaptureRequest $request): PaymentCharge|Refusal;

    /**
     * Void a hold, taking nothing. Voiding one already voided is done already, and answers the same.
     *
     * @param  string  $referenceId  The system's own id for the charge that was held.
     * @param  string  $providerReference  The payment company's own id for the hold.
     * @return true|Refusal A refusal with code `notFound` for a hold it does not have under that
     *                      reference and id; `invalidArgument` for one already captured, which is never voided;
     *                      `unavailable` when nothing was done.
     */
    public function void(string $referenceId, string $providerReference): true|Refusal;
}
