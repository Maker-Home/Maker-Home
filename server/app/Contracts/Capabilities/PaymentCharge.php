<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

use App\Enums\Integrations\PaymentFailureReason;
use App\Enums\Integrations\PaymentOutcome;
use App\Support\Integrations\PaymentFields;
use App\Support\Memberships\Money;

/**
 * A charge as a payment provider has it (docs/design.md section 8.2), in the system's own terms: it
 * succeeded, is pending, or failed with one of the four reasons. It names the system's own id for the
 * charge, which the provider kept as its reference, so a charge whose answer was lost is found again by
 * that id (PAY-16). One that is authorized and not yet taken has succeeded and is not captured.
 */
final readonly class PaymentCharge
{
    /**
     * @param  string  $reference  The system's own id for the charge.
     * @param  ?string  $providerReference  The provider's own id for it; given once it succeeded.
     * @param  PaymentOutcome  $outcome  Where it stands.
     * @param  ?PaymentFailureReason  $failureReason  Why it failed; given when it failed and only then.
     * @param  Money  $amount  What it charged, or asked for.
     * @param  \DateTimeImmutable  $at  When it came to stand where it does, by the provider.
     * @param  bool  $captured  Whether the money was taken; false for an authorization not yet captured.
     * @param  ?string  $detail  The provider's own code or words for its outcome, for an admin; never the payer's details.
     *
     * @throws ProviderNonsense When it does not hold what its outcome needs, or a value is not of its shape.
     */
    public function __construct(
        public string $reference,
        public ?string $providerReference,
        public PaymentOutcome $outcome,
        public ?PaymentFailureReason $failureReason,
        public Money $amount,
        public \DateTimeImmutable $at,
        public bool $captured = true,
        public ?string $detail = null,
    ) {
        if (! PaymentFields::isReference($reference)) {
            throw new ProviderNonsense('A charge names the system\'s own id for it.');
        }
        if ($providerReference !== null && ! PaymentFields::isProviderReference($providerReference)) {
            throw new ProviderNonsense('A charge\'s id at the provider has 1 to '.PaymentFields::REFERENCE_MAX_LENGTH.' printable characters and no card number.');
        }
        if (($outcome === PaymentOutcome::Failed) !== ($failureReason !== null)) {
            throw new ProviderNonsense('A failed charge says why, and only a failed one.');
        }
        if ($outcome === PaymentOutcome::Succeeded && $providerReference === null) {
            throw new ProviderNonsense('A charge that succeeded carries the provider\'s own id for it.');
        }
        if (! $captured && $outcome === PaymentOutcome::Failed) {
            throw new ProviderNonsense('Only a charge that did not fail can be an authorization not yet captured.');
        }
        if (! PaymentFields::isAmount($amount) || ! PaymentFields::isWords($detail)) {
            throw new ProviderNonsense('A charge carries an amount not below nothing, and words of at most '.PaymentFields::WORDS_MAX_LENGTH.' characters.');
        }
    }
}
