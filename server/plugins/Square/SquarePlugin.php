<?php

declare(strict_types=1);

namespace Plugins\Square;

use App\Contracts\Capabilities\ExternalPaymentPage;
use App\Contracts\Capabilities\ExternalPaymentReports;
use App\Contracts\Capabilities\IncomingWebhook;
use App\Contracts\Capabilities\PaymentCharge;
use App\Contracts\Capabilities\PaymentChargeRequest;
use App\Contracts\Capabilities\PaymentCheckout;
use App\Contracts\Capabilities\PaymentCheckoutCompletion;
use App\Contracts\Capabilities\PaymentCheckoutHosts;
use App\Contracts\Capabilities\PaymentCheckoutRequest;
use App\Contracts\Capabilities\PaymentCheckoutResult;
use App\Contracts\Capabilities\PaymentInterface;
use App\Contracts\Capabilities\PaymentPeriodRequest;
use App\Contracts\Capabilities\PaymentPresentation;
use App\Contracts\Capabilities\PaymentRefund;
use App\Contracts\Capabilities\PaymentRefundRequest;
use App\Contracts\Capabilities\PaymentSettlementPage;
use App\Contracts\Capabilities\PluginCache;
use App\Contracts\Capabilities\PluginContext;
use App\Contracts\Capabilities\PluginFailure;
use App\Contracts\Capabilities\PluginNonsense;
use App\Contracts\Capabilities\PluginTimedOut;
use App\Contracts\Capabilities\SavedPaymentMethod;
use App\Contracts\Capabilities\SelfTestOutcome;
use App\Contracts\Capabilities\SettlementReports;
use App\Contracts\Capabilities\WebhookReceiver;
use App\Contracts\Capabilities\WebhookResult;
use App\Contracts\Capabilities\WebhookVerification;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\PaymentFailureReason;
use App\Enums\Integrations\PaymentOutcome;
use App\Support\Memberships\Money;
use App\Support\Refusal;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Square\Cards\Requests\CreateCardRequest;
use Square\Cards\Requests\DisableCardsRequest;
use Square\Cards\Requests\ListCardsRequest;
use Square\Core\Json\JsonSerializableType;
use Square\Core\Pagination\Pager;
use Square\Customers\Requests\CreateCustomerRequest;
use Square\Customers\Requests\DeleteCustomersRequest;
use Square\Customers\Requests\GetCustomersRequest;
use Square\Customers\Requests\SearchCustomersRequest;
use Square\Exceptions\SquareApiException;
use Square\Locations\Requests\GetLocationsRequest;
use Square\Payments\Requests\CreatePaymentRequest;
use Square\Payments\Requests\GetPaymentsRequest;
use Square\Payments\Requests\ListPaymentsRequest;
use Square\Refunds\Requests\GetRefundsRequest;
use Square\Refunds\Requests\RefundPaymentRequest;
use Square\SquareClient;
use Square\Types\Card as SquareCard;
use Square\Types\CreateCardResponse;
use Square\Types\CreateCustomerResponse;
use Square\Types\CreatePaymentResponse;
use Square\Types\CustomerFilter;
use Square\Types\CustomerQuery;
use Square\Types\CustomerTextFilter;
use Square\Types\GetLocationResponse;
use Square\Types\GetPaymentRefundResponse;
use Square\Types\GetPaymentResponse;
use Square\Types\Location;
use Square\Types\Payment as SquarePayment;
use Square\Types\RefundPaymentResponse;
use Square\Types\SearchCustomersResponse;

/**
 * Payments through a Square seller account (docs/design.md section 8.2, section 8.9, PAY-61 to PAY-64,
 * D88): the third payment plugin, and the receiver of the notifications Square posts. Every call it
 * makes goes through Square's official SDK ({@see SquareSdk}), by the SDK's request types, and reads the
 * SDK's typed answers.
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
 * was lost is found again by that id ({@see getCharge()}), which always asks Square before it answers a
 * failure it remembers. It keeps in its own store the first and the last moment it sent a charge under a
 * reference, before Square is asked, so the look reads only the payments made in that stretch, whatever
 * the charge's age, and answers that there is none only once it has read the stretch whole, and not
 * while the charge was sent too lately for Square's list, which shows a payment some seconds late. A
 * single-use token Square says was used is answered with the charge already made under the reference,
 * or the card already saved under the checkout, where there is one, and refused only where there is
 * none.
 *
 * It answers `unavailable` only where Square turned the call away undone, or it was never sent; an answer
 * that cannot say whether Square acted is thrown, so the core holds the outcome as unknown, and so is a
 * 2xx answer that carries no payment or refund, since Square took the call. It refunds in full and in
 * part, never past what is left of a payment, and only a payment of its own application that carries the
 * charge's reference; a repeat is answered by the refund the payment already lists under the refund's
 * reference, so it never rests on Square's key alone; a refund Square will never make fails for good. A
 * saved card's charge fails for good only where Square says it has not the card or its customer; a
 * not-found about anything else is the account's set-up, and unavailable. It reads what Square paid out with its fees
 * ({@see SquareReading}), and reads the payments taken at the seller's register, each with the tax its
 * order collected and its customer where there is one; a payment this plugin made is marked with the
 * system's own reference, so it is never read in twice. Notifications are proven at the door
 * ({@see NotificationProof}) and translated into reports that processing answers: a payment of its own
 * application; a refund and a dispute of one, the payment each names read once from Square to tell; and
 * a card on file this application saved that Square updated or removed. What is about a payment taken at
 * the register is read in by the read of outside payments, and is reported here as nothing. Nothing of a
 * call's body, a card or a token is ever logged.
 */
