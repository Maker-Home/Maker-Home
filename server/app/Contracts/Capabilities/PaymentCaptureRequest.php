<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

use App\Support\Integrations\PaymentFields;
use App\Support\Memberships\Money;

/**
 * What the core asks a payment provider to take of an amount it holds (docs/design.md section 8.2).
 */
final readonly class PaymentCaptureRequest
{
    /**
     * @param  string  $reference  The system's own id for the charge that was held.
     * @param  string  $idempotencyKey  The key the call is made under, made from the row it serves.
     * @param  string  $providerReference  The provider's own id for the hold.
     * @param  Money  $amount  What to take, above nothing and no more than was held.
     *
     * @throws \InvalidArgumentException When a value is not of its shape.
     */
    public function __construct(
        public string $reference,
        public string $idempotencyKey,
        public string $providerReference,
        public Money $amount,
    ) {
        if (! PaymentFields::isReference($reference) || ! PaymentFields::isReference($idempotencyKey) || ! PaymentFields::isProviderReference($providerReference)) {
            throw new \InvalidArgumentException('A capture names its reference, its key and the provider\'s id for the hold.');
        }
        if (! PaymentFields::isAmount($amount) || $amount->amount === 0) {
            throw new \InvalidArgumentException('A capture takes an amount above nothing.');
        }
    }
}
