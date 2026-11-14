<?php

declare(strict_types=1);

namespace App\Services\Integrations;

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
use App\Contracts\Capabilities\PaymentOutcomeUnknown;
use App\Contracts\Capabilities\PaymentOutsidePage;
use App\Contracts\Capabilities\PaymentOutsideReporter;
use App\Contracts\Capabilities\PaymentPageRequest;
use App\Contracts\Capabilities\PaymentPeriodRequest;
use App\Contracts\Capabilities\PaymentProvider;
use App\Contracts\Capabilities\PaymentRefund;
use App\Contracts\Capabilities\PaymentRefundRequest;
use App\Contracts\Capabilities\PaymentSavedMethod;
use App\Contracts\Capabilities\PaymentSettlementPage;
use App\Contracts\Capabilities\PaymentSettlementReporter;
use App\Contracts\Capabilities\PaymentSubscriptionEnder;
use App\Contracts\Capabilities\SelfTestOutcome;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\PaymentOutcome;
use App\Enums\Integrations\PaymentPresentationKind;
use App\Enums\Integrations\PaymentProviderAbility;
use App\Enums\Integrations\ProviderWork;
use App\Support\Integrations\InstalledProvider;
use App\Support\Integrations\PaymentFields;
use App\Support\Refusal;
use Psr\Log\LoggerInterface;

/**
 * A payment provider as the core is handed it (docs/design.md INT-11, section 8.2): the one wrapper the
 * registry hands out, and every call goes through the guard. It carries every call of the contract and of
 * the abilities that add calls, in the core's own answers: it is not itself a provider, since it answers
 * what no provider may.
 *
 * A call whose answer says the payment company acted (a charge, a completed checkout, a refund, a removed
 * method, and likewise an authorization, a capture, a release and an ended subscription) asks the guard
 * to keep its answer when it comes after the time limit: its fault is recorded and the answer is passed
 * on, so what the company did is recorded and never done twice. When such a call was put to the provider
 * and no answer the contract allows came back (it threw, it was late with nothing usable, it answered
 * nonsense), the money may have moved, and the call answers {@see PaymentOutcomeUnknown}, never a
 * refusal: a refusal says nothing was done, and comes only from the provider itself, for a call it did
 * not carry out, or from this wrapper, before the provider is asked. Beginning a checkout moves nothing,
 * so a late answer to it is not used, a fault there is the core's `unavailable`, and a checkout begun at
 * the provider runs out there.
 *
 * Of a provider that is history only it lets through a refund and every read, and refuses every other
 * call that acts (INT-15, PAY-50); of one that is closing, it refuses what would save a new method
 * (PAY-49). It refuses before the provider is asked what its manifest does not let it do: a charge to a
 * saved method without {@see PaymentProviderAbility::ChargesSavedMethod}, a part refund without
 * {@see PaymentProviderAbility::RefundsInPart}, a checkout that sends the payer away and gives no way
 * back, a payer's entry that {@see PaymentCheckoutCompletion::refusalOfEntry()} refuses, as one that holds
 * what could be a card's number (PAY-1), which it says at warning with the provider's name and the
 * checkout's reference and never the entry, a reference that is not the system's own and a token that is
 * not a saved method's (SEC-10). A call of an ability the provider does not declare is never made: the
 * core asks first. A throw of the guard itself after the provider was asked is an outcome not known too.
 *
 * An answer is held to what was asked, so one that names another charge, another amount, a method nobody
 * asked to save, a checkout's charge that was only held, or more than its manifest lets a checkout page
 * allow is nonsense, recorded as a fault: a presentation of the kind the manifest presents, whose hosts
 * are among the manifest's under each directive, whose redirect goes to a host the manifest names, and
 * which carries the value of none of the provider's secret settings. The read that settles an outcome
 * not known ({@see settleCharge()}) holds the charge it reads to what was asked in the same way, so the
 * charge a call could not answer is never handed on by the read. A provider's own words are held on every
 * call, its own test included ({@see PaymentProviderWords}): a refusal keeps its code with fixed words in
 * place of words that are not short plain text, and the message of a contract exception it throws is
 * replaced by fixed words before the fault record and the log see it (LOG-3).
 */
