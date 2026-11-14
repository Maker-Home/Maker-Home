<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

use App\Enums\Integrations\PaymentFailureReason;
use App\Enums\Integrations\PaymentMethodKind;
use App\Enums\Integrations\PaymentOutcome;
use App\Enums\Integrations\PaymentReportKind;
use App\Support\Integrations\PaymentFields;
use App\Support\Memberships\Money;

/**
 * What a payment provider's incoming call reports, in the system's own terms and never as the call's
 * body (docs/design.md INT-16, section 8.2): a charge, a refund, a dispute or a saved method, by the
 * provider's own id and, where the call carries it, the system's own reference, so the core finds the
 * charge by either. A report is a prompt: where the provider can be asked, the core reads the charge and
 * acts on what it reads; the outcome here is what the call said, for a provider that cannot be asked. A
 * report can arrive before the charge it names is recorded here, and the core keeps it until it is.
 */
final readonly class PaymentReport
{
    /**
     * @param  PaymentReportKind  $kind  What it is about.
     * @param  string  $providerReference  The provider's own id for what it is about: the charge, the
     *                                     refund, the dispute, or the saved method's token.
     * @param  \DateTimeImmutable  $at  When it happened, by the provider, which orders one report against another.
     * @param  ?string  $reference  The system's own id for the charge or the refund, where the call carries it.
     * @param  ?string  $chargeProviderReference  For a refund or a dispute, the provider's own id for its charge.
     * @param  ?PaymentOutcome  $outcome  Where a charge or a refund stands, as the call said; given for those two.
     * @param  ?PaymentFailureReason  $failureReason  Why it failed; given when it failed and only then.
     * @param  ?Money  $amount  The amount the call names: charged, given back, or disputed.
     * @param  ?PaymentSavedMethod  $method  The method as it now is; given for a method the provider updated.
     *
     * @throws ProviderNonsense When it does not hold what its kind needs, or a value is not of its shape.
     */
    public function __construct(
        public PaymentReportKind $kind,
        #[\SensitiveParameter] public string $providerReference,
        public \DateTimeImmutable $at,
        public ?string $reference = null,
        public ?string $chargeProviderReference = null,
        public ?PaymentOutcome $outcome = null,
        public ?PaymentFailureReason $failureReason = null,
        public ?Money $amount = null,
        public ?PaymentSavedMethod $method = null,
    ) {
        $aboutMethod = $kind === PaymentReportKind::MethodUpdated || $kind === PaymentReportKind::MethodRemoved;
        if ($aboutMethod ? ! self::isToken($providerReference) : ! PaymentFields::isProviderReference($providerReference)) {
            throw new ProviderNonsense('A report names what it is about by the provider\'s own id, or a method by its token.');
        }
        if ($method !== null && $method->token !== $providerReference) {
            throw new ProviderNonsense('A report of a method names it by its token.');
        }
        if (($reference !== null && ! PaymentFields::isReference($reference))
            || ($chargeProviderReference !== null && ! PaymentFields::isProviderReference($chargeProviderReference))) {
            throw new ProviderNonsense('A report\'s ids are of their shapes.');
        }
        $movesMoney = $kind === PaymentReportKind::Charge || $kind === PaymentReportKind::Refund;
        if ($movesMoney !== ($outcome !== null) || (($outcome === PaymentOutcome::Failed) !== ($failureReason !== null))) {
            throw new ProviderNonsense('A report of a charge or a refund says where it stands, with a reason when it failed, and no other report does.');
        }
        if (($kind === PaymentReportKind::Refund || $kind === PaymentReportKind::Dispute) && $chargeProviderReference === null) {
            throw new ProviderNonsense('A report of a refund or a dispute names its charge.');
        }
        if (($kind === PaymentReportKind::MethodUpdated) !== ($method !== null)) {
            throw new ProviderNonsense('A report of a method the provider updated carries the method as it now is, and no other report does.');
        }
        if ($amount !== null && ! PaymentFields::isAmount($amount)) {
            throw new ProviderNonsense('A report\'s amount is not below nothing.');
        }
    }

    /**
     * Whether a text can be a saved method's token, as {@see PaymentSavedMethod} holds one.
     *
     * @param  string  $token  The text.
     */
    private static function isToken(string $token): bool
    {
        try {
            new PaymentSavedMethod($token, PaymentMethodKind::Card);
        } catch (ProviderNonsense) {
            return false;
        }

        return true;
    }
}
