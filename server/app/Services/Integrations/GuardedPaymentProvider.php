<?php

declare(strict_types=1);

namespace App\Services\Integrations;

use App\Contracts\Capabilities\PaymentAuthorizer;
use App\Contracts\Capabilities\PaymentCaptureRequest;
use App\Contracts\Capabilities\PaymentCharge;
use App\Contracts\Capabilities\PaymentChargeRequest;
use App\Contracts\Capabilities\PaymentCheckoutCompletion;
use App\Contracts\Capabilities\PaymentCheckoutOutcome;
use App\Contracts\Capabilities\PaymentCheckoutRequest;
use App\Contracts\Capabilities\PaymentCheckoutStart;
use App\Contracts\Capabilities\PaymentMethodAdopter;
use App\Contracts\Capabilities\PaymentMethodPage;
use App\Contracts\Capabilities\PaymentMethodReceiver;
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
use App\Support\Integrations\PaymentCardDigits;
use App\Support\Integrations\PaymentFields;
use App\Support\Refusal;

/**
 * A payment provider as the core is handed it (docs/design.md INT-11, section 8.2): the one wrapper the
 * registry hands out, and every call goes through the guard.
 *
 * A call whose answer says the payment company acted (a charge, a completed checkout, a refund, a removed
 * method, and likewise an authorization, a capture, a release and an ended subscription) asks the guard
 * to keep its answer when it comes after the time limit: its fault is recorded and the answer is passed
 * on, so what the company did is recorded and never done twice. Beginning a checkout moves nothing, so a
 * late answer to it is not used, and a checkout begun at the provider runs out there.
 *
 * Of a provider that is history only it lets through a refund and every read, and refuses every other
 * call that acts (INT-15, PAY-50); of one that is closing, it refuses what would save a new method
 * (PAY-49). It refuses before the provider is asked what its manifest does not let it do: a charge to a
 * saved method without {@see PaymentProviderAbility::ChargesSavedMethod}, a part refund without
 * {@see PaymentProviderAbility::RefundsInPart}, a checkout that sends the payer away and gives no way
 * back, and a payer's entry that holds what could be a card's number (PAY-1). A call of an ability the
 * provider does not declare is never made: the core asks first.
 *
 * An answer is held to what was asked, so one that names another charge, another amount or more than its
 * manifest lets a checkout page allow is nonsense, recorded as a fault: a presentation of the kind the
 * manifest presents, whose hosts are among the manifest's under each directive.
 */
