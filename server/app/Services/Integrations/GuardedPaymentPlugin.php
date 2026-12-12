<?php

declare(strict_types=1);

namespace App\Services\Integrations;

use App\Contracts\Capabilities\ExternalCharge;
use App\Contracts\Capabilities\ExternalCharges;
use App\Contracts\Capabilities\ExternalPaymentPage;
use App\Contracts\Capabilities\ExternalPaymentReports;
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
use App\Contracts\Capabilities\PaymentRefund;
use App\Contracts\Capabilities\PaymentRefundRequest;
use App\Contracts\Capabilities\PaymentResultUnknown;
use App\Contracts\Capabilities\PaymentSettlementPage;
use App\Contracts\Capabilities\PaymentSubscriptionPaymentPage;
use App\Contracts\Capabilities\PaymentTransactionPage;
use App\Contracts\Capabilities\SavedMethodImport;
use App\Contracts\Capabilities\SavedMethodListing;
use App\Contracts\Capabilities\SavedPaymentMethod;
use App\Contracts\Capabilities\SelfTestOutcome;
use App\Contracts\Capabilities\SettlementReports;
use App\Contracts\Capabilities\SubscriptionCancellation;
use App\Contracts\Capabilities\SubscriptionPaymentReports;
use App\Contracts\Capabilities\TransactionReports;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\PaymentAbility;
use App\Enums\Integrations\PaymentOutcome;
use App\Enums\Integrations\PaymentPresentationType;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Integrations\PaymentFields;
use App\Support\Refusal;
use Psr\Log\LoggerInterface;

/**
 * A payment plugin as the core is handed it (docs/design.md INT-11, section 8.2): the one wrapper the
 * registry hands out, and every call goes through the guard. It carries every call of the contract and of
 * the abilities that add calls, in the core's own answers: it is not itself a plugin, since it answers
 * what no plugin may.
 *
 * A call whose answer says the payment company acted (a charge, a completed checkout, a refund, a removed
 * method, and likewise an authorization, a capture, a release and an ended subscription) asks the guard
 * to keep its answer when it comes after the time limit: its fault is recorded and the answer is passed
 * on, so what the company did is recorded and never done twice. When such a call was put to the plugin
 * and no answer the contract allows came back (it threw, it was late with nothing usable, it answered
 * nonsense), the money may have moved, and the call answers {@see PaymentResultUnknown}, never a
 * refusal: a refusal says nothing was done, and comes only from the plugin itself, for a call it did
 * not carry out, or from this wrapper, before the plugin is asked. Beginning a checkout moves nothing,
 * so a late answer to it is not used, a fault there is the core's `unavailable`, and a checkout begun at
 * the payment company runs out there.
 *
 * It refuses before the plugin is asked what its manifest does not let it do: a charge to a
 * saved method without {@see PaymentAbility::ChargesPaymentMethods}, a part refund without
 * {@see PaymentAbility::RefundsInPart}, a refund of a charge made elsewhere without
 * {@see PaymentAbility::RefundsExternalCharges}, a checkout that sends the payer away and gives no way
 * back, a payer's entry that {@see PaymentCheckoutCompletion::refusalOfEntry()} refuses, as one that holds
 * what could be a card's number (PAY-1), which it says at warning with the plugin's name and the
 * checkout's reference and never the entry, a reference that is not the system's own and a token that is
 * not a saved method's (SEC-10). A call of an ability the plugin does not declare is never made: the
 * core asks first. A throw of the guard itself after the plugin was asked is an outcome not known too.
 *
 * An answer is held to what was asked, so one that names another charge, another amount, a method nobody
 * asked to save, a checkout's charge that was only held, or more than its manifest lets a checkout page
 * allow is nonsense, recorded as a fault: a presentation of the type the manifest presents, whose hosts
 * are among the manifest's under each directive, whose redirect goes to a host the manifest names, and
 * which carries the value of none of the plugin's secret settings. The read that settles an outcome
 * not known ({@see settleCharge()}) holds the charge it reads to what was asked in the same way, so the
 * charge a call could not answer is never handed on by the read. A plugin's own words are held on every
 * call, its own test included ({@see PaymentPluginWords}): a refusal keeps its code with fixed words in
 * place of words that are not short plain text, and the message of a contract exception it throws is
 * replaced by fixed words before the fault record and the log see it (LOG-3).
 */