final readonly class SquarePlugin implements ExternalPaymentReports, PaymentInterface, SettlementReports, WebhookReceiver
{
    /** Square's payment form, which loads the card fields. */
    public const string FORM_SCRIPT = 'https://web.squarecdn.com/v1/square.js';

    /** The sandbox's payment form. */
    public const string SANDBOX_FORM_SCRIPT = 'https://sandbox.web.squarecdn.com/v1/square.js';

    /**
     * Where the fonts of Square's card fields load from: the two Square's guide to a page's policy lists,
     * and the one its fields were seen to load their typeface from in a browser.
     */
    private const array FONT_HOSTS = ['square-fonts-production-f.squarecdn.com', 'd1g145x70srn7h.cloudfront.net', 'cash-f.squarecdn.com'];

    /** Where Square's card fields report their own errors, as Square's guide to a page's policy lists it. */
    private const string ERROR_REPORT_HOST = 'o160250.ingest.sentry.io';

    /** How long a payment's id is remembered under the system's reference, in seconds. */
    private const int REMEMBER_SECONDS = PluginCache::MAX_SECONDS;

    /** What a checkout's id begins with. */
    private const string CHECKOUT_PREFIX = 'sqco_';

    /**
     * The fields of a payment's request that name a saved card: a not-found about one of them is the card
     * gone for good, and one about anything else, such as the location, is the account's set-up.
     */
    private const array CARD_FIELDS = ['source_id', 'customer_id'];

    /** The most pages of customers read for a card saved under a checkout's reference. */
    private const int LOOK_CUSTOMER_PAGES = 5;

    /** The most characters Square keeps of a refund's reason, which carries the refund's reference. */
    private const int REASON_MAX_LENGTH = 192;

    /**
     * How far back a charge whose id was lost, and whose sending is not kept, is looked for, in days: a
     * year, the range Square's list of payments reads when it is given no beginning.
     */
    private const int LOOK_BACK_DAYS = 366;

    /** The most pages of payments read to find a charge whose id was lost; past it the look says so. */
    private const int LOOK_PAGES = 20;

    /**
     * The seconds looked before the first sending of a charge and after its last, for the clocks of the
     * system and of Square to differ and for a payment Square made while the call was on its way.
     */
    private const int LOOK_MARGIN_SECONDS = 3_600;

    /**
     * How long after a charge was last sent its absence from Square's list of payments says nothing, in
     * seconds: the list is eventually consistent, and the sandbox listed a payment only some seconds
     * after it was made.
     */
    public const int LIST_SETTLES_SECONDS = 60;

    /**
     * @param  PluginContext  $context  Its settings and its own memory.
     * @param  SquareSdk  $sdk  Square's SDK, which makes every call.
     * @param  NotificationProof  $proof  Proves a notification.
     * @param  SquareReading  $reading  Reads payouts and the register's payments.
     * @param  NotificationReport  $translation  Says what a notification reports.
     * @param  ClockInterface  $clock  The time now.
     * @param  LoggerInterface  $log  The log, which is given no card, token or body.
     */
    public function __construct(
        private PluginContext $context,
        private SquareSdk $sdk,
        private NotificationProof $proof,
        private SquareReading $reading,
        private NotificationReport $translation,
        private ClockInterface $clock,
        private LoggerInterface $log,
    ) {}

    /**
     * Ask Square for the location payments are taken at, which proves the token and changes nothing, and
     * say what it is and what of the settings is not yet right.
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
        $response = $this->sdk->call($settings, 'locations', false, static fn (SquareClient $square): GetLocationResponse => $square->locations->get(new GetLocationsRequest(['locationId' => (string) $settings->locationId])));
        if ($response instanceof Refusal) {
            return new SelfTestOutcome(false, $response->message);
        }
        if ($response instanceof SquareApiException) {
            return new SelfTestOutcome(false, 'Square refused to show the location ('.SquareTerms::describe($response).'). Check the access token, the location id and the sandbox setting.');
        }
        $location = $response->getLocation() ?? new Location([]);
        $name = mb_substr((string) preg_replace('/[^\pL\pN .,&\'-]/u', '', $location->getName() ?? ''), 0, 100);
        $detail = 'Square took the access token'.($settings->sandbox ? ', in the sandbox,' : '').' for the location '.($name === '' ? 'it names' : $name).'.';
        if ($location->getStatus() !== 'ACTIVE' || ! in_array('CREDIT_CARD_PROCESSING', $location->getCapabilities() ?? [], true)) {
            return new SelfTestOutcome(false, $detail.' The location is not active, or cannot take cards.');
        }
        if (! $settings->registerLocationsReadable) {
            $detail .= ' A register location set is not a location\'s id, and is not read.';
        }
        if (! $settings->donationCatalogIdsReadable) {
            $detail .= ' A donation id set is not one of Square\'s ids, so no register sale is read as a donation.';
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
     * @return PaymentCheckout|Refusal A refusal with code `unavailable` for settings that are not complete.
     */
    #[\Override]
    public function createCheckout(PaymentCheckoutRequest $request): PaymentCheckout|Refusal
    {
        $settings = $this->settings();
        $refused = $settings->callRefusal();
        if ($refused !== null) {
            return $refused;
        }
        $checkout = self::checkoutId($request->referenceId, $request->amount, $request->saveMethod, $settings);
        $sandbox = $settings->sandbox;
        $formHost = $sandbox ? 'sandbox.web.squarecdn.com' : 'web.squarecdn.com';
        // As Square's guide to a page's policy lists them, with the form's host for its pictures too, which
        // its fields were seen to load in a browser (an icon of the card field).
        $hosts = new PaymentCheckoutHosts([$formHost], [$formHost], [$formHost, $sandbox ? 'pci-connect.squareupsandbox.com' : 'pci-connect.squareup.com', self::ERROR_REPORT_HOST], [$formHost], [$formHost], self::FONT_HOSTS);
        $intent = $request->amount->amount === 0 ? 'STORE' : ($request->saveMethod ? 'CHARGE_AND_STORE' : 'CHARGE');

        return new PaymentCheckout(PaymentPresentation::fields([$sandbox ? self::SANDBOX_FORM_SCRIPT : self::FORM_SCRIPT], $hosts, [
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
     * @return PaymentCheckoutResult|Refusal A charge taken whose card could not then be saved is answered
     *                                       with no method; a refusal with code `invalidArgument` for a
     *                                       checkout it did not begin, or began otherwise, an entry of
     *                                       another checkout, an entry that holds no token, or a token
     *                                       Square says ran out or was used with no charge under the
     *                                       reference; `unavailable` for settings that are not complete or
     *                                       Square turning the call away undone.
     *
     * @throws PluginTimedOut When Square cannot be reached in time.
     * @throws PluginFailure When its answer is cut off past the size limit.
     * @throws PluginNonsense When an answer is not of the form Square documents.
     */
    #[\Override]
    public function completeCheckout(PaymentCheckoutCompletion $completion): PaymentCheckoutResult|Refusal
    {
        $settings = $this->settings();
        $refused = $settings->callRefusal();
        if ($refused !== null) {
            return $refused;
        }
        $checkout = self::checkoutId($completion->referenceId, $completion->amount, $completion->saveMethod, $settings);
        $named = $completion->entry['checkout'] ?? null;
        if ($completion->providerReference === null || ! hash_equals($checkout, $completion->providerReference) || ! is_string($named) || ! hash_equals($checkout, $named)) {
            return new Refusal(RefusalCode::InvalidArgument, 'That card entry is not for this payment. Start the payment again.', 'The completion is not of a checkout this plugin began, as it was begun, with that checkout\'s own entry.');
        }
        $source = $completion->entry['sourceId'] ?? null;
        if (! is_string($source) || preg_match('/^[A-Za-z0-9:_-]{1,500}$/', $source) !== 1) {
            return new Refusal(RefusalCode::InvalidArgument, 'The card could not be read. Enter it again.', 'The entry holds no sourceId, the single-use token Square\'s card fields give.');
        }
        if ($completion->amount->amount === 0) {
            return $this->saveOnly($completion->referenceId, $source, $completion->idempotencyKey, $settings);
        }
        $charge = $this->pay($completion->referenceId, $completion->idempotencyKey, $source, null, $completion->amount, $completion->description, $settings);
        if ($charge instanceof Refusal || ! $completion->saveMethod || $charge->outcome === PaymentOutcome::Failed) {
            return $charge instanceof Refusal ? $charge : new PaymentCheckoutResult($charge);
        }

        return new PaymentCheckoutResult($charge, $this->keepAfterCharge($completion->referenceId, $charge, $completion->idempotencyKey, $settings));
    }

    /**
     * Charge a card on file, with the payer away.
     *
     * @param  PaymentChargeRequest  $request  The charge.
     * @return PaymentCharge|Refusal A failed charge that never works for a token this plugin did not
     *                               give, or a card or customer Square says it does not have; a
     *                               refusal with code `unavailable` for settings that are not complete,
     *                               Square turning the call away undone, or a not-found about anything
     *                               else, which is the account's set-up and not the member's card.
     *
     * @throws PluginTimedOut When Square cannot be reached in time.
     * @throws PluginFailure When its answer is cut off past the size limit.
     * @throws PluginNonsense When an answer is not of the form Square documents.
     */
    #[\Override]
    public function chargePaymentMethod(PaymentChargeRequest $request): PaymentCharge|Refusal
    {
        $settings = $this->settings();
        $refused = $settings->callRefusal();
        if ($refused !== null) {
            return $refused;
        }
        $parts = SquareTerms::tokenParts($request->methodToken);
        if ($parts === null) {
            return $this->neverWorks($request->referenceId, $request->amount, 'NOT_A_CARD_ON_FILE');
        }

        return $this->pay($request->referenceId, $request->idempotencyKey, $parts[1], $parts[0], $request->amount, $request->description, $settings, true);
    }

    /**
     * Give back all or part of a payment, under Square's key made from the system's. The payment is read
     * first, and only one this application made under the charge's reference is refunded: Square refunds
     * any payment of the seller's, so a register sale's id, or another charge's, is never given back from.
     * A repeat never rests on Square's key alone, which Square keeps for no time it states: each refund
     * the payment lists is read first, and one that carries this refund's reference in its reason, and
     * did not fail, is the answer, with nothing given back again. A refund Square has not yet settled is
     * read again, so a repeat answers it as it now stands.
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
        $payment = $this->paymentOf($request->chargeProviderReference, $settings);
        if ($payment instanceof Refusal) {
            return $payment;
        }
        if ($payment === null || ! SquareTerms::ownPayment($payment, $settings->applicationId) || SquareTerms::filled($payment->getReferenceId()) !== SquareTerms::squareReference($request->chargeReferenceId)) {
            return self::noSuchPayment();
        }
        $reason = mb_substr('Refund '.$request->referenceId, 0, self::REASON_MAX_LENGTH);
        $made = $this->refundMade($payment, $reason, $request->referenceId, $settings);
        if ($made !== null) {
            return $made;
        }
        $asked = new RefundPaymentRequest([
            'idempotencyKey' => SquareTerms::key('refund', $request->idempotencyKey),
            'paymentId' => $request->chargeProviderReference,
            'amountMoney' => SquareTerms::squareMoney($request->amount),
            'reason' => $reason,
        ]);
        $response = $this->sdk->call($settings, 'refunds', true, static fn (SquareClient $square): RefundPaymentResponse => $square->refunds->refundPayment($asked));
        if ($response instanceof Refusal) {
            return $response;
        }
        $refund = $response instanceof SquareApiException ? self::carried($response, RefundPaymentResponse::class)?->getRefund() : $response->getRefund();
        if ($refund !== null) {
            return $this->refundNow(SquareTerms::refund($refund, $request->referenceId, $this->clock->now()), $settings);
        }
        if (! $response instanceof SquareApiException) {
            throw new PluginNonsense('Square took the refund and its answer carries no refund.');
        }
        $codes = SquareTerms::refusedCodes($response);
        if ($response->getStatusCode() === 404 || in_array('NOT_FOUND', $codes, true)) {
            return self::noSuchPayment();
        }
        if (array_intersect($codes, SquareTerms::REFUND_NEVER_WORKS) !== []) {
            return new PaymentRefund($request->referenceId, null, PaymentOutcome::Failed, PaymentFailureReason::NeverWorks, $request->amount, $this->clock->now());
        }
        if (array_intersect(['IDEMPOTENCY_KEY_REUSED', 'CONFLICTING_PARAMETERS'], $codes) !== []) {
            // Square answers a refund asked again under its key with another amount CONFLICTING_PARAMETERS,
            // as the sandbox does, and documents IDEMPOTENCY_KEY_REUSED for the rest: a refund is held either way.
            throw new PluginFailure('Square holds a refund under this key asked another way, and a refund cannot be read by the system\'s reference.');
        }

        return self::squareRefused('the refund', $response);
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
    public function deletePaymentMethod(#[\SensitiveParameter] string $token): true|Refusal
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
        $card = $parts[1];
        $response = $this->sdk->call($settings, 'cards', true, static fn (SquareClient $square): mixed => $square->cards->disable(new DisableCardsRequest(['cardId' => $card])));
        if ($response instanceof Refusal) {
            return $response;
        }
        if ($response instanceof SquareApiException && $response->getStatusCode() !== 404 && ! in_array('NOT_FOUND', SquareTerms::refusedCodes($response), true)) {
            return self::squareRefused('taking the card off file', $response);
        }
        $this->forgetCustomer($parts[0], $settings);

        return true;
    }

    /**
     * A charge by the system's own reference, always asked of Square first: by the payment's id where
     * this plugin remembers it, and otherwise by looking through the location's payments made while it
     * sent the charge, or of the last year where that is not kept, for the one that carries the
     * reference. Only where no payment carries it is the failed charge it remembers answered, one where
     * Square was never asked or kept nothing.
     *
     * @param  string  $referenceId  The system's own id for the charge.
     * @return PaymentCharge|Refusal|null Null when no payment of the stretch read carries the reference
     *                                    and no failure is remembered; a refusal with code `unavailable`
     *                                    for settings that are not complete, Square refusing the call,
     *                                    more payments than one look reads, which it names, or a charge
     *                                    sent too lately for Square's list of payments to show it yet.
     *
     * @throws PluginTimedOut When Square cannot be reached in time.
     * @throws PluginFailure When its answer is cut off past the size limit.
     * @throws PluginNonsense When an answer is not of the form Square documents.
     */
    #[\Override]
    public function getCharge(string $referenceId): PaymentCharge|Refusal|null
    {
        return $this->chargeUnder($referenceId, true);
    }

    /**
     * A charge by the system's own reference ({@see getCharge()}). Where it is asked after Square said a
     * token was used, or a key was used another way, the charge it looks for was sent long before, since
     * Square answers a repeat within that time by its key: so its absence there is not waited for.
     *
     * @param  string  $reference  The system's own id for the charge.
     * @param  bool  $waitForList  Whether a charge sent too lately for Square's list to show it is
     *                             answered as unavailable rather than as none.
     *
     * @throws PluginTimedOut When Square cannot be reached in time.
     * @throws PluginFailure When its answer is cut off past the size limit.
     * @throws PluginNonsense When an answer is not of the form Square documents.
     */
    private function chargeUnder(string $reference, bool $waitForList): PaymentCharge|Refusal|null
    {
        $settings = $this->settings();
        $refused = $settings->callRefusal();
        if ($refused !== null) {
            return $refused;
        }
        $remembered = $this->context->cache->get(self::rememberKey($reference));
        if (SquareTerms::isId($remembered)) {
            $response = $this->sdk->call($settings, 'payments', false, static fn (SquareClient $square): GetPaymentResponse => $square->payments->get(new GetPaymentsRequest(['paymentId' => (string) $remembered])));
            if ($response instanceof Refusal) {
                return $response;
            }
            $payment = $response instanceof GetPaymentResponse ? $response->getPayment() : null;
            if ($payment !== null && SquareTerms::filled($payment->getReferenceId()) === SquareTerms::squareReference($reference)) {
                return SquareTerms::charge($payment, $reference, $this->clock->now());
            }
        }

        $found = $this->lookFor($reference, $settings, $waitForList && $this->failedUnsent($reference) === null);

        return $found ?? $this->failedUnsent($reference);
    }

    /**
     * Read one page of what Square paid out over a period, with its fees.
     *
     * @param  PaymentPeriodRequest  $request  The period and the page.
     */
    #[\Override]
    public function listSettlements(PaymentPeriodRequest $request): PaymentSettlementPage|Refusal
    {
        return $this->reading->settlements($request, $this->settings());
    }

    /**
     * Read one page of the payments taken at the seller's locations over a period.
     *
     * @param  PaymentPeriodRequest  $request  The period and the page.
     */
    #[\Override]
    public function listExternalPayments(PaymentPeriodRequest $request): ExternalPaymentPage|Refusal
    {
        return $this->reading->listExternalPayments($request, $this->settings());
    }

    /**
     * Verify a notification Square posted, and name the payment it is about.
     *
     * @param  IncomingWebhook  $call  The call as it arrived.
     */
    #[\Override]
    public function verify(IncomingWebhook $call): WebhookVerification|Refusal
    {
        $proven = $this->proof->prove($call, $this->settings());

        return $proven instanceof SquareNotification ? WebhookVerification::verified($proven->recordKey, null, $proven->eventId) : $proven;
    }

    /**
     * What is kept of a call ({@see KeptNotification}).
     *
     * @param  IncomingWebhook  $call  The call as it arrived.
     *
     * @throws \JsonException When what is kept cannot be written, which a value read from JSON always can.
     */
    #[\Override]
    public function redact(IncomingWebhook $call): string
    {
        return KeptNotification::of($call);
    }

    /**
     * Square signs every notification, so none is verified with its sender.
     *
     * @param  IncomingWebhook  $call  The call as stored.
     */
    #[\Override]
    public function verifyWithSender(IncomingWebhook $call): WebhookVerification
    {
        return WebhookVerification::refused('Square signs every notification, so none is asked back.');
    }

    /**
     * Handle a verified notification: answer what it reports, which the core takes. For a refund or a
     * dispute it reads, once, the payment named, to tell one of its own application's from a register
     * sale's; it acts on nothing and keeps nothing, so processing it again answers the same.
     *
     * @param  IncomingWebhook  $call  The call as stored.
     * @return WebhookResult|Refusal A refusal with code `unavailable` for a notification whose object
     *                               cannot be read as the plugin's API version gives it, settings that are not
     *                               complete, or a payment named that Square cannot show now; the call
     *                               then waits to be replayed.
     */
    #[\Override]
    public function handle(IncomingWebhook $call): WebhookResult|Refusal
    {
        $notification = SquareNotification::read($call->body);
        if (is_string($notification)) {
            return new WebhookResult('The call is not a notification of Square\'s, so nothing was done.');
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
            return new WebhookResult($report);
        }
        if ($report instanceof Refusal) {
            return $report;
        }

        return new WebhookResult("Square's {$notification->type} reports a {$report->type->value}.", [$report]);
    }

    /**
     * Make one payment and answer it as a charge; the payment's id is remembered under the reference, and
     * any failure remembered under it is forgotten and the moment of sending kept before Square is asked.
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
        $this->noteSending($reference);
        $asked = new CreatePaymentRequest([
            'idempotencyKey' => SquareTerms::key('payment', $key),
            'sourceId' => $source,
            'amountMoney' => SquareTerms::squareMoney($amount),
            'customerId' => $customer,
            'locationId' => $settings->locationId,
            'referenceId' => SquareTerms::squareReference($reference),
            'note' => $description,
            'autocomplete' => true,
        ]);
        $response = $this->sdk->call($settings, 'payments', true, static fn (SquareClient $square): CreatePaymentResponse => $square->payments->create($asked));
        if ($response instanceof Refusal) {
            return $response;
        }
        $refused = $response instanceof SquareApiException ? $response : null;
        // A declined payment is answered with its errors beside the failed payment, which the SDK throws.
        $payment = $refused === null ? $response->getPayment() : self::carried($refused, CreatePaymentResponse::class)?->getPayment();
        $codes = $refused === null ? SquareTerms::errorCodes($response->getErrors()) : SquareTerms::refusedCodes($refused);
        $entryGone = array_intersect($codes, SquareTerms::ENTRY_UNUSABLE) !== [] || (! $onFile && $refused !== null && $refused->getStatusCode() === 404 && SquareTerms::notFoundOfNoField($refused));
        if ($payment === null && $entryGone) {
            // A token is used by the payment it made, so the one that says it was used, or that Square no
            // longer knows, may have made this charge already, its answer lost and its key no longer kept:
            // that charge is the answer.
            $made = $this->chargeUnder($reference, false);
            if ($made instanceof Refusal) {
                throw new PluginFailure('Square says the card details were used, and whether a payment carries the system\'s reference could not be read.');
            }

            return $made ?? self::entryRefused();
        }
        if (in_array('IDEMPOTENCY_KEY_REUSED', $codes, true)) {
            // The key was used for this charge asked another way, such as of a method saved again: the
            // charge it made is the answer, and nothing more is taken. Where it cannot be read, Square
            // did something under the key, so the outcome is not known.
            $made = $this->chargeUnder($reference, false);

            return $made instanceof PaymentCharge ? $made : throw new PluginFailure('Square holds a payment under this key asked another way, and it could not be read by the system\'s reference.');
        }
        $now = $this->clock->now();
        if ($payment !== null) {
            $charge = SquareTerms::charge($payment, $reference, $now, $codes);
            $this->context->cache->put(self::rememberKey($reference), (string) $charge->providerReference, self::REMEMBER_SECONDS);

            return $charge;
        }
        if ($refused === null) {
            throw new PluginNonsense('Square took the payment and its answer carries no payment.');
        }
        if (SquareTerms::refusesTheCard($refused)) {
            return new PaymentCharge($reference, null, PaymentOutcome::Failed, SquareTerms::reasonOf($codes, true), $amount, $now, true, $codes[0] ?? null);
        }
        if ($onFile && SquareTerms::notFoundOf($refused, self::CARD_FIELDS)) {
            return $this->neverWorks($reference, $amount, 'CARD_NOT_ON_FILE');
        }
        if ($onFile && $customer !== null && $refused->getStatusCode() === 404 && SquareTerms::notFoundOfNoField($refused) && $this->customerGone($customer, $settings)) {
            return $this->neverWorks($reference, $amount, 'CUSTOMER_NOT_ON_FILE');
        }

        return self::squareRefused('the payment', $refused);
    }

    /**
     * Whether Square no longer has a customer: it answers a payment of a card whose customer was deleted
     * with a not-found that names no field, so the customer is read to tell that from anything else.
     * Anything but Square's own not-found of the customer is not gone.
     *
     * @param  string  $customer  The customer's id.
     * @param  SquareSettings  $settings  The settings, which can call.
     *
     * @throws PluginTimedOut When Square cannot be reached in time.
     * @throws PluginFailure When its answer is cut off past the size limit.
     */
    private function customerGone(string $customer, SquareSettings $settings): bool
    {
        $response = $this->sdk->call($settings, 'customers', false, static fn (SquareClient $square): mixed => $square->customers->get(new GetCustomersRequest(['customerId' => $customer])));

        return $response instanceof SquareApiException && $response->getStatusCode() === 404 && in_array('NOT_FOUND', SquareTerms::refusedCodes($response), true);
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
    private function keepAfterCharge(string $reference, PaymentCharge $charge, string $key, SquareSettings $settings): ?SavedPaymentMethod
    {
        $customer = null;
        try {
            $customer = $this->customerFor($reference, $key, $settings);
            $saved = $customer instanceof Refusal ? $customer : $this->saveCard((string) $charge->providerReference, $customer, $key, $settings);
            if ($saved instanceof SquareApiException && array_intersect(SquareTerms::refusedCodes($saved), SquareTerms::ENTRY_UNUSABLE) !== []) {
                // Square answers a payment its card was saved from already SOURCE_USED: the card saved
                // under the checkout's reference, when an earlier answer was lost, is the answer.
                $kept = $this->cardSavedFor($reference, $settings);
                if (is_array($kept)) {
                    if ($kept[1] !== $customer) {
                        $this->forgetCustomer($customer, $settings);
                    }

                    return $kept[0];
                }
            }
        } catch (PluginTimedOut|PluginFailure|PluginNonsense $fault) {
            $saved = $fault;
        }
        if ($saved instanceof SavedPaymentMethod) {
            return $saved;
        }
        $this->log->warning('Square took the charge and its card could not be kept on file, so no method is saved.', [
            'paymentId' => $charge->providerReference,
            'why' => match (true) {
                // The SDK's exception carries Square's answer: its status and codes, never its body.
                $saved instanceof SquareApiException => SquareTerms::describe($saved),
                $saved instanceof \Throwable => $saved::class,
                default => $saved->code->value,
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
        $asked = new CreateCustomerRequest([
            'idempotencyKey' => SquareTerms::key('customer', $key),
            'givenName' => SquareTerms::squareReference($reference),
            'referenceId' => SquareTerms::squareReference($reference),
        ]);
        $response = $this->sdk->call($settings, 'customers', true, static fn (SquareClient $square): CreateCustomerResponse => $square->customers->create($asked));
        if ($response instanceof Refusal) {
            return $response;
        }
        if ($response instanceof SquareApiException) {
            return self::squareRefused('making the customer the card is kept under', $response);
        }
        $id = SquareTerms::filled($response->getCustomer()?->getId());
        if ($id === null || preg_match('/^[A-Za-z0-9_-]{1,191}$/', $id) !== 1) {
            return self::squareRefused('making the customer the card is kept under', 'status 200');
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
            $response = $this->sdk->call($settings, 'customers', true, static fn (SquareClient $square): mixed => $square->customers->delete(new DeleteCustomersRequest(['customerId' => $customer])));
            $why = match (true) {
                $response instanceof Refusal => $response->code->value,
                ! $response instanceof SquareApiException, $response->getStatusCode() === 404 => null,
                default => SquareTerms::describe($response),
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
     * @return SavedPaymentMethod|SquareApiException|Refusal The method; Square's answer where it refused,
     *                                                       as the SDK throws it.
     *
     * @throws PluginTimedOut When Square cannot be reached in time.
     * @throws PluginFailure When its answer is cut off past the size limit, or cannot say whether Square acted.
     * @throws PluginNonsense When an answer is not of the form Square documents.
     */
    private function saveCard(#[\SensitiveParameter] string $source, string $customer, string $key, SquareSettings $settings): SavedPaymentMethod|SquareApiException|Refusal
    {
        $asked = new CreateCardRequest([
            'idempotencyKey' => SquareTerms::key('card', $key),
            'sourceId' => $source,
            'card' => new SquareCard(['customerId' => $customer, 'referenceId' => SquareTerms::cardMark((string) $settings->applicationId, $customer)]),
        ]);
        $response = $this->sdk->call($settings, 'cards', true, static fn (SquareClient $square): CreateCardResponse => $square->cards->create($asked));
        if ($response instanceof Refusal || $response instanceof SquareApiException) {
            return $response;
        }
        $card = $response->getCard();
        if ($card === null) {
            throw new PluginNonsense('Square took the card and its answer carries no card.');
        }

        return SquareTerms::method($card, $customer);
    }

    /**
     * Save a card and charge nothing. A customer whose card Square would not save is deleted; a fault
     * while saving is thrown, since the card may have been saved. A token Square says was used is
     * answered with the card already saved under the checkout's reference where there is one, and
     * refused only where there is none.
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
    private function saveOnly(string $reference, #[\SensitiveParameter] string $source, string $key, SquareSettings $settings): PaymentCheckoutResult|Refusal
    {
        $customer = $this->customerFor($reference, $key, $settings);
        if ($customer instanceof Refusal) {
            return $customer;
        }
        $saved = $this->saveCard($source, $customer, $key, $settings);
        if ($saved instanceof SavedPaymentMethod) {
            return new PaymentCheckoutResult(null, $saved);
        }
        if ($saved instanceof SquareApiException && array_intersect(SquareTerms::refusedCodes($saved), SquareTerms::ENTRY_UNUSABLE) !== []) {
            // A token is used by the card it saved, so the one that says it was used may have saved this
            // checkout's card already, its answer lost and its key no longer kept: that card is the answer.
            $kept = $this->cardSavedFor($reference, $settings);
            if ($kept instanceof Refusal) {
                throw new PluginFailure('Square says the card details were used, and whether a card is saved under the checkout\'s reference could not be read.');
            }
            if ($kept === null || $kept[1] !== $customer) {
                $this->forgetCustomer($customer, $settings);
            }

            return $kept === null ? self::entryRefused() : new PaymentCheckoutResult(null, $kept[0]);
        }
        $this->forgetCustomer($customer, $settings);
        if ($saved instanceof Refusal) {
            return $saved;
        }

        return SquareTerms::refusesTheCard($saved)
            ? new PaymentCheckoutResult(null, null, SquareTerms::reasonOf(SquareTerms::refusedCodes($saved), true))
            : self::squareRefused('saving the card', $saved);
    }

    /**
     * The card this application saved under a checkout's reference, with its customer: each customer
     * that carries the reference is read for a card that carries this plugin's mark for it. Null where
     * none does.
     *
     * @param  string  $reference  The checkout's reference.
     * @param  SquareSettings  $settings  The settings, which can call.
     * @return array{0: SavedPaymentMethod, 1: string}|Refusal|null A refusal with code `unavailable` where
     *                                                              Square refused a read, or held more
     *                                                              customers than one look reads.
     *
     * @throws PluginTimedOut When Square cannot be reached in time.
     * @throws PluginFailure When its answer is cut off past the size limit.
     * @throws PluginNonsense When an answer is not of the form Square documents.
     */
    private function cardSavedFor(string $reference, SquareSettings $settings): array|Refusal|null
    {
        $search = new SearchCustomersRequest([
            'query' => new CustomerQuery(['filter' => new CustomerFilter(['referenceId' => new CustomerTextFilter(['exact' => SquareTerms::squareReference($reference)])])]),
            'limit' => 100,
        ]);
        for ($page = 0; $page < self::LOOK_CUSTOMER_PAGES; $page++) {
            $response = $this->sdk->call($settings, 'customers', false, static fn (SquareClient $square): SearchCustomersResponse => $square->customers->search($search));
            if ($response instanceof Refusal) {
                return $response;
            }
            if ($response instanceof SquareApiException) {
                return self::squareRefused('searching the customers', $response);
            }
            foreach ($response->getCustomers() ?? [] as $found) {
                $customer = SquareTerms::filled($found->getId());
                if ($customer === null || preg_match('/^[A-Za-z0-9_-]{1,191}$/', $customer) !== 1) {
                    throw new PluginNonsense('Square found a customer that does not name itself.');
                }
                $kept = $this->ownCardOf($customer, $settings);
                if ($kept !== null) {
                    return $kept;
                }
            }
            $cursor = SquareTerms::filled($response->getCursor());
            if ($cursor === null) {
                return null;
            }
            $search->setCursor($cursor);
        }

        return new Refusal(RefusalCode::Unavailable, 'Square holds more customers under the checkout\'s reference than one look reads.', 'The customers carrying the reference were not all read.');
    }

    /**
     * The card this application saved under a customer, read from the first page of the customer's
     * cards that carry this plugin's mark for it; null where none does.
     *
     * @param  string  $customer  The customer's id.
     * @param  SquareSettings  $settings  The settings, which can call.
     * @return array{0: SavedPaymentMethod, 1: string}|Refusal|null A refusal with code `unavailable` where
     *                                                              Square refused the read.
     *
     * @throws PluginTimedOut When Square cannot be reached in time.
     * @throws PluginFailure When its answer is cut off past the size limit.
     * @throws PluginNonsense When an answer is not of the form Square documents.
     */
    private function ownCardOf(string $customer, SquareSettings $settings): array|Refusal|null
    {
        $asked = new ListCardsRequest(['customerId' => $customer, 'referenceId' => SquareTerms::cardMark((string) $settings->applicationId, $customer)]);
        foreach ($this->sdk->pages($settings, 'cards', static fn (SquareClient $square): Pager => $square->cards->list($asked)) as $page) {
            if ($page instanceof Refusal) {
                return $page;
            }
            if ($page instanceof SquareApiException) {
                return self::squareRefused('listing the customer\'s cards', $page);
            }
            foreach ($page->getItems() as $card) {
                if ($card instanceof SquareCard && SquareTerms::filled($card->getCustomerId()) === $customer && SquareTerms::ownCard($card, $settings->applicationId)) {
                    return [SquareTerms::method($card, $customer), $customer];
                }
            }

            // Only the first page is read: a customer made for one checkout holds one card.
            return null;
        }

        return null;
    }

    /**
     * A payment of the seller's, by Square's id for it; null where Square has none by that id.
     *
     * @param  string  $paymentId  Square's id for the payment.
     * @param  SquareSettings  $settings  The settings, which can call.
     * @return SquarePayment|Refusal|null A refusal with code `unavailable` for Square refusing the call, or
     *                                    answering it with no payment in it, which says nothing of whether
     *                                    there is one.
     *
     * @throws PluginTimedOut When Square cannot be reached in time.
     * @throws PluginFailure When its answer is cut off past the size limit.
     */
    private function paymentOf(string $paymentId, SquareSettings $settings): SquarePayment|Refusal|null
    {
        if (preg_match('/^[A-Za-z0-9:_-]{1,191}$/', $paymentId) !== 1) {
            return null;
        }
        $response = $this->sdk->call($settings, 'payments', false, static fn (SquareClient $square): GetPaymentResponse => $square->payments->get(new GetPaymentsRequest(['paymentId' => $paymentId])));
        if ($response instanceof Refusal) {
            return $response;
        }
        if ($response instanceof SquareApiException) {
            return $response->getStatusCode() === 404 ? null : self::squareRefused('showing the payment', $response);
        }

        return $response->getPayment() ?? new Refusal(RefusalCode::Unavailable, 'Square answered the read of the payment with no payment in it.', 'The payment read succeeded and carried no payment, so whether there is one is not known.');
    }

    /**
     * The refund already made of a payment under a refund's reason, as it now stands; null where the
     * payment lists none that carries it, or only ones that failed, which gave nothing back.
     *
     * @param  SquarePayment  $payment  The payment, as Square shows it.
     * @param  string  $reason  The reason the refund is asked with, which carries its reference.
     * @param  string  $reference  The system's own id for the refund.
     * @param  SquareSettings  $settings  The settings, which can call.
     * @return PaymentRefund|Refusal|null A refusal with code `unavailable` where a refund the payment lists
     *                                    could not be read, so whether it is this one is not known.
     *
     * @throws PluginTimedOut When Square cannot be reached in time.
     * @throws PluginFailure When its answer is cut off past the size limit.
     * @throws PluginNonsense When an answer is not of the form Square documents.
     */
    private function refundMade(SquarePayment $payment, string $reason, string $reference, SquareSettings $settings): PaymentRefund|Refusal|null
    {
        foreach ($payment->getRefundIds() ?? [] as $id) {
            if (! SquareTerms::isId($id)) {
                throw new PluginNonsense('Square listed a refund of the payment by an id not of its form.');
            }
            $response = $this->sdk->call($settings, 'refunds', false, static fn (SquareClient $square): GetPaymentRefundResponse => $square->refunds->get(new GetRefundsRequest(['refundId' => $id])));
            if ($response instanceof Refusal) {
                return $response;
            }
            $refund = $response instanceof GetPaymentRefundResponse ? $response->getRefund() : null;
            if ($refund === null) {
                $described = $response instanceof SquareApiException ? SquareTerms::describe($response) : 'status 200';

                return new Refusal(RefusalCode::Unavailable, "Square could not show a refund the payment lists ({$described}), so whether it was already refunded is not known.", 'A refund the payment lists could not be read before refunding.');
            }
            if (SquareTerms::filled($refund->getReason()) !== $reason || SquareTerms::refundOutcome(SquareTerms::filled($refund->getStatus())) === PaymentOutcome::Failed) {
                continue;
            }

            return $this->refundNow(SquareTerms::refund($refund, $reference, $this->clock->now()), $settings);
        }

        return null;
    }

    /**
     * Look through the location's payments for the one that carries a reference. Where the moments this
     * plugin first and last sent a charge under it are kept, it reads, oldest first, every payment made
     * between the two, with a margin on each side, to the end of that stretch; otherwise it reads the
     * last year's, newest first. One that did not fail is taken before one that did. It answers that none
     * does only once it has read the whole stretch, or the whole year.
     *
     * @param  string  $reference  The system's own id for the charge.
     * @param  SquareSettings  $settings  The settings, which can call.
     * @param  bool  $waitForList  Whether none found, where the charge was last sent less than
     *                             {@see LIST_SETTLES_SECONDS} ago, is answered as unavailable.
     *
     * @throws PluginTimedOut When Square cannot be reached in time.
     * @throws PluginFailure When its answer is cut off past the size limit.
     * @throws PluginNonsense When an answer is not of the form Square documents.
     */
    private function lookFor(string $reference, SquareSettings $settings, bool $waitForList): PaymentCharge|Refusal|null
    {
        $now = $this->clock->now();
        $sent = $this->sending($reference);
        $asked = new ListPaymentsRequest($sent === null ? [
            'locationId' => (string) $settings->locationId,
            'beginTime' => SquareTerms::timeText($now->modify('-'.self::LOOK_BACK_DAYS.' days')),
            'sortOrder' => 'DESC',
            'limit' => 100,
        ] : [
            'locationId' => (string) $settings->locationId,
            'beginTime' => SquareTerms::timeText($sent[0]->modify('-'.self::LOOK_MARGIN_SECONDS.' seconds')),
            'endTime' => $sent[1]->getTimestamp() + self::LOOK_MARGIN_SECONDS < $now->getTimestamp() ? SquareTerms::timeText($sent[1]->modify('+'.self::LOOK_MARGIN_SECONDS.' seconds')) : null,
            'sortOrder' => 'ASC',
            'limit' => 100,
        ]);
        $failed = null;
        $read = 0;
        // The SDK reads the list page by page as it is asked for each, following Square's cursor.
        foreach ($this->sdk->pages($settings, 'payments', static fn (SquareClient $square): Pager => $square->payments->list($asked)) as $page) {
            if ($page instanceof Refusal) {
                return $page;
            }
            if ($page instanceof SquareApiException) {
                return self::squareRefused('listing the payments', $page);
            }
            if ($read === self::LOOK_PAGES) {
                return $failed ?? $this->lookedTooFar($sent !== null);
            }
            $read++;
            foreach ($page->getItems() as $payment) {
                if (! $payment instanceof SquarePayment || SquareTerms::filled($payment->getReferenceId()) !== SquareTerms::squareReference($reference) || ! SquareTerms::ownPayment($payment, $settings->applicationId)) {
                    continue;
                }
                $charge = SquareTerms::charge($payment, $reference, $now);
                if ($charge->outcome !== PaymentOutcome::Failed) {
                    $this->context->cache->put(self::rememberKey($reference), (string) $charge->providerReference, self::REMEMBER_SECONDS);

                    return $charge;
                }
                $failed ??= $charge;
            }
        }

        return $waitForList && $failed === null && $sent !== null && $now->getTimestamp() - $sent[1]->getTimestamp() < self::LIST_SETTLES_SECONDS
            ? new Refusal(RefusalCode::Unavailable, 'Square\'s list of payments does not yet show every payment made moments ago, so the charge is looked for again shortly.', 'The charge was sent less than '.self::LIST_SETTLES_SECONDS.' seconds ago, and Square\'s list of payments shows a new payment only after some seconds.')
            : $failed;
    }

    /**
     * The refusal of a look through more payments than one look reads.
     *
     * @param  bool  $sentKept  Whether the stretch the charge was sent in was read, rather than the last year.
     */
    private function lookedTooFar(bool $sentKept): Refusal
    {
        $looked = self::LOOK_PAGES * 100;

        return ! $sentKept
            ? new Refusal(RefusalCode::Unavailable, "Square holds more payments of the last year than one look reads ({$looked}), and the charge was not among the newest of them.", 'The charge was looked for in '.self::LOOK_PAGES.' pages of the location\'s payments and not found.')
            : new Refusal(RefusalCode::Unavailable, "Square holds more payments made while the charge was sent than one look reads ({$looked}), and the charge was not among them.", 'The charge was looked for in '.self::LOOK_PAGES.' pages of the location\'s payments of the time it was sent and not found.');
    }

    /**
     * Keep the moment a charge is sent under a reference, before Square is asked: the first such moment
     * stays, and the last is moved on. It is kept in the plugin's own store, so a charge of any age is
     * looked for in the stretch it was sent in.
     *
     * @param  string  $reference  The system's own id for the charge.
     */
    private function noteSending(string $reference): void
    {
        $now = $this->clock->now()->getTimestamp();
        $sent = $this->sending($reference);
        $this->context->store->put(self::sentKey($reference), ['first' => $sent === null ? $now : $sent[0]->getTimestamp(), 'last' => $now]);
    }

    /**
     * The first and the last moment a charge was sent under a reference; null where none is kept.
     *
     * @param  string  $reference  The system's own id for the charge.
     * @return ?array{0: \DateTimeImmutable, 1: \DateTimeImmutable}
     */
    private function sending(string $reference): ?array
    {
        $kept = $this->context->store->get(self::sentKey($reference));
        if (! is_array($kept) || ! is_int($kept['first'] ?? null) || ! is_int($kept['last'] ?? null) || $kept['first'] > $kept['last']) {
            return null;
        }

        return [new \DateTimeImmutable('@'.$kept['first']), new \DateTimeImmutable('@'.$kept['last'])];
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
        $id = $refund->providerReference;
        if ($refund->outcome !== PaymentOutcome::Pending || ! SquareTerms::isId($id)) {
            return $refund;
        }
        try {
            $response = $this->sdk->call($settings, 'refunds', false, static fn (SquareClient $square): GetPaymentRefundResponse => $square->refunds->get(new GetRefundsRequest(['refundId' => (string) $id])));
            $read = $response instanceof GetPaymentRefundResponse ? $response->getRefund() : null;

            return $read === null ? $refund : SquareTerms::refund($read, $refund->referenceId, $this->clock->now());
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
     * Where the moments a charge was sent under the system's reference are kept in the store.
     *
     * @param  string  $reference  The reference.
     */
    private static function sentKey(string $reference): string
    {
        return 'sent:'.hash('sha256', $reference);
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
        return new Refusal(RefusalCode::InvalidArgument, 'The card details expired or were already used. Enter the card again.', 'Square refused the single-use token as expired or used.');
    }

    /**
     * The refusal of a call Square refused for a reason that is not the payer's method.
     *
     * @param  string  $what  What was asked, for the message.
     * @param  SquareApiException|string  $response  Square's answer, as the SDK throws it; or what it was,
     *                                               for one the SDK read and that lacked what was asked.
     */
    private static function squareRefused(string $what, SquareApiException|string $response): Refusal
    {
        $described = is_string($response) ? $response : SquareTerms::describe($response);

        return new Refusal(RefusalCode::Unavailable, "Square refused {$what} ({$described}).", 'The outside system refused the call for a reason that is not the payer\'s method.');
    }

    /**
     * What an answer Square refused carries beside its errors, read into the SDK's type of the answer:
     * a declined payment carries the failed payment, as the sandbox answers one.
     *
     * @template TAnswer of JsonSerializableType
     *
     * @param  SquareApiException  $refused  The SDK's exception, which carries the answer.
     * @param  class-string<TAnswer>  $type  The SDK's type of the answer.
     * @return ?TAnswer Null where the answer carries nothing to read.
     *
     * @throws PluginNonsense When what it carries is not of the form Square documents.
     */
    private static function carried(SquareApiException $refused, string $type): ?JsonSerializableType
    {
        $body = $refused->getBody();
        if (! is_string($body) || $body === '') {
            return null;
        }
        // A field of another type than Square documents is a type error of the SDK's, which the core takes
        // as an answer not of the form its contract gives, as it takes this one.
        try {
            return $type::fromJson($body);
        } catch (\JsonException) {
            throw new PluginNonsense('Square\'s answer is not JSON of the form its documentation gives.');
        }
    }
}