final readonly class GuardedPaymentProvider implements PaymentAuthorizer, PaymentMethodAdopter, PaymentMethodReceiver, PaymentOutsideReporter, PaymentProvider, PaymentSettlementReporter, PaymentSubscriptionEnder
{
    /**
     * @param  ProviderGuard  $guard  The boundary.
     * @param  InstalledProvider  $provider  Which provider it is.
     * @param  PaymentProvider  $inner  The provider itself.
     */
    public function __construct(
        private ProviderGuard $guard,
        private InstalledProvider $provider,
        private PaymentProvider $inner,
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
    #[\Override]
    public function selfTest(): SelfTestOutcome|Refusal
    {
        return $this->guard->call($this->provider, 'paymentProvider.selfTest', fn (): SelfTestOutcome|Refusal => $this->inner->selfTest(), static fn (mixed $answer): bool => $answer instanceof SelfTestOutcome);
    }

    /**
     * Begin a checkout, guarded. Its late answer is not used.
     *
     * @param  PaymentCheckoutRequest  $request  What it is for.
     */
    #[\Override]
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
        $declared = $this->provider->manifest->checkoutHosts;

        return $this->guard->call(
            $this->provider,
            'paymentProvider.beginCheckout',
            fn (): PaymentCheckoutStart|Refusal => $this->inner->beginCheckout($request),
            static fn (mixed $answer): bool => $answer instanceof PaymentCheckoutStart && $answer->presentation->kind === $presents && $answer->presentation->hosts->within($declared),
        );
    }

    /**
     * Complete a checkout, guarded. Its late answer is kept.
     *
     * @param  PaymentCheckoutCompletion  $completion  The checkout as begun, and the payer's entry.
     */
    #[\Override]
    public function completeCheckout(PaymentCheckoutCompletion $completion): PaymentCheckoutOutcome|Refusal
    {
        $refused = $this->refuseNew('paymentProvider.completeCheckout', $completion->saveMethod);
        if ($refused !== null) {
            return $refused;
        }
        if (PaymentCardDigits::anyHoldsCardNumber($completion->entry)) {
            return new Refusal(RefusalCode::Malformed, 'Card details are typed only into the payment company\'s own fields, never sent here.', 'The payer\'s entry holds what could be a card\'s number, which this system never takes (PAY-1).');
        }

        return $this->guard->call(
            $this->provider,
            'paymentProvider.completeCheckout',
            fn (): PaymentCheckoutOutcome|Refusal => $this->inner->completeCheckout($completion),
            static fn (mixed $answer): bool => $answer instanceof PaymentCheckoutOutcome
                && ($completion->amount->amount === 0 ? $answer->charge === null : self::answers($answer->charge, $completion->reference, $completion))
                && ($completion->saveMethod || $answer->savedMethod === null),
            keepLateAnswer: true,
        );
    }

    /**
     * Charge a saved method, guarded. Its late answer is kept.
     *
     * @param  PaymentChargeRequest  $request  The charge.
     */
    #[\Override]
    public function chargeSavedMethod(PaymentChargeRequest $request): PaymentCharge|Refusal
    {
        if (! $this->provider->can(PaymentProviderAbility::ChargesSavedMethod)) {
            return $this->undeclared(PaymentProviderAbility::ChargesSavedMethod);
        }

        return $this->guard->refuseActing($this->provider, 'paymentProvider.chargeSavedMethod') ?? $this->guard->call(
            $this->provider,
            'paymentProvider.chargeSavedMethod',
            fn (): PaymentCharge|Refusal => $this->inner->chargeSavedMethod($request),
            static fn (mixed $answer): bool => $answer instanceof PaymentCharge && $answer->captured && self::answers($answer, $request->reference, $request),
            keepLateAnswer: true,
        );
    }

    /**
     * Give back all or part of a charge, guarded, of a provider that is history only too. Its late answer
     * is kept.
     *
     * @param  PaymentRefundRequest  $request  The refund.
     */
    #[\Override]
    public function refund(PaymentRefundRequest $request): PaymentRefund|Refusal
    {
        if ($request->isPartial() && ! $this->provider->can(PaymentProviderAbility::RefundsInPart)) {
            return $this->undeclared(PaymentProviderAbility::RefundsInPart);
        }

        return $this->guard->call(
            $this->provider,
            'paymentProvider.refund',
            fn (): PaymentRefund|Refusal => $this->inner->refund($request),
            static fn (mixed $answer): bool => $answer instanceof PaymentRefund && $answer->reference === $request->reference && PaymentFields::same($answer->amount, $request->amount),
            keepLateAnswer: true,
        );
    }

    /**
     * Remove a saved method, guarded. Its late answer is kept.
     *
     * @param  string  $token  The saved method's token.
     */
    #[\Override]
    public function removeMethod(#[\SensitiveParameter] string $token): true|Refusal
    {
        return $this->guard->refuseActing($this->provider, 'paymentProvider.removeMethod') ?? $this->guard->call(
            $this->provider,
            'paymentProvider.removeMethod',
            fn (): true|Refusal => $this->inner->removeMethod($token),
            static fn (mixed $answer): bool => $answer === true,
            keepLateAnswer: true,
        );
    }

    /**
     * Read a charge by the system's own id, guarded, of a provider that is history only too.
     *
     * @param  string  $reference  The system's own id for the charge.
     */
    #[\Override]
    public function readCharge(string $reference): PaymentCharge|Refusal|null
    {
        return $this->guard->call(
            $this->provider,
            'paymentProvider.readCharge',
            fn (): PaymentCharge|Refusal|null => $this->inner->readCharge($reference),
            static fn (mixed $answer): bool => $answer === null || ($answer instanceof PaymentCharge && $answer->reference === $reference),
        );
    }

    /**
     * Read a page of the saved methods in the account, guarded.
     *
     * @param  PaymentPageRequest  $request  Which page.
     *
     * @throws \LogicException When the provider does not declare that it adopts saved methods.
     */
    #[\Override]
    public function listSavedMethods(PaymentPageRequest $request): PaymentMethodPage|Refusal
    {
        $inner = $this->demand(PaymentProviderAbility::AdoptsSavedMethods, PaymentMethodAdopter::class);

        return $this->guard->call(
            $this->provider,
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
    #[\Override]
    public function authorize(PaymentChargeRequest $request): PaymentCharge|Refusal
    {
        $inner = $this->demand(PaymentProviderAbility::AuthorizesWithoutCapture, PaymentAuthorizer::class);

        return $this->guard->refuseActing($this->provider, 'paymentProvider.authorize') ?? $this->guard->call(
            $this->provider,
            'paymentProvider.authorize',
            static fn (): PaymentCharge|Refusal => $inner->authorize($request),
            static fn (mixed $answer): bool => $answer instanceof PaymentCharge && ($answer->outcome === PaymentOutcome::Failed || ! $answer->captured) && self::answers($answer, $request->reference, $request),
            keepLateAnswer: true,
        );
    }

    /**
     * Take what was held, guarded. Its late answer is kept.
     *
     * @param  PaymentCaptureRequest  $request  What to take.
     *
     * @throws \LogicException When the provider does not declare that it authorizes without capturing.
     */
    #[\Override]
    public function capture(PaymentCaptureRequest $request): PaymentCharge|Refusal
    {
        $inner = $this->demand(PaymentProviderAbility::AuthorizesWithoutCapture, PaymentAuthorizer::class);

        return $this->guard->refuseActing($this->provider, 'paymentProvider.capture') ?? $this->guard->call(
            $this->provider,
            'paymentProvider.capture',
            static fn (): PaymentCharge|Refusal => $inner->capture($request),
            static fn (mixed $answer): bool => $answer instanceof PaymentCharge && $answer->captured && $answer->reference === $request->reference && PaymentFields::same($answer->amount, $request->amount),
            keepLateAnswer: true,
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
    #[\Override]
    public function release(string $reference, string $providerReference): true|Refusal
    {
        $inner = $this->demand(PaymentProviderAbility::AuthorizesWithoutCapture, PaymentAuthorizer::class);

        return $this->guard->refuseActing($this->provider, 'paymentProvider.release') ?? $this->guard->call(
            $this->provider,
            'paymentProvider.release',
            static fn (): true|Refusal => $inner->release($reference, $providerReference),
            static fn (mixed $answer): bool => $answer === true,
            keepLateAnswer: true,
        );
    }

    /**
     * Read a method handed over from another company, guarded.
     *
     * @param  string  $token  Its token here.
     *
     * @throws \LogicException When the provider does not declare that it receives handed-over methods.
     */
    #[\Override]
    public function readHandedOverMethod(#[\SensitiveParameter] string $token): PaymentSavedMethod|Refusal|null
    {
        $inner = $this->demand(PaymentProviderAbility::ReceivesHandedOverMethods, PaymentMethodReceiver::class);

        return $this->guard->call(
            $this->provider,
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
    #[\Override]
    public function readSettlements(PaymentPeriodRequest $request): PaymentSettlementPage|Refusal
    {
        $inner = $this->demand(PaymentProviderAbility::ReportsSettlements, PaymentSettlementReporter::class);

        return $this->guard->call(
            $this->provider,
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
    #[\Override]
    public function readOutsidePayments(PaymentPeriodRequest $request): PaymentOutsidePage|Refusal
    {
        $inner = $this->demand(PaymentProviderAbility::ReportsOutsidePayments, PaymentOutsideReporter::class);

        return $this->guard->call(
            $this->provider,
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
    #[\Override]
    public function endSubscription(string $subscriptionKey): true|Refusal
    {
        $inner = $this->demand(PaymentProviderAbility::EndsSubscriptions, PaymentSubscriptionEnder::class);

        return $this->guard->refuseActing($this->provider, 'paymentProvider.endSubscription') ?? $this->guard->call(
            $this->provider,
            'paymentProvider.endSubscription',
            static fn (): true|Refusal => $inner->endSubscription($subscriptionKey),
            static fn (mixed $answer): bool => $answer === true,
            keepLateAnswer: true,
        );
    }

    /**
     * Whether a charge answers the request it was asked for: the same reference and the same amount.
     *
     * @param  ?PaymentCharge  $charge  The charge answered.
     * @param  string  $reference  The system's own id it was asked under.
     * @param  PaymentChargeRequest|PaymentCheckoutCompletion  $request  What was asked.
     */
    private static function answers(?PaymentCharge $charge, string $reference, PaymentChargeRequest|PaymentCheckoutCompletion $request): bool
    {
        return $charge !== null && $charge->reference === $reference && PaymentFields::same($charge->amount, $request->amount);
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
