<?php

declare(strict_types=1);

namespace Tests\Support\Integrations;

use App\Contracts\Capabilities\CallProof;
use App\Contracts\Capabilities\IncomingCall;
use App\Contracts\Capabilities\PaymentAuthorizer;
use App\Contracts\Capabilities\PaymentCaptureRequest;
use App\Contracts\Capabilities\PaymentCharge;
use App\Contracts\Capabilities\PaymentChargeRequest;
use App\Contracts\Capabilities\PaymentCheckoutCompletion;
use App\Contracts\Capabilities\PaymentCheckoutHosts;
use App\Contracts\Capabilities\PaymentCheckoutOutcome;
use App\Contracts\Capabilities\PaymentCheckoutRequest;
use App\Contracts\Capabilities\PaymentCheckoutStart;
use App\Contracts\Capabilities\PaymentMethodAdopter;
use App\Contracts\Capabilities\PaymentMethodPage;
use App\Contracts\Capabilities\PaymentMethodReceiver;
use App\Contracts\Capabilities\PaymentOutsidePage;
use App\Contracts\Capabilities\PaymentOutsidePayment;
use App\Contracts\Capabilities\PaymentOutsideReporter;
use App\Contracts\Capabilities\PaymentPageRequest;
use App\Contracts\Capabilities\PaymentPeriodRequest;
use App\Contracts\Capabilities\PaymentPresentation;
use App\Contracts\Capabilities\PaymentProvider;
use App\Contracts\Capabilities\PaymentRefund;
use App\Contracts\Capabilities\PaymentRefundRequest;
use App\Contracts\Capabilities\PaymentReport;
use App\Contracts\Capabilities\PaymentReports;
use App\Contracts\Capabilities\PaymentSavedMethod;
use App\Contracts\Capabilities\PaymentSettlement;
use App\Contracts\Capabilities\PaymentSettlementPage;
use App\Contracts\Capabilities\PaymentSettlementReporter;
use App\Contracts\Capabilities\PaymentSubscriptionEnder;
use App\Contracts\Capabilities\ProcessedCall;
use App\Contracts\Capabilities\ProviderContext;
use App\Contracts\Capabilities\SelfTestOutcome;
use App\Contracts\Capabilities\WebhookReceiver;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\PaymentFailureReason;
use App\Enums\Integrations\PaymentMethodKind;
use App\Enums\Integrations\PaymentOutcome;
use App\Enums\Integrations\PaymentPresentationKind;
use App\Enums\Integrations\PaymentProviderAbility;
use App\Enums\Integrations\PaymentReportKind;
use App\Support\Memberships\Money;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Psr\Clock\ClockInterface;

/**
 * A working payment provider in memory (docs/design.md INT-5, section 8.2), over the company it is given
 * ({@see FakePaymentCompany}), which keeps what it did between hand-outs. It does what a payment company
 * that keeps the system's reference does: a charge or a refund asked again under a reference it holds is
 * answered as it stands and never taken twice, whatever key it comes with. The payer's entry chooses the
 * outcome (`testOutcome`) and, for a method it saves, how a later charge to it ends (`laterOutcome`, the
 * same unless given), which the method's token carries. It refuses what its company's abilities leave out, as a provider that does not
 * declare them does.
 *
 * It receives calls too: a call is genuine when it carries the HMAC-SHA-256 of its timestamp and body
 * under the setting `signingSecret`, made within five minutes of its arrival, in the headers of
 * {@see FakeWebhookReceiver}. Its JSON body names its own id (`id`), what it is about (`record`, the
 * charge's id at the company) and the charge's reference and outcome, and processing hands that report to
 * the core's {@see PaymentReports} each time, unchanged, for the core to take once.
 *
 * Told to by the {@see ProviderScript}, a call throws, answers nonsense or takes longer than its limit.
 */
