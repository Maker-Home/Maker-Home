<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

use App\Enums\Integrations\PaymentAbility;
use App\Support\Integrations\PaymentFields;
use App\Support\Memberships\Money;

/**
 * What the core asks a payment plugin to give back of a charge it took (docs/design.md section 8.2,
 * PAY-50): an amount, under the system's own id for the refund, which the payment company keeps as its
 * reference, and an idempotency key made from the row the refund serves. A repeat of the same request
 * refunds once. It carries what was charged, so a part refund is told from a whole one before any
 * plugin is asked. A charge its payment company made before this system, which an import brought, is
 * named by the company's own id alone: the system's id for it is that of the payment the import brought,
 * which the company never kept, and only a plugin that declares
 * {@see PaymentAbility::RefundsChargesMadeElsewhere} is asked to give one back.
 */
final readonly class PaymentRefundRequest
{
    /**
     * @param  string  $reference  The system's own id for the refund.
     * @param  string  $idempotencyKey  The key the call is made under, made from the row it serves.
     * @param  string  $chargeReference  The system's own id for the charge it gives back from; for a charge
     *                                   made elsewhere, the id of the payment the import brought.
     * @param  string  $chargeCompanyReference  The payment company's own id for that charge.
     * @param  Money  $amount  What to give back, above nothing.
     * @param  Money  $charged  What the charge took, in the same currency, not below the amount.
     * @param  bool  $chargeMadeElsewhere  Whether the payment company made the charge before this system,
     *                                     so it carries none of the system's ids and is found by the
     *                                     company's own id alone.
     *
     * @throws \InvalidArgumentException When a value is not of its shape, or it gives back more than was taken.
     */
    public function __construct(
        public string $reference,
        public string $idempotencyKey,
        public string $chargeReference,
        public string $chargeCompanyReference,
        public Money $amount,
        public Money $charged,
        public bool $chargeMadeElsewhere = false,
    ) {
        if (! PaymentFields::isReference($reference) || ! PaymentFields::isReference($idempotencyKey) || ! PaymentFields::isReference($chargeReference)) {
            throw new \InvalidArgumentException('A refund names its reference, its key and its charge in letters, digits and . _ : -.');
        }
        if (! PaymentFields::isCompanyRecordId($chargeCompanyReference)) {
            throw new \InvalidArgumentException('A refund names the payment company\'s own id for its charge.');
        }
        if (! PaymentFields::isAmount($amount) || $amount->amount === 0 || $amount->currency !== $charged->currency || $amount->amount > $charged->amount) {
            throw new \InvalidArgumentException('A refund gives back an amount above nothing, in the charge\'s currency, and no more than it took.');
        }
    }

    /**
     * Whether it gives back less than the charge took.
     */
    public function isPartial(): bool
    {
        return $this->amount->amount < $this->charged->amount;
    }
}
