<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

use App\Enums\Integrations\PaymentDisputeState;
use App\Enums\Integrations\PaymentFailureReason;
use App\Enums\Integrations\PaymentOutcome;
use App\Enums\Integrations\PaymentReportType;
use App\Support\Integrations\PaymentFields;
use App\Support\Memberships\Money;

/**
 * What a payment plugin's incoming call reports, in the system's own terms and never as the call's
 * body (docs/design.md INT-16, section 8.2): a charge, a refund, a dispute or a saved method, by the
 * payment company's own id and, where the call carries it, the system's own reference, so the core finds the
 * charge by either. A report is a prompt: where the plugin can be asked, the core reads the charge and
 * acts on what it reads; the outcome here is what the call said, for a plugin that cannot be asked. A
 * report can arrive before the charge it names is recorded here, and the core keeps it until it is. A
 * dispute says how it stands. A plugin hands its reports over in what processing a call answers
 * ({@see WebhookResult}), and the core takes them with the plugin's name.
 *
 * A report of a saved method names it by its token, so no dump, log or JSON of a report shows that.
 */
final readonly class PaymentReport implements \JsonSerializable
{
    /**
     * @param  PaymentReportType  $type  What it is about.
     * @param  string  $providerReference  The payment company's own id for what it is about: the charge, the
     *                                     refund, the dispute, or the saved method's token.
     * @param  \DateTimeImmutable  $at  When it happened, by the payment company's time, which orders one report against another.
     * @param  ?string  $referenceId  The system's own id for the charge or the refund, where the call carries it.
     * @param  ?string  $chargeProviderReference  For a refund or a dispute, the payment company's own id for its charge.
     * @param  ?PaymentOutcome  $outcome  Where a charge or a refund stands, as the call said; given for those two.
     * @param  ?PaymentFailureReason  $failureReason  Why it failed; given when it failed and only then.
     * @param  ?Money  $amount  The amount the call names: charged, given back, or disputed.
     * @param  ?SavedPaymentMethod  $method  The method as it now is; given for a method the payment company updated.
     * @param  ?PaymentDisputeState  $disputeStatus  Where a dispute stands; given for a dispute and only then.
     *
     * @throws PluginNonsense When it does not hold what its type needs, or a value is not of its shape.
     */
    public function __construct(
        public PaymentReportType $type,
        #[\SensitiveParameter] public string $providerReference,
        public \DateTimeImmutable $at,
        public ?string $referenceId = null,
        public ?string $chargeProviderReference = null,
        public ?PaymentOutcome $outcome = null,
        public ?PaymentFailureReason $failureReason = null,
        public ?Money $amount = null,
        public ?SavedPaymentMethod $method = null,
        public ?PaymentDisputeState $disputeStatus = null,
    ) {
        $aboutMethod = $type === PaymentReportType::MethodUpdated || $type === PaymentReportType::MethodRemoved;
        if ($aboutMethod ? ! SavedPaymentMethod::isToken($providerReference) : ! PaymentFields::isProviderRecordId($providerReference)) {
            throw new PluginNonsense('A report names what it is about by the payment company\'s own id, or a method by its token.');
        }
        if ($method !== null && $method->token !== $providerReference) {
            throw new PluginNonsense('A report of a method names it by its token.');
        }
        if (($referenceId !== null && ! PaymentFields::isReference($referenceId))
            || ($chargeProviderReference !== null && ! PaymentFields::isProviderRecordId($chargeProviderReference))) {
            throw new PluginNonsense('A report\'s ids are of their shapes.');
        }
        $movesMoney = $type === PaymentReportType::Charge || $type === PaymentReportType::Refund;
        if ($movesMoney !== ($outcome !== null) || (($outcome === PaymentOutcome::Failed) !== ($failureReason !== null))) {
            throw new PluginNonsense('A report of a charge or a refund says where it stands, with a reason when it failed, and no other report does.');
        }
        if (($type === PaymentReportType::Refund || $type === PaymentReportType::Dispute) && $chargeProviderReference === null) {
            throw new PluginNonsense('A report of a refund or a dispute names its charge.');
        }
        if (($type === PaymentReportType::MethodUpdated) !== ($method !== null)) {
            throw new PluginNonsense('A report of a method the payment company updated carries the method as it now is, and no other report does.');
        }
        if (($type === PaymentReportType::Dispute) !== ($disputeStatus !== null)) {
            throw new PluginNonsense('A report of a dispute says where it stands, opened, won or lost, and no other report does.');
        }
        if ($amount !== null && ! PaymentFields::isAmount($amount)) {
            throw new PluginNonsense('A report\'s amount is not below nothing.');
        }
    }

    /**
     * The report with a method's token hidden, for a dump.
     *
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return $this->jsonSerialize();
    }

    /**
     * The report as JSON and as the logger writes it: a method's token hidden, and every other value as it is.
     *
     * @return array<string, mixed>
     */
    #[\Override]
    public function jsonSerialize(): array
    {
        $aboutMethod = $this->type === PaymentReportType::MethodUpdated || $this->type === PaymentReportType::MethodRemoved;

        return [
            'type' => $this->type->value,
            'providerReference' => $aboutMethod ? '(hidden)' : $this->providerReference,
            'at' => $this->at->format(\DateTimeInterface::ATOM),
            'referenceId' => $this->referenceId,
            'chargeProviderReference' => $this->chargeProviderReference,
            'outcome' => $this->outcome?->value,
            'failureReason' => $this->failureReason?->value,
            'amount' => $this->amount?->amount,
            'currency' => $this->amount?->currency,
            'method' => $this->method?->jsonSerialize(),
            'disputeStatus' => $this->disputeStatus?->value,
        ];
    }
}
