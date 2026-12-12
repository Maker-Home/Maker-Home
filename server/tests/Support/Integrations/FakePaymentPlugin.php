<?php

declare(strict_types=1);

namespace Tests\Support\Integrations;

use App\Contracts\Capabilities\ExternalCharge;
use App\Contracts\Capabilities\ExternalCharges;
use App\Contracts\Capabilities\ExternalPayment;
use App\Contracts\Capabilities\ExternalPaymentPage;
use App\Contracts\Capabilities\ExternalPaymentReports;
use App\Contracts\Capabilities\IncomingWebhook;
use App\Contracts\Capabilities\PaymentAuthorization;
use App\Contracts\Capabilities\PaymentCaptureRequest;
use App\Contracts\Capabilities\PaymentCharge;
use App\Contracts\Capabilities\PaymentChargeRequest;
use App\Contracts\Capabilities\PaymentCheckout;
use App\Contracts\Capabilities\PaymentCheckoutCompletion;
use App\Contracts\Capabilities\PaymentCheckoutHosts;
use App\Contracts\Capabilities\PaymentCheckoutRequest;
use App\Contracts\Capabilities\PaymentCheckoutResult;
use App\Contracts\Capabilities\PaymentInterface;
use App\Contracts\Capabilities\PaymentMethodPage;
use App\Contracts\Capabilities\PaymentPageRequest;
use App\Contracts\Capabilities\PaymentPeriodRequest;
use App\Contracts\Capabilities\PaymentPresentation;
use App\Contracts\Capabilities\PaymentRefund;
use App\Contracts\Capabilities\PaymentRefundRequest;
use App\Contracts\Capabilities\PaymentReport;
use App\Contracts\Capabilities\PaymentSettlement;
use App\Contracts\Capabilities\PaymentSettlementPage;
use App\Contracts\Capabilities\PaymentSubscriptionPayment;
use App\Contracts\Capabilities\PaymentSubscriptionPaymentPage;
use App\Contracts\Capabilities\PaymentTransaction;
use App\Contracts\Capabilities\PaymentTransactionPage;
use App\Contracts\Capabilities\PluginContext;
use App\Contracts\Capabilities\PluginFact;
use App\Contracts\Capabilities\PluginFailure;
use App\Contracts\Capabilities\PluginProblem;
use App\Contracts\Capabilities\PluginStatus;
use App\Contracts\Capabilities\PluginTimedOut;
use App\Contracts\Capabilities\SavedMethodImport;
use App\Contracts\Capabilities\SavedMethodListing;
use App\Contracts\Capabilities\SavedPaymentMethod;
use App\Contracts\Capabilities\SelfTestOutcome;
use App\Contracts\Capabilities\SettlementReports;
use App\Contracts\Capabilities\SubscriptionCancellation;
use App\Contracts\Capabilities\SubscriptionPaymentReports;
use App\Contracts\Capabilities\SubscriptionReport;
use App\Contracts\Capabilities\TransactionReports;
use App\Contracts\Capabilities\WebhookReceiver;
use App\Contracts\Capabilities\WebhookResult;
use App\Contracts\Capabilities\WebhookVerification;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\PaymentAbility;
use App\Enums\Integrations\PaymentFailureReason;
use App\Enums\Integrations\PaymentMethodType;
use App\Enums\Integrations\PaymentOutcome;
use App\Enums\Integrations\PaymentPresentationType;
use App\Enums\Integrations\PaymentReportType;
use App\Enums\Integrations\SubscriptionReportType;
use App\Support\IncomingWebhooks\KeptFields;
use App\Support\Integrations\PaymentFields;
use App\Support\Memberships\Money;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Psr\Clock\ClockInterface;

/**
 * A working payment plugin in memory (docs/design.md INT-5, section 8.2), over the company it is given
 * ({@see FakePaymentGateway}), which keeps what it did between hand-outs. It does what a payment company
 * that keeps the system's reference does, and is held to the same contract as any plugin: a charge, a
 * hold or a refund asked again under a reference it holds is answered as it now stands and never made
 * twice, whatever key it comes with; a checkout completes only as it was begun, from its own entry; a
 * charge to a method it does not hold fails for good; a refund gives back no more than is left of its
 * charge; a hold is taken no more than it holds and once, and one let go is kept as let go. The payer's
 * entry chooses the outcome (`testOutcome`), how a later charge to a method it saves ends
 * (`laterOutcome`, the same unless given) and how a refund of its charge ends (`refundOutcome`,
 * succeeded unless given). It refuses what its company's abilities leave out, as a plugin that does not
 * declare them does.
 *
 * It receives calls too: a call is genuine when it carries the HMAC-SHA-256 of its timestamp and body
 * under the setting `signingSecret`, made within five minutes of its arrival, in the headers of
 * {@see FakeWebhookReceiver}. Its JSON body names its own id (`id`), what it is about (`record`, the
 * charge's id at the company) and the charge's reference, outcome, amount and time, and the card it was
 * taken with as a payment company sends it (its first six digits, its last four, a fingerprint, the
 * cardholder's name, a billing address and the result of its security code's check); processing answers
 * that report in what it answers, the same each time, for the core to take once. It sends two other types
 * of call as well, each naming its type (`type`): a refund that moved on ({@see refundCallBody()}), with
 * the card its charge was taken with, and a saved card it updated by itself ({@see methodCallBody()}),
 * with the card's display hints beside its holder's name, billing address and fingerprint. Of a call it
 * keeps the fields it reads and of a card only its brand, its last four and its expiry ({@see KEPT}), unless its company
 * says it keeps calls whole ({@see FakePaymentGateway::$keepsWhole}), which the suite must fail. Over a company
 * that signs nothing ({@see FakePaymentGateway::$signsCalls}), every call that names its charge is to be
 * asked back, and asking back proves it, named by its id, when the company sent a call under that id of
 * which that very body is what is kept, however long ago: such a company sends a call again until it is answered, and a repeat
 * is stopped by its id, not by its age. While its company is told its next asking back fails
 * ({@see FakePaymentGateway::$senderFails}), asking back answers that it cannot tell now.
 *
 * Told to by the {@see PluginScript}, a call throws, answers nonsense or takes longer than its limit;
 * told to by its company ({@see FakePaymentGateway::$answersWrong}), it answers wrongly in one way.
 */