final readonly class GuardedPaymentPlugin
{
    /**
     * @param  PluginGuard  $guard  The boundary.
     * @param  InstalledPlugin  $plugin  Which plugin it is.
     * @param  PaymentInterface  $inner  The plugin itself.
     * @param  LoggerInterface  $log  The log.
     * @param  PaymentPluginWords  $words  Holds the plugin's own words on every call.
     * @param  list<string>  $secrets  The values of its secret settings, which nothing it hands a payer's browser carries.
     */
    public function __construct(
        private PluginGuard $guard,
        private InstalledPlugin $plugin,
        private PaymentInterface $inner,
        private LoggerInterface $log,
        private PaymentPluginWords $words,
        #[\SensitiveParameter] private array $secrets = [],
    ) {}

    /**
     * Which plugin it is, for what it declares and its name.
     */
    public function plugin(): InstalledPlugin
    {
        return $this->plugin;
    }

    /**
     * The plugin's own test, guarded.
     */
    public function selfTest(): SelfTestOutcome|Refusal
    {
        /** @var SelfTestOutcome|Refusal */
        return $this->asked('paymentInterface.selfTest', fn (): SelfTestOutcome|Refusal => $this->inner->selfTest(), static fn (mixed $answer): bool => $answer instanceof SelfTestOutcome);
    }

    /**
     * Begin a checkout, guarded. Its late answer is not used, and a fault is the core's `unavailable`.
     *
     * @param  PaymentCheckoutRequest  $request  What it is for.
     */
    public function createCheckout(PaymentCheckoutRequest $request): PaymentCheckout|Refusal
    {
        $presents = $this->plugin->manifest->presents;
        if ($presents === PaymentPresentationType::Redirect && ! $request->givesReturn()) {
            return new Refusal(RefusalCode::InvalidArgument, "The {$this->plugin->name()} plugin sends the payer away, and was given no address to send them back to.", 'A checkout of a plugin that presents redirect gives its return and cancel addresses and its state.');
        }

        /** @var PaymentCheckout|Refusal */
        return $this->asked(
            'paymentInterface.createCheckout',
            fn (): PaymentCheckout|Refusal => $this->inner->createCheckout($request),
            fn (mixed $answer): bool => $answer instanceof PaymentCheckout && $this->presentable($answer),
        );
    }

    /**
     * Complete a checkout, guarded. Its late answer is kept.
     *
     * @param  PaymentCheckoutCompletion  $completion  The checkout as begun, and the payer's entry.
     */
    public function completeCheckout(PaymentCheckoutCompletion $completion): PaymentCheckoutResult|PaymentResultUnknown|Refusal
    {
        $entryRefused = PaymentCheckoutCompletion::refusalOfEntry($completion->entry);
        if ($entryRefused !== null) {
            $this->log->warning('A payer\'s entry that holds what could be a card number was refused', ['plugin' => $this->plugin->name(), 'reference' => $completion->referenceId]);

            return $entryRefused;
        }

        /** @var PaymentCheckoutResult|PaymentResultUnknown|Refusal */
        return $this->acting(
            'paymentInterface.completeCheckout',
            fn (): PaymentCheckoutResult|Refusal => $this->inner->completeCheckout($completion),
            static fn (mixed $answer): bool => $answer instanceof PaymentCheckoutResult
                && ($completion->amount->amount === 0 ? $answer->charge === null : self::takes($answer->charge, $completion->referenceId, $completion))
                && ($completion->saveMethod || $answer->savedMethod === null),
        );
    }

    /**
     * Charge a saved method, guarded. Its late answer is kept.
     *
     * @param  PaymentChargeRequest  $request  The charge.
     */
    public function chargePaymentMethod(PaymentChargeRequest $request): PaymentCharge|PaymentResultUnknown|Refusal
    {
        if (! $this->plugin->can(PaymentAbility::ChargesPaymentMethods)) {
            return $this->undeclared(PaymentAbility::ChargesPaymentMethods);
        }
        if (! SavedPaymentMethod::isToken($request->methodToken)) {
            return self::notAToken();
        }

        /** @var PaymentCharge|PaymentResultUnknown|Refusal */
        return $this->acting(
            'paymentInterface.chargePaymentMethod',
            fn (): PaymentCharge|Refusal => $this->inner->chargePaymentMethod($request),
            static fn (mixed $answer): bool => $answer instanceof PaymentCharge && self::takes($answer, $request->referenceId, $request),
        );
    }

    /**
     * Give back all or part of a charge, guarded: one made elsewhere only of a plugin that declares it
     * refunds such a charge. Its late answer is kept.
     *
     * @param  PaymentRefundRequest  $request  The refund.
     */
    public function refund(PaymentRefundRequest $request): PaymentRefund|PaymentResultUnknown|Refusal
    {
        if ($request->isPartial() && ! $this->plugin->can(PaymentAbility::RefundsInPart)) {
            return $this->undeclared(PaymentAbility::RefundsInPart);
        }
        if ($request->externalCharge && ! $this->plugin->can(PaymentAbility::RefundsExternalCharges)) {
            return $this->undeclared(PaymentAbility::RefundsExternalCharges);
        }

        /** @var PaymentRefund|PaymentResultUnknown|Refusal */
        return $this->acting(
            'paymentInterface.refund',
            fn (): PaymentRefund|Refusal => $this->inner->refund($request),
            static fn (mixed $answer): bool => $answer instanceof PaymentRefund && $answer->referenceId === $request->referenceId && PaymentFields::same($answer->amount, $request->amount),
        );
    }

    /**
     * Remove a saved method, guarded. Its late answer is kept.
     *
     * @param  string  $token  The saved method's token.
     */
    public function deletePaymentMethod(#[\SensitiveParameter] string $token): true|PaymentResultUnknown|Refusal
    {
        if (! SavedPaymentMethod::isToken($token)) {
            return self::notAToken();
        }

        /** @var true|PaymentResultUnknown|Refusal */
        return $this->acting(
            'paymentInterface.deletePaymentMethod',
            fn (): true|Refusal => $this->inner->deletePaymentMethod($token),
            static fn (mixed $answer): bool => $answer === true,
        );
    }

    /**
     * Read a charge by the system's own id, guarded.
     *
     * @param  string  $referenceId  The system's own id for the charge.
     */
    public function getCharge(string $referenceId): PaymentCharge|Refusal|null
    {
        if (! PaymentFields::isReference($referenceId)) {
            return self::notAReference();
        }

        /** @var PaymentCharge|Refusal|null */
        return $this->asked(
            'paymentInterface.getCharge',
            fn (): PaymentCharge|Refusal|null => $this->inner->getCharge($referenceId),
            static fn (mixed $answer): bool => $answer === null || ($answer instanceof PaymentCharge && $answer->referenceId === $referenceId),
        );
    }

    /**
     * Read the charge of a call whose outcome is not known, to settle it (PAY-16), guarded. The charge
     * read is held to what was asked as the call's own answer is: one under the same reference for
     * another amount, or a checkout's charge only held, settles nothing, and is answered as not known again, with its fault recorded.
     *
     * @param  PaymentChargeRequest|PaymentCheckoutCompletion  $asked  The charge or the completion whose outcome is not known.
     * @return PaymentCharge|PaymentResultUnknown|Refusal|null The charge as it stands; null when the payment company
     *                                                         has none under that reference; a refusal
     *                                                         with code `unavailable` when it cannot be asked now.
     */
    public function settleCharge(PaymentChargeRequest|PaymentCheckoutCompletion $asked): PaymentCharge|PaymentResultUnknown|Refusal|null
    {
        $reference = $asked->referenceId;
        $called = false;
        $own = null;
        $answer = $this->guard->call(
            $this->plugin,
            'paymentInterface.getCharge',
            $this->held('paymentInterface.getCharge', fn (): PaymentCharge|Refusal|null => $this->inner->getCharge($reference), $called, $own),
            static fn (mixed $answer): bool => $answer === null || ($answer instanceof PaymentCharge && self::takes($answer, $reference, $asked)),
        );

        /** @var PaymentCharge|PaymentResultUnknown|Refusal|null */
        return $own instanceof PaymentCharge && $answer !== $own ? new PaymentResultUnknown('paymentInterface.getCharge') : $answer;
    }

    /**
     * Read a page of the saved methods in the account, guarded.
     *
     * @param  PaymentPageRequest  $request  Which page.
     *
     * @throws \LogicException When the plugin does not declare that it adopts saved methods.
     */
    public function listSavedMethods(PaymentPageRequest $request): PaymentMethodPage|Refusal
    {
        $inner = $this->demand(PaymentAbility::ListsSavedMethods, SavedMethodListing::class);

        /** @var PaymentMethodPage|Refusal */
        return $this->asked(
            'paymentInterface.listSavedMethods',
            static fn (): PaymentMethodPage|Refusal => $inner->listSavedMethods($request),
            static fn (mixed $answer): bool => $answer instanceof PaymentMethodPage && count($answer->methods) <= $request->limit,
        );
    }

    /**
     * Hold an amount on a saved method, guarded. Its late answer is kept.
     *
     * @param  PaymentChargeRequest  $request  The charge to hold.
     *
     * @throws \LogicException When the plugin does not declare that it authorizes without capturing.
     */
    public function authorize(PaymentChargeRequest $request): PaymentCharge|PaymentResultUnknown|Refusal
    {
        $inner = $this->demand(PaymentAbility::AuthorizesWithoutCapture, PaymentAuthorization::class);

        /** @var PaymentCharge|PaymentResultUnknown|Refusal */
        return $this->acting(
            'paymentInterface.authorize',
            static fn (): PaymentCharge|Refusal => $inner->authorize($request),
            static fn (mixed $answer): bool => $answer instanceof PaymentCharge && ($answer->outcome === PaymentOutcome::Failed || ! $answer->captured)
                && $answer->referenceId === $request->referenceId && PaymentFields::same($answer->amount, $request->amount),
        );
    }

    /**
     * Take what was held, guarded. Its late answer is kept.
     *
     * @param  PaymentCaptureRequest  $request  What to take.
     *
     * @throws \LogicException When the plugin does not declare that it authorizes without capturing.
     */
    public function capture(PaymentCaptureRequest $request): PaymentCharge|PaymentResultUnknown|Refusal
    {
        $inner = $this->demand(PaymentAbility::AuthorizesWithoutCapture, PaymentAuthorization::class);

        /** @var PaymentCharge|PaymentResultUnknown|Refusal */
        return $this->acting(
            'paymentInterface.capture',
            static fn (): PaymentCharge|Refusal => $inner->capture($request),
            static fn (mixed $answer): bool => $answer instanceof PaymentCharge && $answer->captured && $answer->referenceId === $request->referenceId && PaymentFields::same($answer->amount, $request->amount),
        );
    }

    /**
     * Let a hold go, guarded. Its late answer is kept.
     *
     * @param  string  $referenceId  The system's own id for the charge that was held.
     * @param  string  $providerReference  The payment company's own id for the hold.
     *
     * @throws \LogicException When the plugin does not declare that it authorizes without capturing.
     */
    public function void(string $referenceId, string $providerReference): true|PaymentResultUnknown|Refusal
    {
        $inner = $this->demand(PaymentAbility::AuthorizesWithoutCapture, PaymentAuthorization::class);
        if (! PaymentFields::isReference($referenceId)) {
            return self::notAReference();
        }
        if (! PaymentFields::isProviderRecordId($providerReference)) {
            return new Refusal(RefusalCode::InvalidArgument, 'That hold cannot be released.', 'A hold is named by the payment company\'s own id for it, in printable characters.');
        }

        /** @var true|PaymentResultUnknown|Refusal */
        return $this->acting(
            'paymentInterface.void',
            static fn (): true|Refusal => $inner->void($referenceId, $providerReference),
            static fn (mixed $answer): bool => $answer === true,
        );
    }

    /**
     * Read a method handed over from another company, guarded.
     *
     * @param  string  $token  Its token here.
     *
     * @throws \LogicException When the plugin does not declare that it receives handed-over methods.
     */
    public function getImportedMethod(#[\SensitiveParameter] string $token): SavedPaymentMethod|Refusal|null
    {
        $inner = $this->demand(PaymentAbility::ImportsSavedMethods, SavedMethodImport::class);
        if (! SavedPaymentMethod::isToken($token)) {
            return self::notAToken();
        }

        /** @var SavedPaymentMethod|Refusal|null */
        return $this->asked(
            'paymentInterface.getImportedMethod',
            static fn (): SavedPaymentMethod|Refusal|null => $inner->getImportedMethod($token),
            static fn (mixed $answer): bool => $answer === null || ($answer instanceof SavedPaymentMethod && $answer->token === $token),
        );
    }

    /**
     * Read a page of payouts, guarded.
     *
     * @param  PaymentPeriodRequest  $request  The period and the page.
     *
     * @throws \LogicException When the plugin does not declare that it reports settlements.
     */
    public function listSettlements(PaymentPeriodRequest $request): PaymentSettlementPage|Refusal
    {
        $inner = $this->demand(PaymentAbility::ReportsSettlements, SettlementReports::class);

        /** @var PaymentSettlementPage|Refusal */
        return $this->asked(
            'paymentInterface.listSettlements',
            static fn (): PaymentSettlementPage|Refusal => $inner->listSettlements($request),
            static fn (mixed $answer): bool => $answer instanceof PaymentSettlementPage && count($answer->settlements) <= $request->page->limit,
        );
    }

    /**
     * Read a page of payments taken outside this system, guarded.
     *
     * @param  PaymentPeriodRequest  $request  The period and the page.
     *
     * @throws \LogicException When the plugin does not declare that it reports outside payments.
     */
    public function listExternalPayments(PaymentPeriodRequest $request): ExternalPaymentPage|Refusal
    {
        $inner = $this->demand(PaymentAbility::ReportsExternalPayments, ExternalPaymentReports::class);

        /** @var ExternalPaymentPage|Refusal */
        return $this->asked(
            'paymentInterface.listExternalPayments',
            static fn (): ExternalPaymentPage|Refusal => $inner->listExternalPayments($request),
            static fn (mixed $answer): bool => $answer instanceof ExternalPaymentPage && count($answer->payments) <= $request->page->limit,
        );
    }

    /**
     * Read a page of the charges and refunds a payment company made, one by one, guarded. It is handed as
     * every read is, to the plugin that holds the records while it is on.
     *
     * @param  PaymentPeriodRequest  $request  The period and the page.
     *
     * @throws \LogicException When the plugin does not declare that it reports its transactions.
     */
    public function listTransactions(PaymentPeriodRequest $request): PaymentTransactionPage|Refusal
    {
        $inner = $this->demand(PaymentAbility::ReportsTransactions, TransactionReports::class);

        /** @var PaymentTransactionPage|Refusal */
        return $this->asked(
            'paymentInterface.listTransactions',
            static fn (): PaymentTransactionPage|Refusal => $inner->listTransactions($request),
            static fn (mixed $answer): bool => $answer instanceof PaymentTransactionPage && count($answer->transactions) <= $request->page->limit,
        );
    }

    /**
     * Read a page of the payments a payment company took for the subscriptions it runs itself, guarded. It
     * is handed as every read is, to the plugin that holds the records while it is on.
     *
     * @param  PaymentPeriodRequest  $request  The period and the page.
     *
     * @throws \LogicException When the plugin does not declare that it reads subscription payments.
     */
    public function listSubscriptionPayments(PaymentPeriodRequest $request): PaymentSubscriptionPaymentPage|Refusal
    {
        $inner = $this->demand(PaymentAbility::ReadsSubscriptionPayments, SubscriptionPaymentReports::class);

        /** @var PaymentSubscriptionPaymentPage|Refusal */
        return $this->asked(
            'paymentInterface.listSubscriptionPayments',
            static fn (): PaymentSubscriptionPaymentPage|Refusal => $inner->listSubscriptionPayments($request),
            static fn (mixed $answer): bool => $answer instanceof PaymentSubscriptionPaymentPage && count($answer->payments) <= $request->page->limit,
        );
    }

    /**
     * Read a charge the payment company made before this system, by the company's own id, guarded. It is
     * handed as a refund is, to the plugin of the company that made the charge, while it is on.
     *
     * @param  string  $providerReference  The payment company's own id for the charge.
     *
     * @throws \LogicException When the plugin does not declare that it refunds charges made elsewhere.
     */
    public function getExternalCharge(string $providerReference): ExternalCharge|Refusal|null
    {
        $inner = $this->demand(PaymentAbility::RefundsExternalCharges, ExternalCharges::class);

        /** @var ExternalCharge|Refusal|null */
        return $this->asked(
            'paymentInterface.getExternalCharge',
            static fn (): ExternalCharge|Refusal|null => $inner->getExternalCharge($providerReference),
            static fn (mixed $answer): bool => $answer === null || ($answer instanceof ExternalCharge && $answer->providerReference === $providerReference),
        );
    }

    /**
     * End a subscription a payment company runs, guarded. Its late answer is kept.
     *
     * @param  string  $subscriptionKey  The payment company's own id for the subscription.
     *
     * @throws \LogicException When the plugin does not declare that it ends subscriptions.
     */
    public function cancelSubscription(string $subscriptionKey): true|PaymentResultUnknown|Refusal
    {
        $inner = $this->demand(PaymentAbility::CancelsSubscriptions, SubscriptionCancellation::class);

        /** @var true|PaymentResultUnknown|Refusal */
        return $this->acting(
            'paymentInterface.cancelSubscription',
            static fn (): true|Refusal => $inner->cancelSubscription($subscriptionKey),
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
        return $charge !== null && $charge->captured && $charge->referenceId === $reference && PaymentFields::same($charge->amount, $request->amount);
    }

    /**
     * Whether a checkout's beginning may be shown as it is: of the type the manifest presents, within the
     * hosts it declares, sending a payer away only to a host it names, and carrying none of its secrets.
     *
     * @param  PaymentCheckout  $start  The beginning.
     */
    private function presentable(PaymentCheckout $start): bool
    {
        $presentation = $start->presentation;
        $manifest = $this->plugin->manifest;
        if ($presentation->type !== $manifest->presents || ! $presentation->hosts->within($manifest->checkoutHosts)) {
            return false;
        }
        if ($presentation->type === PaymentPresentationType::Redirect) {
            $host = parse_url((string) $presentation->url, PHP_URL_HOST);
            if (! is_string($host) || ! PaymentCheckoutHosts::allows(strtolower($host), $manifest->redirectHosts)) {
                return false;
            }
        }
        $shown = [...$presentation->scripts, (string) $presentation->url, (string) $presentation->nonceAttribute];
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
     * Put a call that acts to the plugin, keeping its late answer: what it answered, a refusal made
     * before it was asked or that it gave itself, or, when it was asked and nothing usable came back,
     * {@see PaymentResultUnknown}.
     *
     * @param  string  $action  What it is asked to do, as `paymentInterface.<call>`.
     * @param  \Closure(): mixed  $call  The call.
     * @param  \Closure(mixed): bool  $allowed  Whether a value is an answer its contract allows.
     */
    private function acting(string $action, \Closure $call, \Closure $allowed): mixed
    {
        $asked = false;
        $own = null;
        try {
            $answer = $this->guard->call($this->plugin, $action, $this->held($action, $call, $asked, $own), $allowed, keepLateAnswer: true);
        } catch (\Throwable $thrown) {
            if (! $asked) {
                throw $thrown;
            }
            // The guard itself failed after the plugin was asked (its fault could not be written, or its
            // savepoint could not be let go), so what the plugin did is not known.
            $this->log->error('A payment call\'s guard failed after the plugin was asked', ['plugin' => $this->plugin->name(), 'action' => $action, 'thrown' => $thrown::class]);

            return new PaymentResultUnknown($action);
        }

        return $asked && $answer instanceof Refusal && $answer !== $own ? new PaymentResultUnknown($action) : $answer;
    }

    /**
     * Put a call that does not act to the plugin: what it answered, or a refusal, the core's
     * `unavailable` for a fault.
     *
     * @param  string  $action  What it is asked to do, as `paymentInterface.<call>`.
     * @param  \Closure(): mixed  $call  The call.
     * @param  \Closure(mixed): bool  $allowed  Whether a value is an answer its contract allows.
     */
    private function asked(string $action, \Closure $call, \Closure $allowed): mixed
    {
        $asked = false;
        $own = null;

        return $this->guard->call($this->plugin, $action, $this->held($action, $call, $asked, $own), $allowed);
    }

    /**
     * The call as the guard makes it: it notes that the plugin was asked and what it answered, with its
     * own words held ({@see PaymentPluginWords}), so a refusal it gives keeps its code.
     *
     * @param  string  $action  What it is asked to do, as `paymentInterface.<call>`.
     * @param  \Closure(): mixed  $call  The call.
     * @param  bool  $asked  Set once the plugin is asked.
     * @param  object|bool|null  $own  Set to what the plugin answered, its words held: a value, true, or none.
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
     * The refusal of a call that names a saved method by what cannot be a token, a card number included,
     * made before the plugin is asked.
     */
    private static function notAToken(): Refusal
    {
        return new Refusal(RefusalCode::InvalidArgument, 'That saved payment method cannot be used.', 'A saved method is named by its token: 1 to '.SavedPaymentMethod::TOKEN_MAX_LENGTH.' printable characters, no space and no card number (PAY-1).');
    }

    /**
     * The refusal of a call that names a charge by what cannot be the system's own id for it, a counter
     * or a card number included, made before the plugin is asked (SEC-10).
     */
    private static function notAReference(): Refusal
    {
        return new Refusal(RefusalCode::InvalidArgument, 'That payment cannot be looked up.', 'A charge is named by the system\'s own id for it: '.PaymentFields::REFERENCE_MIN_LENGTH.' to '.PaymentFields::REFERENCE_MAX_LENGTH.' letters, digits and . _ : -, never digits alone and never a card number.');
    }

    /**
     * The refusal of a call of the contract that the plugin's manifest does not declare it can take.
     *
     * @param  PaymentAbility  $ability  The ability it would need.
     */
    private function undeclared(PaymentAbility $ability): Refusal
    {
        return new Refusal(
            RefusalCode::InvalidArgument,
            "The {$this->plugin->name()} plugin does not do that.",
            "The plugin does not declare {$ability->value}; ask what it declares before relying on it (INT-4).",
        );
    }

    /**
     * The plugin as the PHP interface of an ability's calls, stopping a call to an ability it does not
     * declare: the core asks before it relies on one.
     *
     * @template TAbility of object
     *
     * @param  PaymentAbility  $ability  The ability.
     * @param  class-string<TAbility>  $interface  The PHP interface of its calls.
     * @return TAbility
     *
     * @throws \LogicException When it is not declared, or the plugin does not implement the ability's PHP interface.
     */
    private function demand(PaymentAbility $ability, string $interface): object
    {
        if (! $this->plugin->can($ability) || ! $this->inner instanceof $interface) {
            throw new \LogicException("The plugin {$this->plugin->name()} does not declare {$ability->value}; ask before relying on it.");
        }

        return $this->inner;
    }
}
