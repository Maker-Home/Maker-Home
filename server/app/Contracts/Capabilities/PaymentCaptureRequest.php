<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

use App\Support\Integrations\PaymentFields;
use App\Support\Memberships\Money;

/**
 * What the core asks a payment plugin to take of an amount its payment company holds (docs/design.md section 8.2): what
 * was held, as the hold was answered, and what to take of it, which is never more and never in another
 * currency. A plugin takes no more than its payment company holds, whatever the request says was held.
 */
final readonly class PaymentCaptureRequest
{
    /**
     * @param  string  $referenceId  The system's own id for the charge that was held.
     * @param  string  $idempotencyKey  The key the call is made under, made from the row it serves.
     * @param  string  $providerReference  The payment company's own id for the hold.
     * @param  Money  $amount  What to take, above nothing and no more than was held.
     * @param  Money  $held  What was held, as the hold was answered.
     *
     * @throws \InvalidArgumentException When a value is not of its shape, or it takes more than was held.
     */
    public function __construct(
        public string $referenceId,
        public string $idempotencyKey,
        public string $providerReference,
        public Money $amount,
        public Money $held,
    ) {
        if (! PaymentFields::isReference($referenceId) || ! PaymentFields::isReference($idempotencyKey) || ! PaymentFields::isProviderRecordId($providerReference)) {
            throw new \InvalidArgumentException('A capture names its reference, its key and the payment company\'s id for the hold.');
        }
        if (! PaymentFields::isAmount($amount) || $amount->amount === 0 || $amount->currency !== $held->currency || $amount->amount > $held->amount) {
            throw new \InvalidArgumentException('A capture takes an amount above nothing, in the hold\'s currency, and no more than was held.');
        }
    }
}
