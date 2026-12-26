<?php

declare(strict_types=1);

namespace App\Http\Resources\Recovery;

use App\Enums\Integrations\PaymentFailureReason;
use App\Enums\Payments\PaymentsChargeState;
use App\Http\Resources\Memberships\Money;
use App\Models\Payments\Charge;
use App\Support\Contract\Example;
use App\Support\PublicId;

/**
 * One charge of a case of a failed payment, as the API gives it (PAY-21, PAY-16): the charge
 * that failed, a retry, or a payment made from the case's link, with where it stands and why it failed.
 */
#[Example(['chargeId' => 'Wd8fJ5kE', 'state' => 'ordered', 'orderedAt' => '2030-05-04T18:30:00Z', 'failureReason' => null])]
final readonly class RecoveryCaseCharge
{
    /**
     * @param  PublicId  $chargeId  The charge.
     * @param  PaymentsChargeState  $state  Where it stands: ordered, sending and pending are unsettled.
     * @param  Money  $amount  How much.
     * @param  \DateTimeInterface  $orderedAt  When it was ordered.
     * @param  ?PaymentFailureReason  $failureReason  Why it failed; null unless it failed.
     */
    public function __construct(
        public PublicId $chargeId,
        public PaymentsChargeState $state,
        public Money $amount,
        public \DateTimeInterface $orderedAt,
        public ?PaymentFailureReason $failureReason,
    ) {}

    /**
     * The answer for one charge.
     *
     * @param  Charge  $charge  The charge.
     */
    public static function of(Charge $charge): self
    {
        return new self($charge->publicId(), $charge->state, new Money($charge->amount, $charge->currency), $charge->ordered_at, $charge->failure_reason);
    }
}
