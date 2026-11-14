<?php

declare(strict_types=1);

namespace Plugins\Square;

use App\Contracts\Capabilities\CallProof;
use App\Contracts\Capabilities\IncomingCall;
use App\Contracts\Capabilities\PaymentCharge;
use App\Contracts\Capabilities\PaymentChargeRequest;
use App\Contracts\Capabilities\PaymentCheckoutCompletion;
use App\Contracts\Capabilities\PaymentCheckoutHosts;
use App\Contracts\Capabilities\PaymentCheckoutOutcome;
use App\Contracts\Capabilities\PaymentCheckoutRequest;
use App\Contracts\Capabilities\PaymentCheckoutStart;
use App\Contracts\Capabilities\PaymentInterface;
use App\Contracts\Capabilities\PaymentOutsidePage;
use App\Contracts\Capabilities\PaymentOutsideReporter;
use App\Contracts\Capabilities\PaymentPeriodRequest;
use App\Contracts\Capabilities\PaymentPresentation;
use App\Contracts\Capabilities\PaymentRefund;
use App\Contracts\Capabilities\PaymentRefundRequest;
use App\Contracts\Capabilities\PaymentSavedMethod;
use App\Contracts\Capabilities\PaymentSettlementPage;
use App\Contracts\Capabilities\PaymentSettlementReporter;
use App\Contracts\Capabilities\PluginCache;
use App\Contracts\Capabilities\PluginContext;
use App\Contracts\Capabilities\PluginFailure;
use App\Contracts\Capabilities\PluginNonsense;
use App\Contracts\Capabilities\PluginTimedOut;
use App\Contracts\Capabilities\ProcessedCall;
use App\Contracts\Capabilities\SelfTestOutcome;
use App\Contracts\Capabilities\WebhookReceiver;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\PaymentFailureReason;
use App\Enums\Integrations\PaymentOutcome;
use App\Support\Memberships\Money;
use App\Support\Refusal;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * Payments through a Square seller account (docs/design.md section 8.2, section 8.9, PAY-61 to PAY-64,
 * D88): the third payment plugin, and the receiver of the notifications Square posts.
 *
 * Its checkout shows Square's own card fields, which its payment form loads from Square's host and which
 * hand back a single-use token; its own small script (`checkout.js`) mounts them and hands that token
 * over, so no card reaches the system. Square has no checkout of its own for its card fields, so a
 * checkout's id is this plugin's: a keyed digest of what the checkout was begun with, which the script
 * hands back beside the token, so a completion is made only of a checkout it began, as it was begun, from
 * that checkout's own entry. Completing a checkout charges the token first, and then saves the card on
 * file where asked: a customer is made for it, and the card is saved from the payment, or from the token
 * where nothing is charged. A customer that ends up holding no card is deleted, as it is when its card is
 * taken off file, so nothing of a payer is left in the seller's directory. A card that cannot be saved
 * after the charge was taken leaves the charge as taken, with no method saved and a warning in the log.
 * A saved card is charged later with no payer present; one it does not hold fails for good. Every call that acts carries Square's idempotency key, made from the system's own key and the
 * step, so a repeat answers as the first did and moves money once, and every payment carries the
 * system's own id as its `reference_id` ({@see SquareTerms::squareReference()}), so a charge whose answer
 * was lost is found again by that id ({@see readCharge()}), which always asks Square before it answers a
 * failure it remembers. A single-use token Square says was used is answered with the charge already made
 * under the reference where there is one, and refused only where there is none.
 *
 * It answers `unavailable` only where Square turned the call away undone, or it was never sent; an answer
 * that cannot say whether Square acted is thrown, so the core holds the outcome as unknown, and so is a
 * 2xx answer that carries no payment or refund, since Square took the call. It refunds in full and in
 * part, never past what is left of a payment, and only a payment of its own application that carries the
 * charge's reference; a refund Square will never make fails for good. It reads what Square paid out with its fees
 * ({@see SquareReading}), and reads the payments taken at the seller's register, each with the tax its
 * order collected and its customer where there is one; a payment this plugin made is marked with the
 * system's own reference, so it is never read in twice. Notifications are proven at the door
 * ({@see NotificationProof}) and translated into reports that processing answers: a payment of its own
 * application; a refund and a dispute of one, the payment each names read once from Square to tell; and
 * a card on file this application saved that Square updated or removed. What is about a payment taken at
 * the register is read in by the read of outside payments, and is reported here as nothing. Nothing of a
 * call's body, a card or a token is ever logged.
 */