final readonly class FakePaymentPlugin implements ExternalCharges, ExternalPaymentReports, PaymentAuthorization, PaymentInterface, PluginStatus, SavedMethodImport, SavedMethodListing, SettlementReports, SubscriptionCancellation, SubscriptionPaymentReports, TransactionReports, WebhookReceiver
{
    /** The setting that holds the secret its calls are signed with. */
    public const string SECRET_SETTING = 'signingSecret';

    /** How far from its arrival a signature may have been made, in seconds. */
    private const int TOLERANCE_SECONDS = 300;

    /** What it keeps of a call: the fields it reads, and of a card the display hints a saved method may carry. */
    public const array KEPT = ['id', 'type', 'record', 'charge', 'reference', 'outcome', 'amount', 'currency', 'at', 'card' => ['brand', 'lastFour'], 'method' => ['token', 'brand', 'lastFour', 'expMonth', 'expYear'], 'subscription' => ['type', 'payment', 'status', 'refund', 'intervalMonths', 'payerEmail']];

    /** The type a call names that reports a refund. */
    public const string REFUND_CALL = 'refund';

    /** The type a call names that reports a saved card it updated. */
    public const string METHOD_CALL = 'methodUpdated';

    /** The type a call names that reports a subscription the company runs itself. */
    public const string SUBSCRIPTION_CALL = 'subscription';

    /** The card a call carries, as the company sends it: what it keeps of it and what it must never keep. */
    public const array CARD = [
        'brand' => 'Visa',
        'lastFour' => '4242',
        'firstSix' => '424242',
        'fingerprint' => 'fingerprint-of-the-card',
        'cardholder' => 'Sample Cardholder',
        'billingAddress' => '1 Sample Street, Sampletown',
        'securityCode' => 'securityCodeMatched',
    ];

    /**
     * @param  PluginContext  $context  Its name and settings.
     * @param  FakePaymentGateway  $provider  The company it works over.
     * @param  PluginScript  $script  What the test says its calls do.
     * @param  ClockInterface  $clock  The time now.
     */
    public function __construct(
        private PluginContext $context,
        private FakePaymentGateway $provider,
        private PluginScript $script,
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
            'reference' => $charge->referenceId,
            'outcome' => FakePaymentGateway::wordFor($charge->outcome, $charge->failureReason),
            'amount' => $charge->amount->amount,
            'currency' => $charge->amount->currency,
            'at' => $charge->at->getTimestamp(),
            'card' => self::CARD,
        ], JSON_THROW_ON_ERROR);
    }

    /**
     * The body of a call reporting a refund of a charge that moved on, with the card the charge was
     * taken with, as the company sends it.
     *
     * @param  string  $callId  The call's own id.
     * @param  PaymentRefund  $refund  The refund it reports, which the company has given an id.
     * @param  string  $chargeProviderReference  The company's own id for the charge it gives back from.
     */
    public static function refundCallBody(string $callId, PaymentRefund $refund, string $chargeProviderReference): string
    {
        return json_encode([
            'id' => $callId,
            'type' => self::REFUND_CALL,
            'record' => $refund->providerReference,
            'charge' => $chargeProviderReference,
            'reference' => $refund->referenceId,
            'outcome' => FakePaymentGateway::wordFor($refund->outcome, $refund->failureReason),
            'amount' => $refund->amount->amount,
            'currency' => $refund->amount->currency,
            'at' => $refund->at->getTimestamp(),
            'card' => self::CARD,
        ], JSON_THROW_ON_ERROR);
    }

    /**
     * The body of a call reporting a saved card the company updated by itself, as the company sends it:
     * the card's new display hints beside its holder's name, its billing address and its fingerprint.
     *
     * @param  string  $callId  The call's own id.
     * @param  SavedPaymentMethod  $method  The method as it now is.
     * @param  \DateTimeImmutable  $at  When the company updated it.
     */
    public static function methodCallBody(string $callId, SavedPaymentMethod $method, \DateTimeImmutable $at): string
    {
        return json_encode([
            'id' => $callId,
            'type' => self::METHOD_CALL,
            'record' => $method->token,
            'at' => $at->getTimestamp(),
            'method' => [
                'token' => $method->token,
                'brand' => $method->brand,
                'lastFour' => $method->lastFour,
                'expMonth' => $method->expiryMonth,
                'expYear' => $method->expiryYear,
                'cardholder' => self::CARD['cardholder'],
                'billingAddress' => self::CARD['billingAddress'],
                'fingerprint' => self::CARD['fingerprint'],
            ],
        ], JSON_THROW_ON_ERROR);
    }

    /**
     * The body of a call reporting a subscription the company runs itself, as the company sends it: the
     * subscription by its id, what happened and when, the payment, its status and the refund it names, the
     * amount and interval, and the payer's email address.
     *
     * @param  string  $callId  The call's own id.
     * @param  SubscriptionReport  $report  What it reports.
     */
    public static function subscriptionCallBody(string $callId, SubscriptionReport $report): string
    {
        return json_encode([
            'id' => $callId,
            'type' => self::SUBSCRIPTION_CALL,
            'record' => $report->subscriptionKey,
            'amount' => $report->amount?->amount,
            'currency' => $report->amount?->currency,
            'at' => $report->at->getTimestamp(),
            'subscription' => [
                'type' => $report->type->value,
                'payment' => $report->paymentReference,
                'status' => $report->providerStatus,
                'refund' => $report->refundReference,
                'intervalMonths' => $report->intervalMonths,
                'payerEmail' => $report->payerAddress,
            ],
        ], JSON_THROW_ON_ERROR);
    }

    /**
     * The details of the card a call carries, as the call writes them, which what is kept of it never
     * holds: its first six digits, its fingerprint, the cardholder's name, the billing address and the
     * result of its security code's check.
     *
     * @return list<string>
     */
    public static function neverKept(): array
    {
        return ['"'.self::CARD['firstSix'].'"', self::CARD['fingerprint'], self::CARD['cardholder'], self::CARD['billingAddress'], self::CARD['securityCode']];
    }

    /**
     * What is kept of a call's body: the fields it reads.
     *
     * @param  string  $body  The body as it arrived.
     *
     * @throws \JsonException When what is kept cannot be written, which a value read from JSON always can.
     */
    public static function keptOf(string $body): string
    {
        return KeptFields::ofJson($body, self::KEPT);
    }

    /**
     * The id it gives a checkout begun under a reference, which its entry names.
     *
     * @param  string  $reference  The checkout's reference.
     */
    public static function checkoutId(string $reference): string
    {
        return 'fake-co-'.$reference;
    }

    /**
     * It passes once its signing secret is set.
     */
    #[\Override]
    public function selfTest(): SelfTestOutcome
    {
        $this->script->before($this->context->name, 'selfTest');
        if (($this->provider->answersWrong['selfTest'] ?? null) === 'throwsWords') {
            throw new PluginFailure('The company says card 4111 1111 1111 1111 is on file.');
        }

        return $this->context->settings->text(self::SECRET_SETTING) === null
            ? new SelfTestOutcome(false, 'No signing secret is set, so its calls cannot be proven.')
            : new SelfTestOutcome(true, 'The fake payment company is ready.');
    }

    /**
     * Begin a checkout: its own fields, or its own page for a payer sent away. Either way the payer's
     * entry names the checkout by its id here.
     *
     * @param  PaymentCheckoutRequest  $request  What it is for.
     */
    #[\Override]
    public function createCheckout(PaymentCheckoutRequest $request): PaymentCheckout|Refusal
    {
        if ($this->script->before($this->context->name, 'createCheckout')) {
            return new PaymentCheckout(PaymentPresentation::fields(['https://elsewhere.example/fields.js'], new PaymentCheckoutHosts(['elsewhere.example'])));
        }
        if (($this->provider->answersWrong['createCheckout'] ?? null) === 'emptyRefusal') {
            return new Refusal(RefusalCode::InvalidArgument, 'That checkout cannot be begun.', '');
        }
        $id = self::checkoutId($request->referenceId);
        $this->provider->checkouts[$request->referenceId] = $request;
        if ($this->provider->presents === PaymentPresentationType::Redirect) {
            if (! $request->givesReturn()) {
                return new Refusal(RefusalCode::InvalidArgument, 'A payer sent away needs a way back.', 'The fake company sends the payer to its own page.');
            }

            return new PaymentCheckout(PaymentPresentation::redirect('https://'.FakePaymentGateway::PAGE_HOST.'/checkout/'.$id.'?state='.$request->state), $id, $this->provider->checkoutsExpireAt);
        }

        return new PaymentCheckout(PaymentPresentation::fields(
            ['https://'.FakePaymentGateway::FIELDS_HOST.'/v1/fields.js'],
            new PaymentCheckoutHosts([FakePaymentGateway::FIELDS_HOST], [FakePaymentGateway::FIELDS_HOST], [FakePaymentGateway::API_HOST]),
            ['checkout' => $id],
            [],
            $this->provider->nonceAttribute,
        ), $id, $this->provider->checkoutsExpireAt);
    }

    /**
     * Complete a checkout it began, as it was begun, from its own entry, with the outcome the entry chooses.
     *
     * @param  PaymentCheckoutCompletion  $completion  The checkout and the payer's entry.
     */
    #[\Override]
    public function completeCheckout(PaymentCheckoutCompletion $completion): PaymentCheckoutResult|Refusal
    {
        $this->script->before($this->context->name, 'completeCheckout');
        $begun = $this->provider->checkouts[$completion->referenceId] ?? null;
        $id = self::checkoutId($completion->referenceId);
        if ($begun === null || ! PaymentFields::same($begun->amount, $completion->amount) || $begun->saveMethod !== $completion->saveMethod
            || $completion->providerReference !== $id || ($completion->entry['checkout'] ?? null) !== $id) {
            return new Refusal(RefusalCode::InvalidArgument, 'That entry is not for this checkout.', 'The fake completes only a checkout it began, as it was begun, from that checkout\'s own entry.');
        }
        $kept = $this->provider->completed[$completion->referenceId] ?? null;
        if ($kept !== null) {
            $method = $kept->savedMethod;
            if (($this->provider->answersWrong['completeCheckout'] ?? null) === 'savesAgain' && $method !== null && ! isset($this->provider->methods[$method->token])) {
                $method = $this->savedMethodFor(PaymentOutcome::Succeeded->value, $completion->referenceId.'-again', PaymentOutcome::Succeeded->value);
            }

            return new PaymentCheckoutResult($kept->charge === null ? null : $this->provider->charges[$completion->referenceId] ?? $kept->charge, $method, $kept->failureReason);
        }
        $given = $completion->entry['testOutcome'] ?? null;
        $word = is_string($given) ? $given : '';
        $chosen = FakePaymentGateway::outcomeOf($word);
        if ($chosen === null) {
            return new Refusal(RefusalCode::InvalidArgument, 'The entry did not come from the payment fields.', 'The fake reads testOutcome from the entry.');
        }
        [$outcome, $reason] = $chosen;
        $refunds = $completion->entry['refundOutcome'] ?? null;
        $refundWord = is_string($refunds) && FakePaymentGateway::outcomeOf($refunds) !== null ? $refunds : PaymentOutcome::Succeeded->value;
        $saved = null;
        if (($completion->saveMethod || ($this->provider->answersWrong['completeCheckout'] ?? null) === 'method') && $outcome !== PaymentOutcome::Failed) {
            $later = $completion->entry['laterOutcome'] ?? null;
            $saved = $this->savedMethodFor(is_string($later) && FakePaymentGateway::outcomeOf($later) !== null ? $later : $word, $completion->referenceId, $refundWord);
        }
        if ($completion->amount->amount === 0) {
            return $this->completed($completion->referenceId, $saved === null ? new PaymentCheckoutResult(null, null, $reason ?? PaymentFailureReason::CompanyFault) : new PaymentCheckoutResult(null, $saved));
        }
        $this->provider->refundsEnd[$completion->referenceId] ??= $refundWord;
        $held = ($this->provider->answersWrong['completeCheckout'] ?? null) === 'held';

        return $this->completed($completion->referenceId, new PaymentCheckoutResult($this->take($completion->referenceId, $this->amountFor('completeCheckout', $completion->amount), $outcome, $reason, ! $held), $saved));
    }

    /**
     * Charge a saved method, ending as the word its token was saved with chooses; a method it does not
     * hold fails for good.
     *
     * @param  PaymentChargeRequest  $request  The charge.
     */
    #[\Override]
    public function chargePaymentMethod(PaymentChargeRequest $request): PaymentCharge|Refusal
    {
        $this->provider->recurring[$request->referenceId] = $request->recurring;
        if ($this->script->before($this->context->name, 'chargePaymentMethod')) {
            return new PaymentCharge('another-'.$request->referenceId, 'fake-ch-other', PaymentOutcome::Succeeded, null, $request->amount, $this->now());
        }
        if (! $this->provider->has(PaymentAbility::ChargesPaymentMethods)) {
            return $this->refused(PaymentAbility::ChargesPaymentMethods->value);
        }
        if (($this->provider->answersWrong['chargePaymentMethod'] ?? null) === 'refusal') {
            return new Refusal(RefusalCode::InvalidArgument, 'Card 4111 1111 1111 1111 was declined.', 'The company\'s own words.');
        }
        if (($this->provider->answersWrong['chargePaymentMethod'] ?? null) === 'throwsWords') {
            throw new PluginFailure('The company says card 4111 1111 1111 1111 was declined.');
        }
        if (($this->provider->answersWrong['chargePaymentMethod'] ?? null) === 'emptyRefusal') {
            return new Refusal(RefusalCode::Unavailable, 'The company is busy.', '');
        }
        if (($this->provider->answersWrong['chargePaymentMethod'] ?? null) === 'swallowsDatabaseError') {
            try {
                DB::statement('select * from a_table_there_is_not');
            } catch (QueryException) {
                // A careless plugin keeps going, and the transaction it was called in can do no more.
            }
        }
        [$outcome, $reason] = $this->methodOutcome($request->methodToken) ?? [PaymentOutcome::Failed, PaymentFailureReason::NeverWorks];
        $this->provider->refundsEnd[$request->referenceId] ??= $this->provider->methodRefundsEnd[$request->methodToken] ?? PaymentOutcome::Succeeded->value;

        $charge = $this->take($request->referenceId, $this->amountFor('chargePaymentMethod', $request->amount), $outcome, $reason, true);
        $this->answerLost('chargePaymentMethod');

        return $charge;
    }

    /**
     * Give back all or part of a charge it took, once for each reference, and never more than is left of
     * it; the refund ends as its charge's entry chose. A charge made before the system is found by the
     * company's own id alone, where it declares it refunds one.
     *
     * @param  PaymentRefundRequest  $request  The refund.
     */
    #[\Override]
    public function refund(PaymentRefundRequest $request): PaymentRefund|Refusal
    {
        $this->script->before($this->context->name, 'refund');
        if ($request->isPartial() && ! $this->provider->has(PaymentAbility::RefundsInPart)) {
            return $this->refused(PaymentAbility::RefundsInPart->value);
        }
        if (isset($this->provider->refunds[$request->referenceId])) {
            return $this->provider->refunds[$request->referenceId];
        }
        $finds = $this->provider->answersWrong['refund'] ?? null;
        if ($request->externalCharge) {
            // A charge made before the system is found by the company's own id alone, and only where the company
            // made it so; it is given back only while it was taken, is not voided, and took exactly what the
            // refund says it charged.
            $elsewhere = $this->provider->has(PaymentAbility::RefundsExternalCharges) ? $this->provider->madeElsewhere[$request->chargeProviderReference] ?? null : null;
            $charge = $elsewhere === null ? null : $this->provider->charges[$elsewhere];
            if ($charge !== null && (isset($this->provider->voidedElsewhere[$request->chargeProviderReference]) || ! PaymentFields::same($charge->amount, $request->charged))) {
                $charge = null;
            }
        } else {
            $charge = $finds === 'byCompanyIdAlone' ? $this->provider->findChargeByProviderReference($request->chargeProviderReference) : $this->provider->charges[$request->chargeReferenceId] ?? null;
        }
        if ($charge === null || ($finds !== 'byReferenceAlone' && $charge->providerReference !== $request->chargeProviderReference) || $charge->outcome !== PaymentOutcome::Succeeded || ! $charge->captured) {
            return new Refusal(RefusalCode::NotFound, 'That charge is not held here.', 'The fake holds no charge it took under that reference and id.');
        }
        $amount = $this->amountFor('refund', $request->amount);
        $left = $this->provider->leftOf($charge->referenceId);
        $this->provider->refundOf[$request->referenceId] = $charge->referenceId;
        if ($request->amount->amount > $left) {
            return $this->provider->refunds[$request->referenceId] = new PaymentRefund($request->referenceId, null, PaymentOutcome::Failed, PaymentFailureReason::NeverWorks, $amount, $this->now());
        }
        [$outcome, $reason] = FakePaymentGateway::outcomeOf($this->provider->refundsEnd[$charge->referenceId] ?? PaymentOutcome::Succeeded->value) ?? [PaymentOutcome::Succeeded, null];
        if ($outcome !== PaymentOutcome::Failed) {
            $this->provider->givenBack[$request->referenceId] = ($this->provider->givenBack[$request->referenceId] ?? 0) + 1;
        }

        $this->provider->refunds[$request->referenceId] = new PaymentRefund($request->referenceId, $outcome === PaymentOutcome::Failed ? null : 'fake-re-'.$request->referenceId, $outcome, $reason, $amount, $this->now());
        $this->answerLost('refund');

        return $this->provider->refunds[$request->referenceId];
    }

    /**
     * Forget a method's token; forgetting one it does not hold is done already. Refused, for good, where the
     * script says to refuse it.
     *
     * @param  string  $token  The token.
     */
    #[\Override]
    public function deletePaymentMethod(#[\SensitiveParameter] string $token): true|Refusal
    {
        $this->script->before($this->context->name, 'deletePaymentMethod');
        if ($this->script->refuses($this->context->name, 'deletePaymentMethod')) {
            return new Refusal(RefusalCode::InvalidArgument, 'The company will not remove that.', 'The fake was told to refuse the removal.');
        }
        unset($this->provider->methods[$token]);

        return true;
    }

    /**
     * A charge by the system's own reference; a refusal with code `unavailable` where its company is told
     * to answer one (`answersWrong['getCharge'] = 'unavailable'`).
     *
     * @param  string  $referenceId  The reference.
     */
    #[\Override]
    public function getCharge(string $referenceId): PaymentCharge|Refusal|null
    {
        if ($this->script->before($this->context->name, 'getCharge')) {
            return new PaymentCharge('another-'.$referenceId, null, PaymentOutcome::Pending, null, new Money(1, 'USD'), $this->now());
        }
        if (($this->provider->answersWrong['getCharge'] ?? null) === 'unavailable') {
            return new Refusal(RefusalCode::Unavailable, 'The company cannot be asked now.', 'The fake was told to answer that it cannot be read now.');
        }

        return $this->provider->charges[$referenceId] ?? null;
    }

    /**
     * A charge by the company's own id: one it made before the system, which carries none of the system's
     * ids, or one the system made through it, which does; null for none. A refusal with code `unavailable`
     * where its company is told to answer one (`answersWrong['getExternalCharge'] = 'unavailable'`).
     *
     * @param  string  $providerReference  The company's own id.
     */
    #[\Override]
    public function getExternalCharge(string $providerReference): ExternalCharge|Refusal|null
    {
        $this->script->before($this->context->name, 'getExternalCharge');
        if (isset($this->provider->whileAsked['getExternalCharge'])) {
            ($this->provider->whileAsked['getExternalCharge'])();
        }
        if (($this->provider->answersWrong['getExternalCharge'] ?? null) === 'unavailable') {
            return new Refusal(RefusalCode::Unavailable, 'The company cannot be asked now.', 'The fake was told to answer that it cannot be read now.');
        }
        $elsewhere = $this->provider->madeElsewhere[$providerReference] ?? null;
        $charge = $elsewhere === null ? $this->provider->findChargeByProviderReference($providerReference) : $this->provider->charges[$elsewhere];
        if ($charge === null) {
            return null;
        }

        return new ExternalCharge(
            $providerReference,
            $charge->amount,
            $charge->outcome,
            isset($this->provider->voidedElsewhere[$providerReference]),
            $charge->at,
            $elsewhere === null ? self::CARD['lastFour'] : $this->provider->madeElsewhereCards[$providerReference] ?? null,
            $elsewhere === null,
        );
    }

    /**
     * A page of the methods already in its account.
     *
     * @param  PaymentPageRequest  $request  Which page.
     */
    #[\Override]
    public function listSavedMethods(PaymentPageRequest $request): PaymentMethodPage|Refusal
    {
        $this->script->before($this->context->name, 'listSavedMethods');
        if (! $this->provider->has(PaymentAbility::ListsSavedMethods)) {
            return $this->refused(PaymentAbility::ListsSavedMethods->value);
        }
        $start = $request->cursor === null ? 0 : (int) $request->cursor;
        $page = array_slice($this->provider->adoptable, $start, $request->limit);
        $next = $start + count($page);

        return new PaymentMethodPage($page, $next < count($this->provider->adoptable) ? (string) $next : null);
    }

    /**
     * Hold an amount on a saved method; a method it does not hold fails for good.
     *
     * @param  PaymentChargeRequest  $request  The charge to hold.
     */
    #[\Override]
    public function authorize(PaymentChargeRequest $request): PaymentCharge|Refusal
    {
        $this->script->before($this->context->name, 'authorize');
        if (! $this->provider->has(PaymentAbility::AuthorizesWithoutCapture)) {
            return $this->refused(PaymentAbility::AuthorizesWithoutCapture->value);
        }
        [$outcome, $reason] = $this->methodOutcome($request->methodToken) ?? [PaymentOutcome::Failed, PaymentFailureReason::NeverWorks];
        $this->provider->refundsEnd[$request->referenceId] ??= $this->provider->methodRefundsEnd[$request->methodToken] ?? PaymentOutcome::Succeeded->value;

        return $this->take($request->referenceId, $this->amountFor('authorize', $request->amount), $outcome, $reason, false);
    }

    /**
     * Take what it holds, or less, once; never more than it holds, and never a hold let go.
     *
     * @param  PaymentCaptureRequest  $request  What to take.
     */
    #[\Override]
    public function capture(PaymentCaptureRequest $request): PaymentCharge|Refusal
    {
        $this->script->before($this->context->name, 'capture');
        if (! $this->provider->has(PaymentAbility::AuthorizesWithoutCapture)) {
            return $this->refused(PaymentAbility::AuthorizesWithoutCapture->value);
        }
        $held = $this->provider->charges[$request->referenceId] ?? null;
        if ($held === null || $held->providerReference !== $request->providerReference || $held->outcome !== PaymentOutcome::Succeeded) {
            return new Refusal(RefusalCode::NotFound, 'That hold is not held here.', 'The fake holds no authorization under that reference and id.');
        }
        if ($held->captured) {
            return $held;
        }
        if ($held->voided || $request->amount->currency !== $held->amount->currency || $request->amount->amount > $held->amount->amount) {
            return new Refusal(RefusalCode::InvalidArgument, 'That hold cannot be taken so.', 'The fake takes no hold it let go, and no more than it holds, in its currency.');
        }
        $this->provider->captured[$request->referenceId] = ($this->provider->captured[$request->referenceId] ?? 0) + 1;

        return $this->provider->charges[$request->referenceId] = new PaymentCharge($request->referenceId, $held->providerReference, PaymentOutcome::Succeeded, null, $this->amountFor('capture', $request->amount), $this->now());
    }

    /**
     * Let a hold go, keeping it as let go; a hold it took is never let go.
     *
     * @param  string  $referenceId  The charge's reference.
     * @param  string  $providerReference  The hold's id.
     */
    #[\Override]
    public function void(string $referenceId, string $providerReference): true|Refusal
    {
        $this->script->before($this->context->name, 'void');
        if (! $this->provider->has(PaymentAbility::AuthorizesWithoutCapture)) {
            return $this->refused(PaymentAbility::AuthorizesWithoutCapture->value);
        }
        $held = $this->provider->charges[$referenceId] ?? null;
        if ($held === null || $held->providerReference !== $providerReference || $held->outcome !== PaymentOutcome::Succeeded) {
            return new Refusal(RefusalCode::NotFound, 'That hold is not held here.', 'The fake holds no authorization under that reference and id.');
        }
        if ($held->captured) {
            return new Refusal(RefusalCode::InvalidArgument, 'That hold was taken, and is not let go.', 'The fake took this hold; a refund gives it back.');
        }
        $this->provider->charges[$referenceId] = new PaymentCharge($referenceId, $held->providerReference, PaymentOutcome::Succeeded, null, $held->amount, $held->voided ? $held->at : $this->now(), false, null, true);

        return true;
    }

    /**
     * A method another company handed over.
     *
     * @param  string  $token  Its token here.
     */
    #[\Override]
    public function getImportedMethod(#[\SensitiveParameter] string $token): SavedPaymentMethod|Refusal|null
    {
        $this->script->before($this->context->name, 'getImportedMethod');
        if (! $this->provider->has(PaymentAbility::ImportsSavedMethods)) {
            return $this->refused(PaymentAbility::ImportsSavedMethods->value);
        }

        return $this->provider->handedOver[$token] ?? null;
    }

    /**
     * The payouts paid out in a period, in its company's order, a page of the limit asked at a time. A
     * refusal with code `unavailable` where its company is told to answer one
     * (`answersWrong['listSettlements'] = 'unavailable'`), as a company does for a payout still on its way,
     * or for every page but the first (`'unavailableAfterFirstPage'`), as one does that no longer takes a
     * cursor; with code `invalidArgument` for a cursor it did not give.
     *
     * @param  PaymentPeriodRequest  $request  The period and the page.
     */
    #[\Override]
    public function listSettlements(PaymentPeriodRequest $request): PaymentSettlementPage|Refusal
    {
        $this->script->before($this->context->name, 'listSettlements');
        if (! $this->provider->has(PaymentAbility::ReportsSettlements)) {
            return $this->refused(PaymentAbility::ReportsSettlements->value);
        }
        $wrong = $this->provider->answersWrong['listSettlements'] ?? null;
        if ($wrong === 'unavailable' || ($wrong === 'unavailableAfterFirstPage' && $request->page->cursor !== null)) {
            return new Refusal(RefusalCode::Unavailable, 'A payout of the period is still on its way.', 'The fake was told to answer that it cannot be read now.');
        }
        $offset = 0;
        if ($request->page->cursor !== null) {
            if (preg_match('/^payouts-from-(\d+)\z/', $request->page->cursor, $found) !== 1) {
                return new Refusal(RefusalCode::InvalidArgument, 'This page of payouts was not asked for here.', 'The fake did not give that cursor.');
            }
            $offset = (int) $found[1];
        }
        $inPeriod = array_values(array_filter(
            $this->provider->settlements,
            static fn (PaymentSettlement $settlement): bool => $settlement->paidOutAt >= $request->from && $settlement->paidOutAt < $request->until,
        ));
        $next = $offset + $request->page->limit;

        return new PaymentSettlementPage(array_slice($inPeriod, $offset, $request->page->limit), $next < count($inPeriod) ? 'payouts-from-'.$next : null);
    }

    /**
     * The payments taken outside this system in a period, all on one page: those taken in it, and those
     * taken before it that changed in it, each as the company holds it now; a refusal where the script
     * says so.
     *
     * @param  PaymentPeriodRequest  $request  The period.
     */
    #[\Override]
    public function listExternalPayments(PaymentPeriodRequest $request): ExternalPaymentPage|Refusal
    {
        $this->script->before($this->context->name, 'listExternalPayments');
        if (! $this->provider->has(PaymentAbility::ReportsExternalPayments)) {
            return $this->refused(PaymentAbility::ReportsExternalPayments->value);
        }
        if ($this->script->refuses($this->context->name, 'listExternalPayments')) {
            return new Refusal(RefusalCode::InvalidArgument, 'The company will not report its sales now.', 'The fake was told to refuse reading the payments taken outside.');
        }

        return new ExternalPaymentPage(array_values(array_filter(
            $this->provider->externalPayments,
            static fn (ExternalPayment $payment): bool => ($payment->at >= $request->from && $payment->at < $request->until)
                || ($payment->changedAt !== null && $payment->at < $request->from && $payment->changedAt >= $request->from && $payment->changedAt < $request->until),
        )), null);
    }

    /**
     * The charges and refunds its company made in a period, in its company's order, a page of the limit
     * asked at a time. A refusal with code `unavailable` or `settingsNeeded` where its company is told to
     * answer one (`answersWrong['listTransactions']`), or where the script says so; with code `invalidArgument`
     * for a cursor it did not give. Told `repeatsAcrossPages`, each page after the first begins with the
     * last transaction of the page before, as a company whose list moved under its pages does; told
     * `includesEnd`, a period also lists what was made at its end, as a company whose dates take in both
     * ends does.
     *
     * @param  PaymentPeriodRequest  $request  The period and the page.
     */
    #[\Override]
    public function listTransactions(PaymentPeriodRequest $request): PaymentTransactionPage|Refusal
    {
        $this->script->before($this->context->name, 'listTransactions');
        if (! $this->provider->has(PaymentAbility::ReportsTransactions)) {
            return $this->refused(PaymentAbility::ReportsTransactions->value);
        }
        if ($this->script->refuses($this->context->name, 'listTransactions')) {
            return new Refusal(RefusalCode::InvalidArgument, 'The company will not list its transactions now.', 'The fake was told to refuse reading its transactions.');
        }
        $wrong = $this->provider->answersWrong['listTransactions'] ?? null;
        if ($wrong === 'unavailable') {
            return new Refusal(RefusalCode::Unavailable, 'The period is read once its payments have settled.', 'The fake was told to answer that it cannot be read now.');
        }
        if ($wrong === 'settingsNeeded') {
            return new Refusal(RefusalCode::SettingsNeeded, 'Enter the account\'s secret key in the plugin\'s settings.', 'The fake was told to answer that an admin must act.');
        }
        $offset = 0;
        if ($request->page->cursor !== null) {
            if (preg_match('/^transactions-from-(\d+)\z/', $request->page->cursor, $found) !== 1) {
                return new Refusal(RefusalCode::InvalidArgument, 'This page of transactions was not asked for here.', 'The fake did not give that cursor.');
            }
            $offset = (int) $found[1];
        }
        $inPeriod = array_values(array_filter(
            $this->provider->transactions,
            static fn (PaymentTransaction $transaction): bool => $transaction->at >= $request->from && ($transaction->at < $request->until || ($wrong === 'includesEnd' && $transaction->at->format('U.u') === $request->until->format('U.u'))),
        ));
        $start = $wrong === 'repeatsAcrossPages' && $offset > 0 ? $offset - 1 : $offset;
        $next = $start + $request->page->limit;

        return new PaymentTransactionPage(array_slice($inPeriod, $start, $request->page->limit), $next < count($inPeriod) ? 'transactions-from-'.$next : null);
    }

    /**
     * The payments its company took in a period for the subscriptions it runs itself, in its company's
     * order, a page of the limit asked at a time, each request kept as it was asked. A refusal with code
     * `unavailable` or `settingsNeeded` where its company is told to answer one
     * (`answersWrong['listSubscriptionPayments']`), or with code `invalidArgument` where the script says so or for
     * a cursor it did not give. Told `onePerPage`, a page holds one payment whatever its limit; told
     * `neverEnds`, every page gives a cursor to another, as a company whose list never ends does.
     *
     * @param  PaymentPeriodRequest  $request  The period and the page.
     */
    #[\Override]
    public function listSubscriptionPayments(PaymentPeriodRequest $request): PaymentSubscriptionPaymentPage|Refusal
    {
        $this->provider->subscriptionPaymentsAsked[] = $request;
        $this->script->before($this->context->name, 'listSubscriptionPayments');
        if (isset($this->provider->whileAsked['listSubscriptionPayments'])) {
            ($this->provider->whileAsked['listSubscriptionPayments'])();
        }
        if (! $this->provider->has(PaymentAbility::ReadsSubscriptionPayments)) {
            return $this->refused(PaymentAbility::ReadsSubscriptionPayments->value);
        }
        if ($this->script->refuses($this->context->name, 'listSubscriptionPayments')) {
            return new Refusal(RefusalCode::InvalidArgument, 'The company will not list its subscriptions\' payments now.', 'The fake was told to refuse reading the subscriptions\' payments.');
        }
        $wrong = $this->provider->answersWrong['listSubscriptionPayments'] ?? null;
        if ($wrong === 'unavailable') {
            return new Refusal(RefusalCode::Unavailable, 'The company cannot list its subscriptions\' payments now. Try again later.', 'The fake was told to answer that it cannot be read now.');
        }
        if ($wrong === 'settingsNeeded') {
            return new Refusal(RefusalCode::SettingsNeeded, 'Let the plugin search the account\'s transactions in the company\'s settings.', 'The fake was told to answer that an admin must act.');
        }
        $offset = 0;
        if ($request->page->cursor !== null) {
            if (preg_match('/^subscription-payments-from-(\d+)\z/', $request->page->cursor, $found) !== 1) {
                return new Refusal(RefusalCode::InvalidArgument, 'This page of subscription payments was not asked for here.', 'The fake did not give that cursor.');
            }
            $offset = (int) $found[1];
        }
        $inPeriod = array_values(array_filter(
            $this->provider->subscriptionPayments,
            static fn (PaymentSubscriptionPayment $payment): bool => $payment->at >= $request->from && $payment->at < $request->until,
        ));
        $limit = $wrong === 'onePerPage' ? 1 : $request->page->limit;
        $next = $offset + $limit;

        return new PaymentSubscriptionPaymentPage(array_slice($inPeriod, $offset, $limit), $next < count($inPeriod) || $wrong === 'neverEnds' ? 'subscription-payments-from-'.$next : null);
    }

    /**
     * End a subscription it runs, once; ending one it ended answers the same.
     *
     * @param  string  $subscriptionKey  The subscription.
     */
    #[\Override]
    public function cancelSubscription(string $subscriptionKey): true|Refusal
    {
        $this->script->before($this->context->name, 'cancelSubscription');
        if (! $this->provider->has(PaymentAbility::CancelsSubscriptions)) {
            return $this->refused(PaymentAbility::CancelsSubscriptions->value);
        }
        if (in_array($subscriptionKey, $this->provider->endedSubscriptions, true)) {
            return true;
        }
        if (! in_array($subscriptionKey, $this->provider->subscriptions, true)) {
            return new Refusal(RefusalCode::NotFound, 'That subscription is not run here.', 'The fake runs no subscription under that id.');
        }
        $this->provider->subscriptions = array_values(array_diff($this->provider->subscriptions, [$subscriptionKey]));
        $this->provider->endedSubscriptions[] = $subscriptionKey;

        return true;
    }

    /**
     * Verify a call by its signature, or, over a company that signs nothing, verify with the sender for one that names
     * its charge.
     *
     * @param  IncomingWebhook  $call  The call.
     */
    #[\Override]
    public function verify(IncomingWebhook $call): WebhookVerification
    {
        if (! $this->provider->signsCalls) {
            $record = self::data($call)['record'] ?? null;

            return is_string($record) && $record !== '' ? WebhookVerification::verifyWithSender($record) : WebhookVerification::refused('The call names no charge.');
        }
        $secret = $this->context->settings->text(self::SECRET_SETTING);
        $signature = $call->header(FakeWebhookReceiver::SIGNATURE);
        $timestamp = $call->header(FakeWebhookReceiver::TIMESTAMP);
        if ($secret === null || $signature === null || $timestamp === null || preg_match('/^\d+$/', $timestamp) !== 1
            || abs($call->receivedAt->getTimestamp() - (int) $timestamp) > self::TOLERANCE_SECONDS
            || ! hash_equals(hash_hmac('sha256', $timestamp.'.'.$call->body, $secret), $signature)) {
            return WebhookVerification::refused('The signature or its timestamp is not valid.');
        }
        $data = self::data($call);
        $record = $data['record'] ?? null;
        $id = $data['id'] ?? null;

        return is_string($record) && $record !== '' ? WebhookVerification::verified($record, null, is_string($id) && $id !== '' ? $id : null) : WebhookVerification::refused('The call names no charge.');
    }

    /**
     * Keep the fields it reads, or the whole body where its company says it keeps calls whole; told to by
     * its company, it keeps a card's number beside them, as no plugin may.
     *
     * @param  IncomingWebhook  $call  The call as it arrived.
     *
     * @throws \JsonException When what is kept cannot be written, which a value read from JSON always can.
     */
    #[\Override]
    public function redact(IncomingWebhook $call): string
    {
        if (($this->provider->answersWrong['keep'] ?? null) === 'cardNumber') {
            return self::keptOf($call->body).' 4111 1111 1111 1111';
        }
        if (($this->provider->answersWrong['keep'] ?? null) === 'methodCardholder') {
            return KeptFields::ofJson($call->body, [...self::KEPT, 'method' => [...self::KEPT['method'], 'cardholder']]);
        }

        return $this->provider->keepsWhole ? $call->body : self::keptOf($call->body);
    }

    /**
     * Verify a stored call by asking the company for the call by its id: genuine when what it kept of the
     * call it sent under that id is that very body, whenever it sent it. A company that signs its calls
     * is never asked back. While the company is told its next asking back fails, a refusal with code
     * `unavailable`, and nothing is verified or refused.
     *
     * @param  IncomingWebhook  $call  The call as stored.
     */
    #[\Override]
    public function verifyWithSender(IncomingWebhook $call): WebhookVerification|Refusal
    {
        if ($this->provider->signsCalls) {
            return WebhookVerification::refused('This company signs its calls and is never asked back.');
        }
        $data = self::data($call);
        $id = $data['id'] ?? null;
        $record = $data['record'] ?? null;
        $this->provider->askedOf[] = FakePaymentGateway::HOST;
        if ($this->provider->senderFails !== null) {
            $unreachable = $this->provider->senderFails;
            $this->provider->senderFails = null;

            return new Refusal(RefusalCode::Unavailable, 'The company cannot be asked now.', $unreachable ? 'The company could not be reached.' : 'The company answered 503.');
        }
        $sent = is_string($id) ? ($this->provider->sentCalls[$id] ?? null) : null;
        if (! is_string($id) || $sent === null || ! is_string($record) || $record === '') {
            return WebhookVerification::refused('The company sent no call under the id it names.');
        }
        if (! hash_equals($this->provider->keepsWhole ? $sent : self::keptOf($sent), $call->body)) {
            return WebhookVerification::refused('It does not say what the company sent under its id.');
        }

        return WebhookVerification::verified($record, null, ($this->provider->answersWrong['askBack'] ?? null) === 'unnamed' ? null : $id);
    }

    /**
     * Answer what the call reports, as it reports it, the same each time it is handled.
     *
     * @param  IncomingWebhook  $call  The call as stored.
     */
    #[\Override]
    public function handle(IncomingWebhook $call): WebhookResult|Refusal
    {
        if (($this->provider->answersWrong['process'] ?? null) === 'refusal') {
            return new Refusal(RefusalCode::Unavailable, 'Card 4111 1111 1111 1111 cannot be read now.', 'The company\'s own words.');
        }
        $data = self::data($call);
        if (($data['type'] ?? null) === self::METHOD_CALL) {
            return self::methodReported($data);
        }
        if (($data['type'] ?? null) === self::SUBSCRIPTION_CALL) {
            return self::subscriptionReported($data);
        }
        $chosen = is_string($data['outcome'] ?? null) ? FakePaymentGateway::outcomeOf($data['outcome']) : null;
        $record = $data['record'] ?? null;
        if ($chosen === null || ! is_string($record) || ! is_int($data['at'] ?? null) || ! is_int($data['amount'] ?? null) || ! is_string($data['currency'] ?? null)) {
            return new WebhookResult('The call reports nothing this system takes.');
        }
        $reference = $data['reference'] ?? null;
        $refund = ($data['type'] ?? null) === self::REFUND_CALL;
        $charge = $data['charge'] ?? null;
        if ($refund && ! is_string($charge)) {
            return new WebhookResult('The call reports nothing this system takes.');
        }

        return new WebhookResult($refund ? 'It reports a refund.' : 'It reports a charge.', [new PaymentReport(
            $refund ? PaymentReportType::Refund : PaymentReportType::Charge,
            $record,
            new \DateTimeImmutable('@'.$data['at']),
            is_string($reference) ? $reference : null,
            $refund ? $charge : null,
            $chosen[0],
            $chosen[1],
            new Money($data['amount'], $data['currency']),
        )]);
    }

    /**
     * What a call reporting a subscription the company runs itself answers: the report, in the system's
     * own terms.
     *
     * @param  array<array-key, mixed>  $data  The call's body.
     */
    private static function subscriptionReported(array $data): WebhookResult
    {
        $subscription = is_array($data['subscription'] ?? null) ? $data['subscription'] : [];
        $type = is_string($subscription['type'] ?? null) ? SubscriptionReportType::tryFrom($subscription['type']) : null;
        if ($type === null || ! is_string($data['record'] ?? null) || ! is_int($data['at'] ?? null)) {
            return new WebhookResult('The call reports nothing this system takes.');
        }
        $text = static fn (string $key): ?string => is_string($subscription[$key] ?? null) ? $subscription[$key] : null;

        return new WebhookResult('It reports a subscription.', [new SubscriptionReport(
            $type,
            $data['record'],
            new \DateTimeImmutable('@'.$data['at']),
            $text('payment'),
            $text('status'),
            is_int($data['amount'] ?? null) && is_string($data['currency'] ?? null) ? new Money($data['amount'], $data['currency']) : null,
            is_int($subscription['intervalMonths'] ?? null) ? $subscription['intervalMonths'] : null,
            $text('payerEmail'),
            $text('refund'),
        )]);
    }

    /**
     * What a call reporting a saved card it updated answers: the method as it now is, by its token.
     *
     * @param  array<array-key, mixed>  $data  The call's body.
     */
    private static function methodReported(array $data): WebhookResult
    {
        $method = is_array($data['method'] ?? null) ? $data['method'] : [];
        $token = $method['token'] ?? null;
        $brand = $method['brand'] ?? null;
        $lastFour = $method['lastFour'] ?? null;
        $month = $method['expMonth'] ?? null;
        $year = $method['expYear'] ?? null;
        if (! is_string($token) || ! is_string($brand) || ! is_string($lastFour) || ! is_int($month) || ! is_int($year) || ! is_int($data['at'] ?? null)) {
            return new WebhookResult('The call reports nothing this system takes.');
        }

        return new WebhookResult('It reports a saved card it updated.', [new PaymentReport(
            PaymentReportType::MethodUpdated,
            $token,
            new \DateTimeImmutable('@'.$data['at']),
            method: new SavedPaymentMethod($token, PaymentMethodType::Card, $brand, $lastFour, $month, $year),
        )]);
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
        if (isset($this->provider->charges[$reference])) {
            return $this->provider->charges[$reference];
        }
        if ($outcome !== PaymentOutcome::Failed) {
            $this->provider->taken[$reference] = ($this->provider->taken[$reference] ?? 0) + 1;
        }

        return $this->provider->charges[$reference] = new PaymentCharge(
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
     * Keep what a completed checkout answered under its reference, so a repeat answers it again and
     * saves nothing a second time, and answer it.
     *
     * @param  string  $reference  The checkout's reference.
     * @param  PaymentCheckoutResult  $outcome  What it answered.
     *
     * @throws PluginTimedOut When the company is told to complete it and give no answer.
     */
    private function completed(string $reference, PaymentCheckoutResult $outcome): PaymentCheckoutResult
    {
        $this->provider->completed[$reference] = $outcome;
        $this->answerLost('completeCheckout');

        return $outcome;
    }

    /**
     * Throw, once, after a call acted, where the company is told to give that call no answer: the
     * plugin cannot tell what happened, as one that timed out reading the answer cannot.
     *
     * @param  string  $action  The call.
     *
     * @throws PluginTimedOut When the company is told to give it no answer.
     */
    private function answerLost(string $action): void
    {
        $at = array_search($action, $this->provider->actsWithoutAnswering, true);
        if ($at === false) {
            return;
        }
        array_splice($this->provider->actsWithoutAnswering, $at, 1);

        throw new PluginTimedOut('The company acted and its answer never came.');
    }

    /**
     * The amount a call answers: what it was asked for, or another where the company is told to answer one.
     *
     * @param  string  $action  The call.
     * @param  Money  $asked  What it was asked for.
     */
    private function amountFor(string $action, Money $asked): Money
    {
        return ($this->provider->answersWrong[$action] ?? null) === 'amount' ? new Money($asked->amount + 1, $asked->currency) : $asked;
    }

    /**
     * Save a method whose token carries the word that chose its checkout.
     *
     * @param  string  $word  The word.
     * @param  string  $reference  The checkout's reference, which makes the token its own.
     * @param  string  $refundWord  How a refund of a charge to it ends.
     */
    private function savedMethodFor(string $word, string $reference, string $refundWord): SavedPaymentMethod
    {
        $token = 'fake-pm-'.$word.'-'.hash('crc32b', $reference);
        $this->provider->methodRefundsEnd[$token] ??= $refundWord;

        return $this->provider->methods[$token] ??= new SavedPaymentMethod($token, PaymentMethodType::Card, 'Fake', '4242', 12, (int) CarbonImmutable::instance($this->now())->addYears(3)->format('Y'));
    }

    /**
     * The outcome a held method's token carries, or the one its company now gives it; null for a token it
     * does not hold.
     *
     * @param  string  $token  The token.
     * @return ?array{0: PaymentOutcome, 1: ?PaymentFailureReason}
     */
    private function methodOutcome(#[\SensitiveParameter] string $token): ?array
    {
        if (! isset($this->provider->methods[$token]) || preg_match('/^fake-pm-([A-Za-z]+)-/', $token, $match) !== 1) {
            return null;
        }

        return FakePaymentGateway::outcomeOf($this->provider->methodsNowEnd[$token] ?? $match[1]);
    }

    /**
     * The refusal of a call its company's abilities leave out.
     *
     * @param  string  $ability  The ability it would need.
     */
    private function refused(string $ability): Refusal
    {
        return new Refusal(RefusalCode::InvalidArgument, 'This payment company does not do that.', "The fake does not have {$ability}.");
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
     * @param  IncomingWebhook  $call  The call.
     * @return array<array-key, mixed>
     */
    private static function data(IncomingWebhook $call): array
    {
        $data = json_decode($call->body, true);

        return is_array($data) ? $data : [];
    }

    /**
     * It gives one line of detail of itself, as a plugin that declares it may.
     *
     * @return list<PluginFact>
     */
    #[\Override]
    public function details(): array
    {
        return [new PluginFact('Type', 'A fake payment company in memory')];
    }

    /**
     * None: it meets no problem with its settings that it keeps.
     *
     * @return list<PluginProblem>
     */
    #[\Override]
    public function problems(): array
    {
        return [];
    }
}
