<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

use App\Enums\Integrations\PaymentFailureReason;
use App\Enums\Integrations\PaymentOutcome;
use App\Support\Integrations\PaymentFields;
use App\Support\Memberships\Money;

/**
 * A refund as a payment plugin gives it (docs/design.md section 8.2), in the system's own terms: it
 * succeeded, is pending, or failed with one of the four reasons, under the system's own id for it.
 */
final readonly class PaymentRefund
{
    /**
     * @param  string  $referenceId  The system's own id for the refund.
     * @param  ?string  $providerReference  The payment company's own id for it; given once it succeeded.
     * @param  PaymentOutcome  $outcome  Where it stands.
     * @param  ?PaymentFailureReason  $failureReason  Why it failed; given when it failed and only then.
     * @param  Money  $amount  What it gives back.
     * @param  \DateTimeImmutable  $at  When it came to stand where it does, by the payment company's time.
     *
     * @throws PluginNonsense When it does not hold what its outcome needs, or a value is not of its shape.
     */
    public function __construct(
        public string $referenceId,
        public ?string $providerReference,
        public PaymentOutcome $outcome,
        public ?PaymentFailureReason $failureReason,
        public Money $amount,
        public \DateTimeImmutable $at,
    ) {
        if (! PaymentFields::isReference($referenceId) || ($providerReference !== null && ! PaymentFields::isProviderRecordId($providerReference))) {
            throw new PluginNonsense('A refund names the system\'s own id for it, and the payment company\'s in printable characters.');
        }
        if (($outcome === PaymentOutcome::Failed) !== ($failureReason !== null) || ($outcome === PaymentOutcome::Succeeded && $providerReference === null)) {
            throw new PluginNonsense('A failed refund says why, and only a failed one; one that succeeded carries the payment company\'s own id.');
        }
        if (! PaymentFields::isAmount($amount)) {
            throw new PluginNonsense('A refund carries an amount not below nothing.');
        }
    }
}