final readonly class SquarePlugin implements PaymentInterface, PaymentOutsideReporter, PaymentSettlementReporter, WebhookReceiver
{
    /** Square's payment form, which loads the card fields. */
    public const string FORM_SCRIPT = 'https://web.squarecdn.com/v1/square.js';

    /** The sandbox's payment form. */
    public const string SANDBOX_FORM_SCRIPT = 'https://sandbox.web.squarecdn.com/v1/square.js';

    /** Where the fonts of Square's card fields load from, as Square's guide to a page's policy lists them. */
    private const array FONT_HOSTS = ['square-fonts-production-f.squarecdn.com', 'd1g145x70srn7h.cloudfront.net'];

    /** How long a payment's id is remembered under the system's reference, in seconds. */
    private const int REMEMBER_SECONDS = PluginCache::MAX_SECONDS;

    /** What a checkout's id begins with. */
    private const string CHECKOUT_PREFIX = 'sqco_';

    /**
     * How far back a charge whose id was lost is looked for, in days: a year, the range Square's list of
     * payments reads when it is given no beginning.
     */
    private const int LOOK_BACK_DAYS = 366;

    /** The most pages of payments read to find a charge whose id was lost; past it the look says so. */
    private const int LOOK_PAGES = 20;

    /**
     * @param  PluginContext  $context  Its settings and its own memory.
     * @param  SquareApi  $api  Square's API.
     * @param  NotificationProof  $proof  Proves a notification.
     * @param  SquareReading  $reading  Reads payouts and the register's payments.
     * @param  NotificationReport  $translation  Says what a notification reports.
     * @param  ClockInterface  $clock  The time now.
     * @param  LoggerInterface  $log  The log, which is given no card, token or body.
     */
    public function __construct(
        private PluginContext $context,
        private SquareApi $api,
        private NotificationProof $proof,
        private SquareReading $reading,
        private NotificationReport $translation,
        private ClockInterface $clock,
        private LoggerInterface $log,
    ) {}

    /**
     * Ask Square for the location payments are taken at, which proves the token and changes nothing, and
     * say what it is and what of the settings is not yet right. It fails when Square says it answered
     * under another API version than the one set.
     *
     * @throws PluginTimedOut When Square cannot be reached in time.
     * @throws PluginFailure When its answer is cut off past the size limit.
     */
    #[\Override]
    public function selfTest(): SelfTestOutcome
    {
        $settings = $this->settings();
        $refused = $settings->callRefusal();
        if ($refused !== null) {
            return new SelfTestOutcome(false, $refused->message);
        }
        $answer = $this->api->get(SquareApi::path('locations', (string) $settings->locationId), [], $settings);
        if ($answer instanceof Refusal) {
            return new SelfTestOutcome(false, $answer->message);
        }
        if (! $answer->succeeded()) {
            return new SelfTestOutcome(false, 'Square refused to show the location ('.$answer->describe().'). Check the access token, the location id and the sandbox setting.');
        }
        if ($answer->version !== null && $answer->version !== $settings->squareVersion) {
            return new SelfTestOutcome(false, 'Square answered under another API version than the one set. Set the version the plugin was written to, as its install names it.');
        }
        $location = $answer->object('location') ?? [];
        $capabilities = is_array($location['capabilities'] ?? null) ? $location['capabilities'] : [];
        $name = mb_substr((string) preg_replace('/[^\pL\pN .,&\'-]/u', '', SquareTerms::text($location, 'name') ?? ''), 0, 100);
        $detail = 'Square took the access token'.($settings->sandbox ? ', in the sandbox,' : '').' for the location '.($name === '' ? 'it names' : $name).'.';
        if (SquareTerms::text($location, 'status') !== 'ACTIVE' || ! in_array('CREDIT_CARD_PROCESSING', $capabilities, true)) {
            return new SelfTestOutcome(false, $detail.' The location is not active, or cannot take cards.');
        }
        if (! $settings->registerLocationsReadable) {
            $detail .= ' A register location set is not a location\'s id, and is not read.';
        }
        if ($answer->version === null) {
            $detail .= ' Square\'s answer did not name the API version it was made under.';
        }
        $notifications = $settings->notificationRefusal();

        return new SelfTestOutcome(true, $detail.($notifications === null ? '' : ' Notifications cannot be proven yet: '.$notifications));
    }

    /**
     * Begin a checkout on Square's card fields. Nothing is asked of Square: the fields are loaded by the
     * payer's browser, under the application and the location in the settings. The checkout's id is
     * handed to the script, which hands it back with the token.
     *
     * @param  PaymentCheckoutRequest  $request  What it is for.
     * @return PaymentCheckoutStart|Refusal A refusal with code `unavailable` for settings that are not complete.
     */
    #[\Override]
    public function beginCheckout(PaymentCheckoutRequest $request): PaymentCheckoutStart|Refusal
    {
        $settings = $this->settings();
        $refused = $settings->callRefusal();
        if ($refused !== null) {
            return $refused;
        }
        $checkout = self::checkoutId($request->reference, $request->amount, $request->saveMethod, $settings);
        $sandbox = $settings->sandbox;
        $formHost = $sandbox ? 'sandbox.web.squarecdn.com' : 'web.squarecdn.com';
        $hosts = new PaymentCheckoutHosts([$formHost], [$formHost], [$formHost, $sandbox ? 'pci-connect.squareupsandbox.com' : 'pci-connect.squareup.com'], [], [$formHost], self::FONT_HOSTS);
        $intent = $request->amount->amount === 0 ? 'STORE' : ($request->saveMethod ? 'CHARGE_AND_STORE' : 'CHARGE');

        return new PaymentCheckoutStart(PaymentPresentation::fields([$sandbox ? self::SANDBOX_FORM_SCRIPT : self::FORM_SCRIPT], $hosts, [
            'applicationId' => (string) $settings->applicationId,
            'locationId' => (string) $settings->locationId,
            'amount' => SquareTerms::amountText($request->amount),
            'currency' => $request->amount->currency,
            'intent' => $intent,
            'saveMethod' => $request->saveMethod,
            'checkout' => $checkout,
        ]), $checkout);
    }

    /**
     * Complete a checkout with the single-use token Square's fields gave: charge it, save the card, or
     * both. A repeat under the same key answers what the first did, through Square's own keys.
     *
     * @param  PaymentCheckoutCompletion  $completion  The checkout and what its fields gave.
     * @return PaymentCheckoutOutcome|Refusal A charge taken whose card could not then be saved is answered
     *                                        with no method; a refusal with code `malformed` for a
     *                                        checkout it did not begin, or began otherwise, an entry of
     *                                        another checkout, an entry that holds no token, or a token
     *                                        Square says ran out or was used with no charge under the
     *                                        reference; `unavailable` for settings that are not complete or
     *                                        Square turning the call away undone.
     *
     * @throws PluginTimedOut When Square cannot be reached in time.
     * @throws PluginFailure When its answer is cut off past the size limit.
     * @throws PluginNonsense When an answer is not of the form Square documents.
     */
    #[\Override]
    public function completeCheckout(PaymentCheckoutCompletion $completion): PaymentCheckoutOutcome|Refusal
    {
        $settings = $this->settings();
        $refused = $settings->callRefusal();
        if ($refused !== null) {
            return $refused;
        }
        $checkout = self::checkoutId($completion->reference, $completion->amount, $completion->saveMethod, $settings);
        $named = $completion->entry['checkout'] ?? null;
        if ($completion->companyReference === null || ! hash_equals($checkout, $completion->companyReference) || ! is_string($named) || ! hash_equals($checkout, $named)) {
            return new Refusal(RefusalCode::Malformed, 'That card entry is not for this payment. Start the payment again.', 'The completion is not of a checkout this plugin began, as it was begun, with that checkout\'s own entry.');
        }
        $source = $completion->entry['sourceId'] ?? null;
        if (! is_string($source) || preg_match('/^[A-Za-z0-9:_-]{1,500}$/', $source) !== 1) {
            return new Refusal(RefusalCode::Malformed, 'The card could not be read. Enter it again.', 'The entry holds no sourceId, the single-use token Square\'s card fields give.');
        }
        if ($completion->amount->amount === 0) {
            return $this->saveOnly($completion->reference, $source, $completion->idempotencyKey, $settings);
        }
        $charge = $this->pay($completion->reference, $completion->idempotencyKey, $source, null, $completion->amount, $completion->description, $settings);
        if ($charge instanceof Refusal || ! $completion->saveMethod || $charge->outcome === PaymentOutcome::Failed) {
            return $charge instanceof Refusal ? $charge : new PaymentCheckoutOutcome($charge);
        }

        return new PaymentCheckoutOutcome($charge, $this->keepAfterCharge($completion->reference, $charge, $completion->idempotencyKey, $settings));
    }

    /**
     * Charge a card on file, with the payer away.
     *
     * @param  PaymentChargeRequest  $request  The charge.
     * @return PaymentCharge|Refusal A failed charge that never works for a token this plugin did not
     *                               give, or a card Square no longer has on file; a refusal with code
     *                               `unavailable` for settings that are not complete or Square turning
     *                               the call away undone.
     *
     * @throws PluginTimedOut When Square cannot be reached in time.
     * @throws PluginFailure When its answer is cut off past the size limit.
     * @throws PluginNonsense When an answer is not of the form Square documents.
     */
    #[\Override]
    public function chargeSavedMethod(PaymentChargeRequest $request): PaymentCharge|Refusal
    {
        $settings = $this->settings();
        $refused = $settings->callRefusal();
        if ($refused !== null) {
            return $refused;
        }
        $parts = SquareTerms::tokenParts($request->methodToken);
        if ($parts === null) {
            return $this->neverWorks($request->reference, $request->amount, 'NOT_A_CARD_ON_FILE');
        }

        return $this->pay($request->reference, $request->idempotencyKey, $parts[1], $parts[0], $request->amount, $request->description, $settings, true);
    }

    /**
     * Give back all or part of a payment, under Square's key made from the system's. The payment is read
     * first, and only one this application made under the charge's reference is refunded: Square refunds
     * any payment of the seller's, so a register sale's id, or another charge's, is never given back from.
     * A refund Square has not yet settled is read again, so a repeat answers it as it now stands.
     *
     * @param  PaymentRefundRequest  $request  The refund.
     * @return PaymentRefund|Refusal A failed refund that never works for more than is left of the payment,
     *                               a payment too old or under dispute, or one the bank declined; a
     *                               refusal with code `notFound` for a payment Square does not have, or
     *                               one that is not the charge's; `unavailable` for settings that are not
     *                               complete or Square turning the call away undone.
     *
     * @throws PluginTimedOut When Square cannot be reached in time.
     * @throws PluginFailure When its answer is cut off past the size limit, or cannot say whether Square acted.
     * @throws PluginNonsense When an answer is not of the form Square documents, or Square took the
     *                        refund and answered none.
     */
    #[\Override]
    public function refund(PaymentRefundRequest $request): PaymentRefund|Refusal
    {
        $settings = $this->settings();
        $refused = $settings->callRefusal();
        if ($refused !== null) {
            return $refused;
        }
        $payment = $this->paymentOf($request->chargeCompanyReference, $settings);
        if ($payment instanceof Refusal) {
            return $payment;
        }
        if ($payment === null || ! SquareTerms::ownPayment($payment, $settings->applicationId) || SquareTerms::text($payment, 'reference_id') !== SquareTerms::squareReference($request->chargeReference)) {
            return self::noSuchPayment();
        }
        $answer = $this->api->post('refunds', [
            'idempotency_key' => SquareTerms::key('refund', $request->idempotencyKey),
            'payment_id' => $request->chargeCompanyReference,
            'amount_money' => SquareTerms::moneyBody($request->amount),
            'reason' => mb_substr('Refund '.$request->reference, 0, 192),
        ], $settings);
        if ($answer instanceof Refusal) {
            return $answer;
        }
        $refund = $answer->object('refund');
        if ($refund !== null) {
            return $this->refundNow(SquareTerms::refund($refund, $request->reference, $this->clock->now()), $settings);
        }
        if ($answer->succeeded()) {
            throw new PluginNonsense('Square took the refund and its answer carries no refund.');
        }
        $codes = $answer->errorCodes();
        if ($answer->status === 404 || in_array('NOT_FOUND', $codes, true)) {
            return self::noSuchPayment();
        }
        if (array_intersect($codes, SquareTerms::REFUND_NEVER_WORKS) !== []) {
            return new PaymentRefund($request->reference, null, PaymentOutcome::Failed, PaymentFailureReason::NeverWorks, $request->amount, $this->clock->now());
        }
        if (in_array('IDEMPOTENCY_KEY_REUSED', $codes, true)) {
            throw new PluginFailure('Square holds a refund under this key asked another way, and a refund cannot be read by the system\'s reference.');
        }

        return self::squareRefused('the refund', $answer);
    }

    /**
     * Take a card off file, and delete the customer it was kept under, who holds nothing else. A card
     * Square no longer has, or one already taken off, is done already; a customer that cannot be deleted
     * once its card is off is left with a warning in the log, since the card is off either way.
     *
     * @param  string  $token  The saved method's token.
     * @return true|Refusal A refusal with code `unavailable` for settings that are not complete or
     *                      Square refusing the call.
     *
     * @throws PluginTimedOut When Square cannot be reached in time.
     * @throws PluginFailure When its answer is cut off past the size limit.
     */
    #[\Override]
    public function removeMethod(#[\SensitiveParameter] string $token): true|Refusal
    {
        $settings = $this->settings();
        $refused = $settings->callRefusal();
        if ($refused !== null) {
            return $refused;
        }
        $parts = SquareTerms::tokenParts($token);
        if ($parts === null) {
            return true;
        }
        $answer = $this->api->post(SquareApi::path('cards', $parts[1], 'disable'), [], $settings);
        if ($answer instanceof Refusal) {
            return $answer;
        }
        if (! $answer->succeeded() && $answer->status !== 404 && ! in_array('NOT_FOUND', $answer->errorCodes(), true)) {
            return self::squareRefused('taking the card off file', $answer);
        }
        $this->forgetCustomer($parts[0], $settings);

        return true;
    }

    /**
     * A charge by the system's own reference, always asked of Square first: by the payment's id where
     * this plugin remembers it, and otherwise by looking through the location's payments of the last
     * year for the one that carries the reference. Only where no payment carries it is the failed charge
     * it remembers answered, one where Square was never asked or kept nothing.
     *
     * @param  string  $reference  The system's own id for the charge.
     * @return PaymentCharge|Refusal|null Null when no payment of the last year carries the reference and
     *                                    no failure is remembered; a refusal with code `unavailable` for
     *                                    settings that are not complete, Square refusing the call, or more
     *                                    payments than one look reads, which it names.
     *
     * @throws PluginTimedOut When Square cannot be reached in time.
     * @throws PluginFailure When its answer is cut off past the size limit.
     * @throws PluginNonsense When an answer is not of the form Square documents.
     */
    #[\Override]
    public function readCharge(string $reference): PaymentCharge|Refusal|null
    {
        $settings = $this->settings();
        $refused = $settings->callRefusal();
        if ($refused !== null) {
            return $refused;
        }
        $remembered = $this->context->cache->get(self::rememberKey($reference));
        if ($remembered !== null) {
            $answer = $this->api->get(SquareApi::path('payments', $remembered), [], $settings);
            if ($answer instanceof Refusal) {
                return $answer;
            }
            $payment = $answer->object('payment');
            if ($payment !== null && SquareTerms::text($payment, 'reference_id') === SquareTerms::squareReference($reference)) {
                return SquareTerms::charge($payment, $reference, $this->clock->now());
            }
        }

        $found = $this->lookFor($reference, $settings);

        return $found ?? $this->failedUnsent($reference);
    }

    /**
     * Read one page of what Square paid out over a period, with its fees.
     *
     * @param  PaymentPeriodRequest  $request  The period and the page.
     */
    #[\Override]
    public function readSettlements(PaymentPeriodRequest $request): PaymentSettlementPage|Refusal
    {
        return $this->reading->settlements($request, $this->settings());
    }

    /**
     * Read one page of the payments taken at the seller's locations over a period.
     *
     * @param  PaymentPeriodRequest  $request  The period and the page.
     */
    #[\Override]
    public function readOutsidePayments(PaymentPeriodRequest $request): PaymentOutsidePage|Refusal
    {
        return $this->reading->outsidePayments($request, $this->settings());
    }

    /**
     * Prove a notification Square posted, and name the payment it is about.
     *
     * @param  IncomingCall  $call  The call as it arrived.
     */
    #[\Override]
    public function prove(IncomingCall $call): CallProof|Refusal
    {
        $proven = $this->proof->prove($call, $this->settings());

        return $proven instanceof SquareNotification ? CallProof::proven($proven->recordKey, null, $proven->eventId) : $proven;
    }

    /**
     * What is kept of a call ({@see KeptNotification}).
     *
     * @param  IncomingCall  $call  The call as it arrived.
     *
     * @throws \JsonException When what is kept cannot be written, which a value read from JSON always can.
     */
    #[\Override]
    public function keep(IncomingCall $call): string
    {
        return KeptNotification::of($call);
    }

    /**
     * Square signs every notification, so none is asked back.
     *
     * @param  IncomingCall  $call  The call as stored.
     */
    #[\Override]
    public function askBack(IncomingCall $call): CallProof
    {
        return CallProof::refused('Square signs every notification, so none is asked back.');
    }

    /**
     * Process a proven notification: answer what it reports, which the core takes. For a refund or a
     * dispute it reads, once, the payment named, to tell one of its own application's from a register
     * sale's; it acts on nothing and keeps nothing, so processing it again answers the same.
     *
     * @param  IncomingCall  $call  The call as stored.
     * @return ProcessedCall|Refusal A refusal with code `unavailable` for a notification whose object
     *                               cannot be read as the API version set gives it, settings that are not
     *                               complete, or a payment named that Square cannot show now; the call
     *                               then waits to be replayed.
     */
    #[\Override]
    public function process(IncomingCall $call): ProcessedCall|Refusal
    {
        $notification = SquareNotification::read($call->body);
        if (is_string($notification)) {
            return new ProcessedCall('The call is not a notification of Square\'s, so nothing was done.');
        }
        $settings = $this->settings();
        $named = null;
        $paymentId = NotificationReport::paymentNamed($notification);
        if ($paymentId !== null) {
            $refused = $settings->callRefusal();
            if ($refused !== null) {
                return $refused;
            }
            try {
                $named = $this->paymentOf($paymentId, $settings);
            } catch (PluginTimedOut|PluginFailure) {
                $named = new Refusal(RefusalCode::Unavailable, 'Square could not show the payment the notification names now.', 'The payment a refund or a dispute names could not be read.');
            }
            if ($named instanceof Refusal) {
                return $named;
            }
        }
        $report = $this->translation->of($notification, $settings->applicationId, $named);
        if (is_string($report)) {
            return new ProcessedCall($report);
        }
        if ($report instanceof Refusal) {
            return $report;
        }

        return new ProcessedCall("Square's {$notification->type} reports a {$report->kind->value}.", [$report]);
    }

    /**
     * Make one payment and answer it as a charge; the payment's id is remembered under the reference, and
     * any failure remembered under it is forgotten before Square is asked.
     *
     * @param  string  $reference  The system's own id for the charge.
     * @param  string  $key  The system's idempotency key.
     * @param  string  $source  The single-use token, or the card on file's id.
     * @param  ?string  $customer  The customer, for a card on file.
     * @param  Money  $amount  What to charge.
     * @param  string  $description  What it is for.
     * @param  SquareSettings  $settings  The settings, which can call.
     * @param  bool  $onFile  Whether the source is a card on file, which Square may no longer have.
     *
     * @throws PluginTimedOut When Square cannot be reached in time.
     * @throws PluginFailure When its answer is cut off past the size limit, or cannot say whether Square acted.
     * @throws PluginNonsense When an answer is not of the form Square documents, or Square took the
     *                        payment and answered none.
     */
    private function pay(string $reference, string $key, #[\SensitiveParameter] string $source, ?string $customer, Money $amount, string $description, SquareSettings $settings, bool $onFile = false): PaymentCharge|Refusal
    {
        $this->forgetFailure($reference);
        $answer = $this->api->post('payments', array_filter([
            'idempotency_key' => SquareTerms::key('payment', $key),
            'source_id' => $source,
            'amount_money' => SquareTerms::moneyBody($amount),
            'customer_id' => $customer,
            'location_id' => $settings->locationId,
            'reference_id' => SquareTerms::squareReference($reference),
            'note' => $description,
            'autocomplete' => true,
        ], static fn (mixed $value): bool => $value !== null), $settings);
        if ($answer instanceof Refusal) {
            return $answer;
        }
        $payment = $answer->object('payment');
        if ($payment === null && array_intersect($answer->errorCodes(), SquareTerms::ENTRY_UNUSABLE) !== []) {
            // A token is used by the payment it made, so the one that says it was used may have made this
            // charge already, its answer lost and its key no longer kept: that charge is the answer.
            $made = $this->readCharge($reference);
            if ($made instanceof Refusal) {
                throw new PluginFailure('Square says the card details were used, and whether a payment carries the system\'s reference could not be read.');
            }

            return $made ?? self::entryRefused();
        }
        if (in_array('IDEMPOTENCY_KEY_REUSED', $answer->errorCodes(), true)) {
            // The key was used for this charge asked another way, such as of a method saved again: the
            // charge it made is the answer, and nothing more is taken. Where it cannot be read, Square
            // did something under the key, so the outcome is not known.
            $made = $this->readCharge($reference);

            return $made instanceof PaymentCharge ? $made : throw new PluginFailure('Square holds a payment under this key asked another way, and it could not be read by the system\'s reference.');
        }
        $now = $this->clock->now();
        if ($payment !== null) {
            $charge = SquareTerms::charge($payment, $reference, $now, $answer->errorCodes());
            $this->context->cache->put(self::rememberKey($reference), (string) $charge->companyReference, self::REMEMBER_SECONDS);

            return $charge;
        }
        if ($answer->succeeded()) {
            throw new PluginNonsense('Square took the payment and its answer carries no payment.');
        }
        if ($answer->hasErrorOf('PAYMENT_METHOD_ERROR')) {
            return new PaymentCharge($reference, null, PaymentOutcome::Failed, SquareTerms::reasonOf($answer->errorCodes(), true), $amount, $now, true, $answer->errorCodes()[0] ?? null);
        }
        if ($onFile && ($answer->status === 404 || in_array('NOT_FOUND', $answer->errorCodes(), true))) {
            return $this->neverWorks($reference, $amount, 'CARD_NOT_ON_FILE');
        }

        return self::squareRefused('the payment', $answer);
    }

    /**
     * Keep on file the card of a charge just taken: make its customer and save the card from the payment.
     * The charge stands whatever becomes of this: a card Square will not save, or a call about it that
     * fails or goes unanswered, leaves no method saved, the customer deleted where one was made, and a
     * warning in the log that names the payment.
     *
     * @param  string  $reference  The system's own id for the checkout's charge.
     * @param  PaymentCharge  $charge  The charge taken.
     * @param  string  $key  The system's idempotency key.
     * @param  SquareSettings  $settings  The settings, which can call.
     */
    private function keepAfterCharge(string $reference, PaymentCharge $charge, string $key, SquareSettings $settings): ?PaymentSavedMethod
    {
        $customer = null;
        try {
            $customer = $this->customerFor($reference, $key, $settings);
            $saved = $customer instanceof Refusal ? $customer : $this->saveCard((string) $charge->companyReference, $customer, $key, $settings);
        } catch (PluginTimedOut|PluginFailure|PluginNonsense $fault) {
            $saved = $fault;
        }
        if ($saved instanceof PaymentSavedMethod) {
            return $saved;
        }
        $this->log->warning('Square took the charge and its card could not be kept on file, so no method is saved.', [
            'paymentId' => $charge->companyReference,
            'why' => match (true) {
                $saved instanceof \Throwable => $saved::class,
                $saved instanceof Refusal => $saved->code->value,
                default => $saved->describe(),
            },
        ]);
        if (is_string($customer)) {
            $this->forgetCustomer($customer, $settings);
        }

        return null;
    }

    /**
     * The customer a saved card is kept under, made once for the checkout. Square makes a customer only
     * with a name, a company, an address or a telephone number, and the core hands over none of a
     * person's, so the customer is named by the checkout's reference.
     *
     * @param  string  $reference  The checkout's reference.
     * @param  string  $key  The system's idempotency key.
     * @param  SquareSettings  $settings  The settings, which can call.
     *
     * @throws PluginTimedOut When Square cannot be reached in time.
     * @throws PluginFailure When its answer is cut off past the size limit, or cannot say whether Square acted.
     * @throws PluginNonsense When its answer is not JSON.
     */
    private function customerFor(string $reference, string $key, SquareSettings $settings): string|Refusal
    {
        $answer = $this->api->post('customers', [
            'idempotency_key' => SquareTerms::key('customer', $key),
            'given_name' => SquareTerms::squareReference($reference),
            'reference_id' => SquareTerms::squareReference($reference),
        ], $settings);
        if ($answer instanceof Refusal) {
            return $answer;
        }
        $id = SquareTerms::text($answer->object('customer') ?? [], 'id');
        if (! $answer->succeeded() || $id === null || preg_match('/^[A-Za-z0-9_-]{1,191}$/', $id) !== 1) {
            return self::squareRefused('making the customer the card is kept under', $answer);
        }

        return $id;
    }

    /**
     * Delete a customer this plugin made, which holds no card it keeps. One Square no longer has is
     * gone already. It never fails the call it follows: a refusal or a fault is a warning in the log.
     *
     * @param  string  $customer  The customer's id.
     * @param  SquareSettings  $settings  The settings, which can call.
     */
    private function forgetCustomer(string $customer, SquareSettings $settings): void
    {
        try {
            $answer = $this->api->delete(SquareApi::path('customers', $customer), $settings);
            $why = match (true) {
                $answer instanceof Refusal => $answer->code->value,
                $answer->succeeded(), $answer->status === 404 => null,
                default => $answer->describe(),
            };
        } catch (PluginTimedOut|PluginFailure|PluginNonsense $fault) {
            $why = $fault::class;
        }
        if ($why !== null) {
            $this->log->warning('A customer of Square\'s that holds no saved card could not be deleted.', ['customerId' => $customer, 'why' => $why]);
        }
    }

    /**
     * Save a card from a payment it made, or from a single-use token, under its customer and marked as
     * this application's ({@see SquareTerms::cardMark()}).
     *
     * @param  string  $source  The payment's id, or the token.
     * @param  string  $customer  The customer it is kept under.
     * @param  string  $key  The system's idempotency key.
     * @param  SquareSettings  $settings  The settings, which can call.
     * @return PaymentSavedMethod|SquareAnswer|Refusal The method; Square's answer where it refused.
     *
     * @throws PluginTimedOut When Square cannot be reached in time.
     * @throws PluginFailure When its answer is cut off past the size limit, or cannot say whether Square acted.
     * @throws PluginNonsense When an answer is not of the form Square documents.
     */
    private function saveCard(#[\SensitiveParameter] string $source, string $customer, string $key, SquareSettings $settings): PaymentSavedMethod|SquareAnswer|Refusal
    {
        $answer = $this->api->post('cards', [
            'idempotency_key' => SquareTerms::key('card', $key),
            'source_id' => $source,
            'card' => ['customer_id' => $customer, 'reference_id' => SquareTerms::cardMark((string) $settings->applicationId, $customer)],
        ], $settings);
        if ($answer instanceof Refusal) {
            return $answer;
        }
        $card = $answer->object('card');
        if ($answer->succeeded() && $card === null) {
            throw new PluginNonsense('Square took the card and its answer carries no card.');
        }

        return $answer->succeeded() && $card !== null ? SquareTerms::method($card, $customer) : $answer;
    }

    /**
     * Save a card and charge nothing. A customer whose card Square would not save is deleted; a fault
     * while saving is thrown, since the card may have been saved.
     *
     * @param  string  $reference  The checkout's reference.
     * @param  string  $source  The single-use token.
     * @param  string  $key  The system's idempotency key.
     * @param  SquareSettings  $settings  The settings, which can call.
     *
     * @throws PluginTimedOut When Square cannot be reached in time.
     * @throws PluginFailure When its answer is cut off past the size limit, or cannot say whether Square acted.
     * @throws PluginNonsense When an answer is not of the form Square documents.
     */
    private function saveOnly(string $reference, #[\SensitiveParameter] string $source, string $key, SquareSettings $settings): PaymentCheckoutOutcome|Refusal
    {
        $customer = $this->customerFor($reference, $key, $settings);
        if ($customer instanceof Refusal) {
            return $customer;
        }
        $saved = $this->saveCard($source, $customer, $key, $settings);
        if ($saved instanceof PaymentSavedMethod) {
            return new PaymentCheckoutOutcome(null, $saved);
        }
        $this->forgetCustomer($customer, $settings);
        if ($saved instanceof Refusal) {
            return $saved;
        }
        if (array_intersect($saved->errorCodes(), SquareTerms::ENTRY_UNUSABLE) !== []) {
            return self::entryRefused();
        }

        return $saved->hasErrorOf('PAYMENT_METHOD_ERROR')
            ? new PaymentCheckoutOutcome(null, null, SquareTerms::reasonOf($saved->errorCodes(), true))
            : self::squareRefused('saving the card', $saved);
    }

    /**
     * A payment of the seller's, by Square's id for it; null where Square has none by that id.
     *
     * @param  string  $paymentId  Square's id for the payment.
     * @param  SquareSettings  $settings  The settings, which can call.
     * @return array<array-key, mixed>|Refusal|null A refusal with code `unavailable` for Square refusing the call.
     *
     * @throws PluginTimedOut When Square cannot be reached in time.
     * @throws PluginFailure When its answer is cut off past the size limit.
     */
    private function paymentOf(string $paymentId, SquareSettings $settings): array|Refusal|null
    {
        if (preg_match('/^[A-Za-z0-9:_-]{1,191}$/', $paymentId) !== 1) {
            return null;
        }
        $answer = $this->api->get(SquareApi::path('payments', $paymentId), [], $settings);
        if ($answer instanceof Refusal) {
            return $answer;
        }
        if ($answer->status === 404) {
            return null;
        }
        if (! $answer->succeeded()) {
            return self::squareRefused('showing the payment', $answer);
        }

        return $answer->object('payment');
    }

    /**
     * Look through the location's payments of the last year for the one that carries a reference, newest
     * first. One that did not fail is taken before one that did. It answers that none does only once it
     * has read the whole year.
     *
     * @param  string  $reference  The system's own id for the charge.
     * @param  SquareSettings  $settings  The settings, which can call.
     *
     * @throws PluginTimedOut When Square cannot be reached in time.
     * @throws PluginFailure When its answer is cut off past the size limit.
     * @throws PluginNonsense When an answer is not of the form Square documents.
     */
    private function lookFor(string $reference, SquareSettings $settings): PaymentCharge|Refusal|null
    {
        $query = [
            'location_id' => (string) $settings->locationId,
            'begin_time' => SquareTerms::timeText($this->clock->now()->modify('-'.self::LOOK_BACK_DAYS.' days')),
            'sort_order' => 'DESC',
            'limit' => 100,
        ];
        $failed = null;
        for ($page = 0; $page < self::LOOK_PAGES; $page++) {
            $answer = $this->api->get('payments', $query, $settings);
            if ($answer instanceof Refusal) {
                return $answer;
            }
            if (! $answer->succeeded()) {
                return self::squareRefused('listing the payments', $answer);
            }
            foreach (is_array($answer->body['payments'] ?? null) ? $answer->body['payments'] : [] as $payment) {
                if (! is_array($payment) || SquareTerms::text($payment, 'reference_id') !== SquareTerms::squareReference($reference) || ! SquareTerms::ownPayment($payment, $settings->applicationId)) {
                    continue;
                }
                $charge = SquareTerms::charge($payment, $reference, $this->clock->now());
                if ($charge->outcome !== PaymentOutcome::Failed) {
                    $this->context->cache->put(self::rememberKey($reference), (string) $charge->companyReference, self::REMEMBER_SECONDS);

                    return $charge;
                }
                $failed ??= $charge;
            }
            $cursor = SquareTerms::text($answer->body, 'cursor');
            if ($cursor === null) {
                return $failed;
            }
            $query['cursor'] = $cursor;
        }

        return $failed ?? new Refusal(RefusalCode::Unavailable, 'Square holds more payments of the last year than one look reads ('.(self::LOOK_PAGES * 100).'), and the charge was not among the newest of them.', 'The charge was looked for in '.self::LOOK_PAGES.' pages of the location\'s payments and not found.');
    }

    /**
     * The settings as saved.
     */
    private function settings(): SquareSettings
    {
        return SquareSettings::read($this->context->settings);
    }

    /**
     * Where a payment's id is remembered under the system's reference.
     *
     * @param  string  $reference  The reference.
     */
    private static function rememberKey(string $reference): string
    {
        return 'payment:'.hash('sha256', $reference);
    }

    /**
     * A charge that failed for good where Square was not asked, or kept nothing: kept under the reference
     * for as long as the plugin's memory holds it, so a repeat and a read answer it alike.
     *
     * @param  string  $reference  The system's own id for the charge.
     * @param  Money  $amount  What it asked for.
     * @param  string  $why  Why, as a code for an admin.
     */
    private function neverWorks(string $reference, Money $amount, string $why): PaymentCharge
    {
        $kept = $this->failedUnsent($reference);
        if ($kept !== null) {
            return $kept;
        }
        $at = $this->clock->now();
        $this->context->cache->put(self::failedKey($reference), (string) json_encode(['amount' => $amount->amount, 'currency' => $amount->currency, 'at' => $at->getTimestamp(), 'why' => $why]), self::REMEMBER_SECONDS);

        return new PaymentCharge($reference, null, PaymentOutcome::Failed, PaymentFailureReason::NeverWorks, $amount, $at, true, $why);
    }

    /**
     * Forget the failure kept under a reference, as Square is asked to charge it: a value that runs out
     * at once, which reads as none.
     *
     * @param  string  $reference  The system's own id for the charge.
     */
    private function forgetFailure(string $reference): void
    {
        if ($this->context->cache->get(self::failedKey($reference)) !== null) {
            $this->context->cache->put(self::failedKey($reference), '', 1);
        }
    }

    /**
     * The failed charge kept under a reference where Square was not asked, or kept nothing; null for none.
     *
     * @param  string  $reference  The system's own id for the charge.
     */
    private function failedUnsent(string $reference): ?PaymentCharge
    {
        $kept = $this->context->cache->get(self::failedKey($reference));
        $data = $kept === null ? null : json_decode($kept, true);
        if (! is_array($data) || ! is_int($data['amount'] ?? null) || ! is_string($data['currency'] ?? null) || ! is_int($data['at'] ?? null) || ! is_string($data['why'] ?? null)) {
            return null;
        }

        return new PaymentCharge($reference, null, PaymentOutcome::Failed, PaymentFailureReason::NeverWorks, new Money($data['amount'], $data['currency']), new \DateTimeImmutable('@'.$data['at']), true, $data['why']);
    }

    /**
     * A refund as it now stands: one Square has not settled is read again by its id.
     *
     * @param  PaymentRefund  $refund  The refund as Square answered it.
     * @param  SquareSettings  $settings  The settings, which can call.
     */
    private function refundNow(PaymentRefund $refund, SquareSettings $settings): PaymentRefund
    {
        if ($refund->outcome !== PaymentOutcome::Pending || $refund->companyReference === null) {
            return $refund;
        }
        try {
            $answer = $this->api->get(SquareApi::path('refunds', $refund->companyReference), [], $settings);
            $read = $answer instanceof SquareAnswer && $answer->succeeded() ? $answer->object('refund') : null;

            return $read === null ? $refund : SquareTerms::refund($read, $refund->reference, $this->clock->now());
        } catch (PluginTimedOut|PluginFailure|PluginNonsense) {
            // The refund was made and answered; a read of it that fails leaves it as it was answered.
            return $refund;
        }
    }

    /**
     * A checkout's id: a digest, keyed by the access token, of what it was begun with, so only this
     * plugin makes it and it names one checkout as begun.
     *
     * @param  string  $reference  The system's own id for the checkout's charge.
     * @param  Money  $amount  What it charges.
     * @param  bool  $saveMethod  Whether it saves the card.
     * @param  SquareSettings  $settings  The settings, which can call.
     */
    private static function checkoutId(string $reference, Money $amount, bool $saveMethod, SquareSettings $settings): string
    {
        $begun = (string) json_encode([$reference, $amount->amount, $amount->currency, $saveMethod]);
        $digest = hash_hmac('sha256', "checkout\n".$begun, (string) $settings->accessToken, true);

        return self::CHECKOUT_PREFIX.rtrim(strtr(base64_encode($digest), '+/', '-_'), '=');
    }

    /**
     * Where a failed charge that Square kept nothing of is remembered under the system's reference.
     *
     * @param  string  $reference  The reference.
     */
    private static function failedKey(string $reference): string
    {
        return 'failed:'.hash('sha256', $reference);
    }

    /**
     * The refusal of a refund of a payment Square does not have, or that is not the charge's.
     */
    private static function noSuchPayment(): Refusal
    {
        return new Refusal(RefusalCode::NotFound, 'Square does not have that payment as a charge of the member system\'s.', 'No payment of this application carries the charge\'s reference under that id.');
    }

    /**
     * The refusal of a single-use token Square says ran out or was used.
     */
    private static function entryRefused(): Refusal
    {
        return new Refusal(RefusalCode::Malformed, 'The card details ran out or were used already. Enter the card again.', 'Square refused the single-use token as expired or used.');
    }

    /**
     * The refusal of a call Square refused for a reason that is not the payer's method.
     *
     * @param  string  $what  What was asked, for the message.
     * @param  SquareAnswer  $answer  Square's answer.
     */
    private static function squareRefused(string $what, SquareAnswer $answer): Refusal
    {
        return new Refusal(RefusalCode::Unavailable, "Square refused {$what} ({$answer->describe()}).", 'The outside system refused the call for a reason that is not the payer\'s method.');
    }
}