final readonly class GuardedPaymentProvider
{
    /**
     * @param  ProviderGuard  $guard  The boundary.
     * @param  InstalledProvider  $provider  Which provider it is.
     * @param  PaymentProvider  $inner  The provider itself.
     * @param  LoggerInterface  $log  The log.
     * @param  PaymentProviderWords  $words  Holds the provider's own words on every call.
     * @param  list<string>  $secrets  The values of its secret settings, which nothing it hands a payer's browser carries.
     */
    public function __construct(
        private ProviderGuard $guard,
        private InstalledProvider $provider,
        private PaymentProvider $inner,
        private LoggerInterface $log,
        private PaymentProviderWords $words,
        #[\SensitiveParameter] private array $secrets = [],
    ) {}

    /**
     * Which provider it is, for what it declares and its name.
     */
    public function provider(): InstalledProvider
    {
        return $this->provider;
    }

    /**
     * The provider's own test, guarded.
     */
    public function selfTest(): SelfTestOutcome|Refusal
    {
        /** @var SelfTestOutcome|Refusal */
        return $this->asked('paymentProvider.selfTest', fn (): SelfTestOutcome|Refusal => $this->inner->selfTest(), static fn (mixed $answer): bool => $answer instanceof SelfTestOutcome);
    }

    /**
     * Begin a checkout, guarded. Its late answer is not used, and a fault is the core's `unavailable`.
     *
     * @param  PaymentCheckoutRequest  $request  What it is for.
     */
    public function beginCheckout(PaymentCheckoutRequest $request): PaymentCheckoutStart|Refusal
    {
        $refused = $this->refuseNew('paymentProvider.beginCheckout', $request->saveMethod);
        if ($refused !== null) {
            return $refused;
        }
        $presents = $this->provider->manifest->presents;
        if ($presents === PaymentPresentationKind::Redirect && ! $request->givesReturn()) {
            return new Refusal(RefusalCode::Malformed, "The {$this->provider->name()} provider sends the payer away, and was given no address to send them back to.", 'A checkout of a provider that presents redirect gives its return and cancel addresses and its state.');
        }

        /** @var PaymentCheckoutStart|Refusal */
        return $this->asked(
            'paymentProvider.beginCheckout',
            fn (): PaymentCheckoutStart|Refusal => $this->inner->beginCheckout($request),
            fn (mixed $answer): bool => $answer instanceof PaymentCheckoutStart && $this->presentable($answer),
        );
    }

    /**
     * Complete a checkout, guarded. Its late answer is kept.
     *
     * @param  PaymentCheckoutCompletion  $completion  The checkout as begun, and the payer's entry.
     */
    public function completeCheckout(PaymentCheckoutCompletion $completion): PaymentCheckoutOutcome|PaymentOutcomeUnknown|Refusal
    {
        $refused = $this->refuseNew('paymentProvider.completeCheckout', $completion->saveMethod);
        if ($refused !== null) {
            return $refused;
        }
        $entryRefused = PaymentCheckoutCompletion::refusalOfEntry($completion->entry);
        if ($entryRefused !== null) {
            $this->log->warning('A payer\'s entry that holds what could be a card number was refused', ['provider' => $this->provider->name(), 'reference' => $completion->reference]);

            return $entryRefused;
        }

        /** @var PaymentCheckoutOutcome|PaymentOutcomeUnknown|Refusal */
        return $this->acting(
            'paymentProvider.completeCheckout',
            fn (): PaymentCheckoutOutcome|Refusal => $this->inner->completeCheckout($completion),
            static fn (mixed $answer): bool => $answer instanceof PaymentCheckoutOutcome
                && ($completion->amount->amount === 0 ? $answer->charge === null : self::takes($answer->charge, $completion->reference, $completion))
                && ($completion->saveMethod || $answer->savedMethod === null),
        );
    }

    /**
     * Charge a saved method, guarded. Its late answer is kept.
     *
     * @param  PaymentChargeRequest  $request  The charge.
     */
    public function chargeSavedMethod(PaymentChargeRequest $request): PaymentCharge|PaymentOutcomeUnknown|Refusal
    {
        if (! $this->provider->can(PaymentProviderAbility::ChargesSavedMethod)) {
            return $this->undeclared(PaymentProviderAbility::ChargesSavedMethod);
        }
        if (! PaymentSavedMethod::isToken($request->methodToken)) {
            return self::notAToken();
        }

        /** @var PaymentCharge|PaymentOutcomeUnknown|Refusal */
        return $this->guard->refuseActing($this->provider, 'paymentProvider.chargeSavedMethod') ?? $this->acting(
            'paymentProvider.chargeSavedMethod',
            fn (): PaymentCharge|Refusal => $this->inner->chargeSavedMethod($request),
            static fn (mixed $answer): bool => $answer instanceof PaymentCharge && self::takes($answer, $request->reference, $request),
        );
    }

    /**
     * Give back all or part of a charge, guarded, of a provider that is history only too. Its late answer
     * is kept.
     *
     * @param  PaymentRefundRequest  $request  The refund.
     */
    public function refund(PaymentRefundRequest $request): PaymentRefund|PaymentOutcomeUnknown|Refusal
    {
        if ($request->isPartial() && ! $this->provider->can(PaymentProviderAbility::RefundsInPart)) {
            return $this->undeclared(PaymentProviderAbility::RefundsInPart);
        }

        /** @var PaymentRefund|PaymentOutcomeUnknown|Refusal */
        return $this->acting(
            'paymentProvider.refund',
            fn (): PaymentRefund|Refusal => $this->inner->refund($request),
            static fn (mixed $answer): bool => $answer instanceof PaymentRefund && $answer->reference === $request->reference && PaymentFields::same($answer->amount, $request->amount),
        );
    }

    /**
     * Remove a saved method, guarded. Its late answer is kept.
     *
     * @param  string  $token  The saved method's token.
     */
    public function removeMethod(#[\SensitiveParameter] string $token): true|PaymentOutcomeUnknown|Refusal
    {
        if (! PaymentSavedMethod::isToken($token)) {
            return self::notAToken();
        }

        /** @var true|PaymentOutcomeUnknown|Refusal */
        return $this->guard->refuseActing($this->provider, 'paymentProvider.removeMethod') ?? $this->acting(
            'paymentProvider.removeMethod',
            fn (): true|Refusal => $this->inner->removeMethod($token),
            static fn (mixed $answer): bool => $answer === true,
        );
    }

    /**
     * Read a charge by the system's own id, guarded, of a provider that is history only too.
     *
     * @param  string  $reference  The system's own id for the charge.
     */
    public function readCharge(string $reference): PaymentCharge|Refusal|null
    {
        if (! PaymentFields::isReference($reference)) {
            return self::notAReference();
        }

        /** @var PaymentCharge|Refusal|null */
        return $this->asked(
            'paymentProvider.readCharge',
            fn (): PaymentCharge|Refusal|null => $this->inner->readCharge($reference),
            static fn (mixed $answer): bool => $answer === null || ($answer instanceof PaymentCharge && $answer->reference === $reference),
        );
    }

    /**
     * Read the charge of a call whose outcome is not known, to settle it (PAY-16), guarded, of a provider
     * that is history only too. The charge read is held to what was asked as the call's own answer is:
     * one under the same reference for another amount, or a checkout's charge only held, settles nothing,
     * and is answered as not known again, with its fault recorded.
     *
     * @param  PaymentChargeRequest|PaymentCheckoutCompletion  $asked  The charge or the completion whose outcome is not known.
     * @return PaymentCharge|PaymentOutcomeUnknown|Refusal|null The charge as it stands; null when the provider
     *                                                          has none under that reference; a refusal
     *                                                          with code `unavailable` when it cannot be asked now.
     */
    public function settleCharge(PaymentChargeRequest|PaymentCheckoutCompletion $asked): PaymentCharge|PaymentOutcomeUnknown|Refusal|null
    {
        $reference = $asked->reference;
        $called = false;
        $own = null;
        $answer = $this->guard->call(
            $this->provider,
            'paymentProvider.readCharge',
            $this->held('paymentProvider.readCharge', fn (): PaymentCharge|Refusal|null => $this->inner->readCharge($reference), $called, $own),
            static fn (mixed $answer): bool => $answer === null || ($answer instanceof PaymentCharge && self::takes($answer, $reference, $asked)),
        );

        /** @var PaymentCharge|PaymentOutcomeUnknown|Refusal|null */
        return $own instanceof PaymentCharge && $answer !== $own ? new PaymentOutcomeUnknown('paymentProvider.readCharge') : $answer;
    }

    /**
     * Read a page of the saved methods in the account, guarded.
     *
     * @param  PaymentPageRequest  $request  Which page.
     *
     * @throws \LogicException When the provider does not declare that it adopts saved methods.
     */
    public function listSavedMethods(PaymentPageRequest $request): PaymentMethodPage|Refusal
    {
        $inner = $this->demand(PaymentProviderAbility::AdoptsSavedMethods, PaymentMethodAdopter::class);

        /** @var PaymentMethodPage|Refusal */
        return $this->asked(
            'paymentProvider.listSavedMethods',
            static fn (): PaymentMethodPage|Refusal => $inner->listSavedMethods($request),
            static fn (mixed $answer): bool => $answer instanceof PaymentMethodPage && count($answer->methods) <= $request->limit,
        );
    }

    /**
     * Hold an amount on a saved method, guarded. Its late answer is kept.
     *
     * @param  PaymentChargeRequest  $request  The charge to hold.
     *
     * @throws \LogicException When the provider does not declare that it authorizes without capturing.
     */
    public function authorize(PaymentChargeRequest $request): PaymentCharge|PaymentOutcomeUnknown|Refusal
    {
        $inner = $this->demand(PaymentProviderAbility::AuthorizesWithoutCapture, PaymentAuthorizer::class);

        /** @var PaymentCharge|PaymentOutcomeUnknown|Refusal */
        return $this->guard->refuseActing($this->provider, 'paymentProvider.authorize') ?? $this->acting(
            'paymentProvider.authorize',
            static fn (): PaymentCharge|Refusal => $inner->authorize($request),
            static fn (mixed $answer): bool => $answer instanceof PaymentCharge && ($answer->outcome === PaymentOutcome::Failed || ! $answer->captured)
                && $answer->reference === $request->reference && PaymentFields::same($answer->amount, $request->amount),
        );
    }

    /**
     * Take what was held, guarded. Its late answer is kept.
     *
     * @param  PaymentCaptureRequest  $request  What to take.
     *
     * @throws \LogicException When the provider does not declare that it authorizes without capturing.
     */
    public function capture(PaymentCaptureRequest $request): PaymentCharge|PaymentOutcomeUnknown|Refusal
    {
        $inner = $this->demand(PaymentProviderAbility::AuthorizesWithoutCapture, PaymentAuthorizer::class);

        /** @var PaymentCharge|PaymentOutcomeUnknown|Refusal */
        return $this->guard->refuseActing($this->provider, 'paymentProvider.capture') ?? $this->acting(
            'paymentProvider.capture',
            static fn (): PaymentCharge|Refusal => $inner->capture($request),
            static fn (mixed $answer): bool => $answer instanceof PaymentCharge && $answer->captured && $answer->reference === $request->reference && PaymentFields::same($answer->amount, $request->amount),
        );
    }

    /**
     * Let a hold go, guarded. Its late answer is kept.
     *
     * @param  string  $reference  The system's own id for the charge that was held.
     * @param  string  $providerReference  The provider's own id for the hold.
     *
     * @throws \LogicException When the provider does not declare that it authorizes without capturing.
     */
    public function release(string $reference, string $providerReference): true|PaymentOutcomeUnknown|Refusal
    {
        $inner = $this->demand(PaymentProviderAbility::AuthorizesWithoutCapture, PaymentAuthorizer::class);
        if (! PaymentFields::isReference($reference)) {
            return self::notAReference();
        }
        if (! PaymentFields::isProviderRecordId($providerReference)) {
            return new Refusal(RefusalCode::Malformed, 'That hold cannot be let go.', 'A hold is named by the provider\'s own id for it, in printable characters.');
        }

        /** @var true|PaymentOutcomeUnknown|Refusal */
        return $this->guard->refuseActing($this->provider, 'paymentProvider.release') ?? $this->acting(
            'paymentProvider.release',
            static fn (): true|Refusal => $inner->release($reference, $providerReference),
            static fn (mixed $answer): bool => $answer === true,
        );
    }

    /**
     * Read a method handed over from another company, guarded.
     *
     * @param  string  $token  Its token here.
     *
     * @throws \LogicException When the provider does not declare that it receives handed-over methods.
     */
    public function readHandedOverMethod(#[\SensitiveParameter] string $token): PaymentSavedMethod|Refusal|null
    {
        $inner = $this->demand(PaymentProviderAbility::ReceivesHandedOverMethods, PaymentMethodReceiver::class);
        if (! PaymentSavedMethod::isToken($token)) {
            return self::notAToken();
        }

        /** @var PaymentSavedMethod|Refusal|null */
        return $this->asked(
            'paymentProvider.readHandedOverMethod',
            static fn (): PaymentSavedMethod|Refusal|null => $inner->readHandedOverMethod($token),
            static fn (mixed $answer): bool => $answer === null || ($answer instanceof PaymentSavedMethod && $answer->token === $token),
        );
    }

    /**
     * Read a page of payouts, guarded.
     *
     * @param  PaymentPeriodRequest  $request  The period and the page.
     *
     * @throws \LogicException When the provider does not declare that it reports settlements.
     */
    public function readSettlements(PaymentPeriodRequest $request): PaymentSettlementPage|Refusal
    {
        $inner = $this->demand(PaymentProviderAbility::ReportsSettlements, PaymentSettlementReporter::class);

        /** @var PaymentSettlementPage|Refusal */
        return $this->asked(
            'paymentProvider.readSettlements',
            static fn (): PaymentSettlementPage|Refusal => $inner->readSettlements($request),
            static fn (mixed $answer): bool => $answer instanceof PaymentSettlementPage && count($answer->settlements) <= $request->page->limit,
        );
    }

    /**
     * Read a page of payments taken outside this system, guarded.
     *
     * @param  PaymentPeriodRequest  $request  The period and the page.
     *
     * @throws \LogicException When the provider does not declare that it reports outside payments.
     */
    public function readOutsidePayments(PaymentPeriodRequest $request): PaymentOutsidePage|Refusal
    {
        $inner = $this->demand(PaymentProviderAbility::ReportsOutsidePayments, PaymentOutsideReporter::class);

        /** @var PaymentOutsidePage|Refusal */
        return $this->asked(
            'paymentProvider.readOutsidePayments',
            static fn (): PaymentOutsidePage|Refusal => $inner->readOutsidePayments($request),
            static fn (mixed $answer): bool => $answer instanceof PaymentOutsidePage && count($answer->payments) <= $request->page->limit,
        );
    }

    /**
     * End a subscription the provider runs, guarded. Its late answer is kept.
     *
     * @param  string  $subscriptionKey  The provider's own id for the subscription.
     *
     * @throws \LogicException When the provider does not declare that it ends subscriptions.
     */
    public function endSubscription(string $subscriptionKey): true|PaymentOutcomeUnknown|Refusal
    {
        $inner = $this->demand(PaymentProviderAbility::EndsSubscriptions, PaymentSubscriptionEnder::class);

        /** @var true|PaymentOutcomeUnknown|Refusal */
        return $this->guard->refuseActing($this->provider, 'paymentProvider.endSubscription') ?? $this->acting(
            'paymentProvider.endSubscription',
            static fn (): true|Refusal => $inner->endSubscription($subscriptionKey),
            static fn (mixed $answer): bool => $answer === true,
        );
    }

    /**
     * Whether a charge answers the request it was asked for and took the money: the same reference and
     * the same amount, captured.
     *
     * @param  ?PaymentCharge  $charge  The charge answered.
     * @param  string  $reference  The system's own id it was asked under.
     * @param  PaymentChargeRequest|PaymentCheckoutCompletion  $request  What was asked.
     */
    private static function takes(?PaymentCharge $charge, string $reference, PaymentChargeRequest|PaymentCheckoutCompletion $request): bool
    {
        return $charge !== null && $charge->captured && $charge->reference === $reference && PaymentFields::same($charge->amount, $request->amount);
    }

    /**
     * Whether a checkout's beginning may be shown as it is: of the kind the manifest presents, within the
     * hosts it declares, sending a payer away only to a host it names, and carrying none of its secrets.
     *
     * @param  PaymentCheckoutStart  $start  The beginning.
     */
    private function presentable(PaymentCheckoutStart $start): bool
    {
        $presentation = $start->presentation;
        $manifest = $this->provider->manifest;
        if ($presentation->kind !== $manifest->presents || ! $presentation->hosts->within($manifest->checkoutHosts)) {
            return false;
        }
        if ($presentation->kind === PaymentPresentationKind::Redirect) {
            $host = parse_url((string) $presentation->address, PHP_URL_HOST);
            if (! is_string($host) || ! PaymentCheckoutHosts::allows(strtolower($host), $manifest->redirectHosts)) {
                return false;
            }
        }
        $shown = [...$presentation->scripts, (string) $presentation->address];
        foreach ($presentation->settings as $key => $value) {
            $shown[] = $key;
            $shown[] = is_string($value) ? $value : '';
        }
        foreach ($this->secrets as $secret) {
            foreach ($shown as $text) {
                if (str_contains($text, $secret)) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * Put a call that acts to the provider, keeping its late answer: what it answered, a refusal made
     * before it was asked or that it gave itself, or, when it was asked and nothing usable came back,
     * {@see PaymentOutcomeUnknown}.
     *
     * @param  string  $action  What it is asked to do, as `paymentProvider.<call>`.
     * @param  \Closure(): mixed  $call  The call.
     * @param  \Closure(mixed): bool  $allowed  Whether a value is an answer its contract allows.
     */
    private function acting(string $action, \Closure $call, \Closure $allowed): mixed
    {
        $asked = false;
        $own = null;
        try {
            $answer = $this->guard->call($this->provider, $action, $this->held($action, $call, $asked, $own), $allowed, keepLateAnswer: true);
        } catch (\Throwable $thrown) {
            if (! $asked) {
                throw $thrown;
            }
            // The guard itself failed after the provider was asked (its fault could not be written, or its
            // savepoint could not be let go), so what the provider did is not known.
            $this->log->error('A payment call\'s guard failed after the provider was asked', ['provider' => $this->provider->name(), 'action' => $action, 'thrown' => $thrown::class]);

            return new PaymentOutcomeUnknown($action);
        }

        return $asked && $answer instanceof Refusal && $answer !== $own ? new PaymentOutcomeUnknown($action) : $answer;
    }

    /**
     * Put a call that does not act to the provider: what it answered, or a refusal, the core's
     * `unavailable` for a fault.
     *
     * @param  string  $action  What it is asked to do, as `paymentProvider.<call>`.
     * @param  \Closure(): mixed  $call  The call.
     * @param  \Closure(mixed): bool  $allowed  Whether a value is an answer its contract allows.
     */
    private function asked(string $action, \Closure $call, \Closure $allowed): mixed
    {
        $asked = false;
        $own = null;

        return $this->guard->call($this->provider, $action, $this->held($action, $call, $asked, $own), $allowed);
    }

    /**
     * The call as the guard makes it: it notes that the provider was asked and what it answered, with its
     * own words held ({@see PaymentProviderWords}), so a refusal it gives keeps its code.
     *
     * @param  string  $action  What it is asked to do, as `paymentProvider.<call>`.
     * @param  \Closure(): mixed  $call  The call.
     * @param  bool  $asked  Set once the provider is asked.
     * @param  object|bool|null  $own  Set to what the provider answered, its words held: a value, true, or none.
     * @return \Closure(): mixed
     */
    private function held(string $action, \Closure $call, bool &$asked, mixed &$own): \Closure
    {
        $words = $this->words;

        return static function () use ($action, $call, $words, &$asked, &$own): mixed {
            $asked = true;
            $answer = $words->call($action, $call);
            $own = $answer;

            return $answer;
        };
    }

    /**
     * The refusal of a checkout call that a provider in its state may not be asked: anything that acts,
     * of one that is history only, and saving a new method, of one that is closing too (PAY-49).
     *
     * @param  string  $action  What it would be asked to do.
     * @param  bool  $savesMethod  Whether the call would save a new method.
     */
    private function refuseNew(string $action, bool $savesMethod): ?Refusal
    {
        $acting = $this->guard->refuseActing($this->provider, $action);
        if ($acting !== null || ! $savesMethod || ProviderWork::New->allowedIn($this->provider->state)) {
            return $acting;
        }

        return new Refusal(
            RefusalCode::Unavailable,
            "The {$this->provider->name()} provider is being wound down and saves no new method.",
            "A provider that is {$this->provider->state->value} goes on charging what it has and saves nothing new (INT-15).",
        );
    }

    /**
     * The refusal of a call that names a saved method by what cannot be a token, a card number included,
     * made before the provider is asked.
     */
    private static function notAToken(): Refusal
    {
        return new Refusal(RefusalCode::Malformed, 'That saved payment method cannot be used.', 'A saved method is named by its token: 1 to '.PaymentSavedMethod::TOKEN_MAX_LENGTH.' printable characters, no space and no card number (PAY-1).');
    }

    /**
     * The refusal of a call that names a charge by what cannot be the system's own id for it, a counter
     * or a card number included, made before the provider is asked (SEC-10).
     */
    private static function notAReference(): Refusal
    {
        return new Refusal(RefusalCode::Malformed, 'That payment cannot be looked up.', 'A charge is named by the system\'s own id for it: '.PaymentFields::REFERENCE_MIN_LENGTH.' to '.PaymentFields::REFERENCE_MAX_LENGTH.' letters, digits and . _ : -, never digits alone and never a card number.');
    }

    /**
     * The refusal of a call of the contract that the provider's manifest does not declare it can take.
     *
     * @param  PaymentProviderAbility  $ability  The ability it would need.
     */
    private function undeclared(PaymentProviderAbility $ability): Refusal
    {
        return new Refusal(
            RefusalCode::Malformed,
            "The {$this->provider->name()} provider does not do that.",
            "The provider does not declare {$ability->value}; ask what it declares before relying on it (INT-4).",
        );
    }

    /**
     * The provider as the interface of an ability's calls, stopping a call to an ability it does not
     * declare: the core asks before it relies on one.
     *
     * @template TAbility of object
     *
     * @param  PaymentProviderAbility  $ability  The ability.
     * @param  class-string<TAbility>  $interface  The interface of its calls.
     * @return TAbility
     *
     * @throws \LogicException When it is not declared, or the provider does not implement its interface.
     */
    private function demand(PaymentProviderAbility $ability, string $interface): object
    {
        if (! $this->provider->can($ability) || ! $this->inner instanceof $interface) {
            throw new \LogicException("The provider {$this->provider->name()} does not declare {$ability->value}; ask before relying on it.");
        }

        return $this->inner;
    }
}