final readonly class FakePaymentProvider implements PaymentAuthorizer, PaymentMethodAdopter, PaymentMethodReceiver, PaymentOutsideReporter, PaymentProvider, PaymentSettlementReporter, PaymentSubscriptionEnder, WebhookReceiver
{
    /** The setting that holds the secret its calls are signed with. */
    public const string SECRET_SETTING = 'signingSecret';

    /** How far from its arrival a signature may have been made, in seconds. */
    private const int TOLERANCE_SECONDS = 300;

    /**
     * @param  ProviderContext  $context  Its name and settings.
     * @param  FakePaymentCompany  $company  The company it works over.
     * @param  ProviderScript  $script  What the test says its calls do.
     * @param  PaymentReports  $reports  Where its incoming calls' reports go.
     * @param  ClockInterface  $clock  The time now.
     */
    public function __construct(
        private ProviderContext $context,
        private FakePaymentCompany $company,
        private ProviderScript $script,
        private PaymentReports $reports,
        private ClockInterface $clock,
    ) {}

    /**
     * The body of a call reporting a charge, as the company sends it.
     *
     * @param  string  $callId  The call's own id.
     * @param  PaymentCharge  $charge  The charge it reports.
     */
    public static function chargeCallBody(string $callId, PaymentCharge $charge): string
    {
        return json_encode([
            'id' => $callId,
            'record' => $charge->providerReference,
            'reference' => $charge->reference,
            'outcome' => FakePaymentCompany::wordFor($charge->outcome, $charge->failureReason),
            'amount' => $charge->amount->amount,
            'currency' => $charge->amount->currency,
            'at' => $charge->at->getTimestamp(),
        ], JSON_THROW_ON_ERROR);
    }

    /**
     * It passes once its signing secret is set.
     */
    #[\Override]
    public function selfTest(): SelfTestOutcome
    {
        $this->script->before($this->context->name, 'selfTest');

        return $this->context->settings->text(self::SECRET_SETTING) === null
            ? new SelfTestOutcome(false, 'No signing secret is set, so its calls cannot be proven.')
            : new SelfTestOutcome(true, 'The fake payment company is ready.');
    }

    /**
     * Begin a checkout: its own fields, or its own page for a payer sent away.
     *
     * @param  PaymentCheckoutRequest  $request  What it is for.
     */
    #[\Override]
    public function beginCheckout(PaymentCheckoutRequest $request): PaymentCheckoutStart|Refusal
    {
        if ($this->script->before($this->context->name, 'beginCheckout')) {
            return new PaymentCheckoutStart(PaymentPresentation::fields(['https://elsewhere.example/fields.js'], new PaymentCheckoutHosts(['elsewhere.example'])));
        }
        $this->company->checkouts[$request->reference] = $request;
        if ($this->company->presents === PaymentPresentationKind::Redirect) {
            if (! $request->givesReturn()) {
                return new Refusal(RefusalCode::Malformed, 'A payer sent away needs a way back.', 'The fake company sends the payer to its own page.');
            }

            return new PaymentCheckoutStart(PaymentPresentation::redirect('https://'.FakePaymentCompany::PAGE_HOST.'/checkout/'.$request->reference.'?state='.$request->state), 'fake-co-'.$request->reference);
        }

        return new PaymentCheckoutStart(PaymentPresentation::fields(
            ['https://'.FakePaymentCompany::FIELDS_HOST.'/v1/fields.js'],
            new PaymentCheckoutHosts([FakePaymentCompany::FIELDS_HOST], [FakePaymentCompany::FIELDS_HOST], [FakePaymentCompany::API_HOST]),
            ['checkout' => 'fake-co-'.$request->reference],
        ), 'fake-co-'.$request->reference);
    }

    /**
     * Complete a checkout with the outcome its entry chooses.
     *
     * @param  PaymentCheckoutCompletion  $completion  The checkout and the payer's entry.
     */
    #[\Override]
    public function completeCheckout(PaymentCheckoutCompletion $completion): PaymentCheckoutOutcome|Refusal
    {
        $this->script->before($this->context->name, 'completeCheckout');
        $given = $completion->entry['testOutcome'] ?? null;
        $word = is_string($given) ? $given : '';
        $chosen = FakePaymentCompany::outcomeOf($word);
        if ($chosen === null) {
            return new Refusal(RefusalCode::Malformed, 'The entry did not come from the payment fields.', 'The fake reads testOutcome from the entry.');
        }
        [$outcome, $reason] = $chosen;
        $saved = null;
        if ($completion->saveMethod && $outcome !== PaymentOutcome::Failed) {
            $later = $completion->entry['laterOutcome'] ?? null;
            $saved = $this->savedMethodFor(is_string($later) && FakePaymentCompany::outcomeOf($later) !== null ? $later : $word, $completion->reference);
        }
        if ($completion->amount->amount === 0) {
            return $saved === null ? new PaymentCheckoutOutcome(null, null, $reason ?? PaymentFailureReason::ProviderFault) : new PaymentCheckoutOutcome(null, $saved);
        }

        return new PaymentCheckoutOutcome($this->take($completion->reference, $completion->amount, $outcome, $reason, true), $saved);
    }

    /**
     * Charge a saved method, ending as the word its token was saved with chooses.
     *
     * @param  PaymentChargeRequest  $request  The charge.
     */
    #[\Override]
    public function chargeSavedMethod(PaymentChargeRequest $request): PaymentCharge|Refusal
    {
        if ($this->script->before($this->context->name, 'chargeSavedMethod')) {
            return new PaymentCharge('another-'.$request->reference, 'fake-ch-other', PaymentOutcome::Succeeded, null, $request->amount, $this->now());
        }
        if (! $this->company->has(PaymentProviderAbility::ChargesSavedMethod)) {
            return $this->refused(PaymentProviderAbility::ChargesSavedMethod->value);
        }
        $chosen = $this->methodOutcome($request->methodToken);
        if ($chosen === null) {
            return new Refusal(RefusalCode::NotFound, 'That method is not held here.', 'The fake holds no method with that token.');
        }

        return $this->take($request->reference, $request->amount, $chosen[0], $chosen[1], true);
    }

    /**
     * Give back all or part of a charge it holds, once for each reference.
     *
     * @param  PaymentRefundRequest  $request  The refund.
     */
    #[\Override]
    public function refund(PaymentRefundRequest $request): PaymentRefund|Refusal
    {
        $this->script->before($this->context->name, 'refund');
        if ($request->isPartial() && ! $this->company->has(PaymentProviderAbility::RefundsInPart)) {
            return $this->refused(PaymentProviderAbility::RefundsInPart->value);
        }
        if (isset($this->company->refunds[$request->reference])) {
            return $this->company->refunds[$request->reference];
        }
        $charge = $this->company->charges[$request->chargeReference] ?? null;
        if ($charge === null || $charge->providerReference !== $request->chargeProviderReference || $charge->outcome !== PaymentOutcome::Succeeded) {
            return new Refusal(RefusalCode::NotFound, 'That charge is not held here.', 'The fake holds no charge that succeeded under that reference and id.');
        }
        $this->company->givenBack[$request->reference] = ($this->company->givenBack[$request->reference] ?? 0) + 1;

        return $this->company->refunds[$request->reference] = new PaymentRefund($request->reference, 'fake-re-'.$request->reference, PaymentOutcome::Succeeded, null, $request->amount, $this->now());
    }

    /**
     * Forget a method's token; forgetting one it does not hold is done already.
     *
     * @param  string  $token  The token.
     */
    #[\Override]
    public function removeMethod(#[\SensitiveParameter] string $token): true
    {
        $this->script->before($this->context->name, 'removeMethod');
        unset($this->company->methods[$token]);

        return true;
    }

    /**
     * A charge by the system's own reference.
     *
     * @param  string  $reference  The reference.
     */
    #[\Override]
    public function readCharge(string $reference): ?PaymentCharge
    {
        if ($this->script->before($this->context->name, 'readCharge')) {
            return new PaymentCharge('another-'.$reference, null, PaymentOutcome::Pending, null, new Money(1, 'USD'), $this->now());
        }

        return $this->company->charges[$reference] ?? null;
    }

    /**
     * A page of the methods already in its account.
     *
     * @param  PaymentPageRequest  $request  Which page.
     */
    #[\Override]
    public function listSavedMethods(PaymentPageRequest $request): PaymentMethodPage|Refusal
    {
        if (! $this->company->has(PaymentProviderAbility::AdoptsSavedMethods)) {
            return $this->refused(PaymentProviderAbility::AdoptsSavedMethods->value);
        }
        $start = $request->cursor === null ? 0 : (int) $request->cursor;
        $page = array_slice($this->company->adoptable, $start, $request->limit);
        $next = $start + count($page);

        return new PaymentMethodPage($page, $next < count($this->company->adoptable) ? (string) $next : null);
    }

    /**
     * Hold an amount on a saved method.
     *
     * @param  PaymentChargeRequest  $request  The charge to hold.
     */
    #[\Override]
    public function authorize(PaymentChargeRequest $request): PaymentCharge|Refusal
    {
        $this->script->before($this->context->name, 'authorize');
        if (! $this->company->has(PaymentProviderAbility::AuthorizesWithoutCapture)) {
            return $this->refused(PaymentProviderAbility::AuthorizesWithoutCapture->value);
        }
        $chosen = $this->methodOutcome($request->methodToken);
        if ($chosen === null) {
            return new Refusal(RefusalCode::NotFound, 'That method is not held here.', 'The fake holds no method with that token.');
        }

        return $this->take($request->reference, $request->amount, $chosen[0], $chosen[1], false);
    }

    /**
     * Take what was held.
     *
     * @param  PaymentCaptureRequest  $request  What to take.
     */
    #[\Override]
    public function capture(PaymentCaptureRequest $request): PaymentCharge|Refusal
    {
        $this->script->before($this->context->name, 'capture');
        if (! $this->company->has(PaymentProviderAbility::AuthorizesWithoutCapture)) {
            return $this->refused(PaymentProviderAbility::AuthorizesWithoutCapture->value);
        }
        $held = $this->company->charges[$request->reference] ?? null;
        if ($held === null || $held->providerReference !== $request->providerReference || $held->outcome !== PaymentOutcome::Succeeded) {
            return new Refusal(RefusalCode::NotFound, 'That hold is not held here.', 'The fake holds no authorization under that reference and id.');
        }
        if (! $held->captured) {
            $this->company->charges[$request->reference] = new PaymentCharge($request->reference, $held->providerReference, PaymentOutcome::Succeeded, null, $request->amount, $this->now());
        }

        return $this->company->charges[$request->reference];
    }

    /**
     * Let a hold go.
     *
     * @param  string  $reference  The charge's reference.
     * @param  string  $providerReference  The hold's id.
     */
    #[\Override]
    public function release(string $reference, string $providerReference): true|Refusal
    {
        if (! $this->company->has(PaymentProviderAbility::AuthorizesWithoutCapture)) {
            return $this->refused(PaymentProviderAbility::AuthorizesWithoutCapture->value);
        }
        $held = $this->company->charges[$reference] ?? null;
        if ($held !== null && ! $held->captured && $held->providerReference === $providerReference) {
            unset($this->company->charges[$reference]);
        }

        return true;
    }

    /**
     * A method another company handed over.
     *
     * @param  string  $token  Its token here.
     */
    #[\Override]
    public function readHandedOverMethod(#[\SensitiveParameter] string $token): PaymentSavedMethod|Refusal|null
    {
        if (! $this->company->has(PaymentProviderAbility::ReceivesHandedOverMethods)) {
            return $this->refused(PaymentProviderAbility::ReceivesHandedOverMethods->value);
        }

        return $this->company->handedOver[$token] ?? null;
    }

    /**
     * The payouts paid out in a period, all on one page.
     *
     * @param  PaymentPeriodRequest  $request  The period.
     */
    #[\Override]
    public function readSettlements(PaymentPeriodRequest $request): PaymentSettlementPage|Refusal
    {
        if (! $this->company->has(PaymentProviderAbility::ReportsSettlements)) {
            return $this->refused(PaymentProviderAbility::ReportsSettlements->value);
        }

        return new PaymentSettlementPage(array_values(array_filter(
            $this->company->settlements,
            static fn (PaymentSettlement $settlement): bool => $settlement->paidOutAt >= $request->from && $settlement->paidOutAt < $request->until,
        )), null);
    }

    /**
     * The payments taken outside this system in a period, all on one page.
     *
     * @param  PaymentPeriodRequest  $request  The period.
     */
    #[\Override]
    public function readOutsidePayments(PaymentPeriodRequest $request): PaymentOutsidePage|Refusal
    {
        if (! $this->company->has(PaymentProviderAbility::ReportsOutsidePayments)) {
            return $this->refused(PaymentProviderAbility::ReportsOutsidePayments->value);
        }

        return new PaymentOutsidePage(array_values(array_filter(
            $this->company->outside,
            static fn (PaymentOutsidePayment $payment): bool => $payment->at >= $request->from && $payment->at < $request->until,
        )), null);
    }

    /**
     * End a subscription, once.
     *
     * @param  string  $subscriptionKey  The subscription.
     */
    #[\Override]
    public function endSubscription(string $subscriptionKey): true|Refusal
    {
        $this->script->before($this->context->name, 'endSubscription');
        if (! $this->company->has(PaymentProviderAbility::EndsSubscriptions)) {
            return $this->refused(PaymentProviderAbility::EndsSubscriptions->value);
        }
        if (! in_array($subscriptionKey, $this->company->endedSubscriptions, true)) {
            $this->company->endedSubscriptions[] = $subscriptionKey;
        }

        return true;
    }

    /**
     * Prove a call by its signature.
     *
     * @param  IncomingCall  $call  The call.
     */
    #[\Override]
    public function prove(IncomingCall $call): CallProof
    {
        $secret = $this->context->settings->text(self::SECRET_SETTING);
        $signature = $call->header(FakeWebhookReceiver::SIGNATURE);
        $timestamp = $call->header(FakeWebhookReceiver::TIMESTAMP);
        if ($secret === null || $signature === null || $timestamp === null || preg_match('/^\d+$/', $timestamp) !== 1
            || abs($call->receivedAt->getTimestamp() - (int) $timestamp) > self::TOLERANCE_SECONDS
            || ! hash_equals(hash_hmac('sha256', $timestamp.'.'.$call->body, $secret), $signature)) {
            return CallProof::refused('The signature or its timestamp is not valid.');
        }
        $data = self::data($call);
        $record = $data['record'] ?? null;
        $id = $data['id'] ?? null;

        return is_string($record) && $record !== '' ? CallProof::proven($record, null, is_string($id) && $id !== '' ? $id : null) : CallProof::refused('The call names no charge.');
    }

    /**
     * It never asks back.
     *
     * @param  IncomingCall  $call  The call as stored.
     */
    #[\Override]
    public function askBack(IncomingCall $call): CallProof
    {
        return CallProof::refused('This company signs its calls and is never asked back.');
    }

    /**
     * Hand what the call reports to the core, as it reports it.
     *
     * @param  IncomingCall  $call  The call as stored.
     */
    #[\Override]
    public function process(IncomingCall $call): ProcessedCall|Refusal
    {
        $data = self::data($call);
        $chosen = is_string($data['outcome'] ?? null) ? FakePaymentCompany::outcomeOf($data['outcome']) : null;
        $record = $data['record'] ?? null;
        if ($chosen === null || ! is_string($record) || ! is_int($data['at'] ?? null) || ! is_int($data['amount'] ?? null) || ! is_string($data['currency'] ?? null)) {
            return new ProcessedCall('The call reports nothing this system takes.');
        }
        $reference = $data['reference'] ?? null;
        $taken = $this->reports->record(new PaymentReport(
            PaymentReportKind::Charge,
            $record,
            new \DateTimeImmutable('@'.$data['at']),
            is_string($reference) ? $reference : null,
            null,
            $chosen[0],
            $chosen[1],
            new Money($data['amount'], $data['currency']),
        ));

        return $taken instanceof Refusal ? $taken : new ProcessedCall('Handed the charge\'s report over.');
    }

    /**
     * Take money, or hold it, once for each reference: a reference it holds is answered as it stands.
     *
     * @param  string  $reference  The system's own reference.
     * @param  Money  $amount  The amount.
     * @param  PaymentOutcome  $outcome  How it ends.
     * @param  ?PaymentFailureReason  $reason  Why, when it fails.
     * @param  bool  $capture  Whether the money is taken, as against held.
     */
    private function take(string $reference, Money $amount, PaymentOutcome $outcome, ?PaymentFailureReason $reason, bool $capture): PaymentCharge
    {
        if (isset($this->company->charges[$reference])) {
            return $this->company->charges[$reference];
        }
        if ($outcome !== PaymentOutcome::Failed) {
            $this->company->taken[$reference] = ($this->company->taken[$reference] ?? 0) + 1;
        }

        return $this->company->charges[$reference] = new PaymentCharge(
            $reference,
            $outcome === PaymentOutcome::Failed ? null : 'fake-ch-'.$reference,
            $outcome,
            $reason,
            $amount,
            $this->now(),
            $capture || $outcome === PaymentOutcome::Failed,
            $reason === null ? null : 'fake_'.$reason->value,
        );
    }

    /**
     * Save a method whose token carries the word that chose its checkout.
     *
     * @param  string  $word  The word.
     * @param  string  $reference  The checkout's reference, which makes the token its own.
     */
    private function savedMethodFor(string $word, string $reference): PaymentSavedMethod
    {
        $token = 'fake-pm-'.$word.'-'.hash('crc32b', $reference);

        return $this->company->methods[$token] ??= new PaymentSavedMethod($token, PaymentMethodKind::Card, 'Fake', '4242', 12, (int) CarbonImmutable::instance($this->now())->addYears(3)->format('Y'));
    }

    /**
     * The outcome a held method's token carries; null for a token it does not hold.
     *
     * @param  string  $token  The token.
     * @return ?array{0: PaymentOutcome, 1: ?PaymentFailureReason}
     */
    private function methodOutcome(#[\SensitiveParameter] string $token): ?array
    {
        if (! isset($this->company->methods[$token]) || preg_match('/^fake-pm-([A-Za-z]+)-/', $token, $match) !== 1) {
            return null;
        }

        return FakePaymentCompany::outcomeOf($match[1]);
    }

    /**
     * The refusal of a call its company's abilities leave out.
     *
     * @param  string  $ability  The ability it would need.
     */
    private function refused(string $ability): Refusal
    {
        return new Refusal(RefusalCode::Malformed, 'This payment company does not do that.', "The fake does not have {$ability}.");
    }

    /**
     * The time now.
     */
    private function now(): \DateTimeImmutable
    {
        return CarbonImmutable::instance($this->clock->now())->toDateTimeImmutable();
    }

    /**
     * The call's JSON body as an object.
     *
     * @param  IncomingCall  $call  The call.
     * @return array<array-key, mixed>
     */
    private static function data(IncomingCall $call): array
    {
        $data = json_decode($call->body, true);

        return is_array($data) ? $data : [];
    }
}
