<?php

declare(strict_types=1);

namespace Plugins\AffiniPay;

use App\Contracts\Capabilities\ExternalCharge;
use App\Contracts\Capabilities\ExternalCharges;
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
use App\Contracts\Capabilities\PaymentTransactionPage;
use App\Contracts\Capabilities\PluginCache;
use App\Contracts\Capabilities\PluginContext;
use App\Contracts\Capabilities\PluginFailure;
use App\Contracts\Capabilities\PluginNonsense;
use App\Contracts\Capabilities\PluginTimedOut;
use App\Contracts\Capabilities\SelfTestOutcome;
use App\Contracts\Capabilities\TransactionReports;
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

/**
 * Card payments through the AffiniPay gateway (docs/design.md section 8.2, PAY-1, PAY-2, PAY-16, PAY-20,
 * D137), whose developer reference is published under the name 8am: the first payment plugin.
 *
 * A checkout shows the gateway's hosted fields, framed from its own host and started with the account's
 * public key, so the card's number and security code are typed into the gateway's frames and never reach
 * this system (PAY-1, PAY-2); the expiry and the postal code are typed into plain fields that the
 * plugin's script draws beside them, and the gateway's script sends all four to the gateway alone.
 * Beginning one asks the gateway nothing and remembers nothing: the plugin names the checkout with an
 * id of its own, a digest of its reference and what it was begun for keyed with the secret key, which
 * its script (`checkout.js`) hands back beside the one-time token the fields give. A completion is taken
 * only under the id that reference and what it is for give, and with an entry that names it, so an
 * entry brought back from another checkout, or one begun otherwise, completes nothing. Completing turns the
 * token, which lives five minutes and works once, into a charge, or into a saved card (`POST /v1/cards`
 * with `token_id`) that is then charged, or into a saved card alone. A saved card is the method's token,
 * and is charged later with the payer away (`POST /v1/charges` with the card's id as `method`), refunded
 * in full or in part (`POST /v1/charges/{id}/refund`), and deleted (`DELETE /v1/cards/{id}`). It does not
 * hold without taking: the gateway's reference has a capture take the whole of what was held and no
 * less, where the contract's capture takes what was held or less.
 *
 * The gateway documents no idempotency key. It documents `source_id`, an id of the caller's own that is
 * unique for the account, so a second transaction under one is refused with `resource_exists`, and a
 * transaction is read by it (`GET /v1/transactions/source-id`). So every charge and refund carries the
 * system's own id as its `source_id`, and as `systemReference` in its `data`, which the gateway hands back
 * in its events, and names its currency; a saved card carries its checkout's reference as its own
 * `reference`, or a digest of it where it is longer than the gateway keeps, which its list is filtered
 * by. A repeat reads first, by those, the card and the charge alike, and acts only when it finds
 * nothing; a charge the gateway refuses as made already is read again, and one it cannot then find has
 * an outcome not known. So a charge is taken once however often it is asked, a lost answer is found by
 * the system's own id alone, and a refund asked again is answered as it now stands. Two completions of one
 * checkout at once are kept apart by a claim on its reference, taken before the first act: the one that
 * does not get it is unavailable, and does nothing.
 *
 * A decline is a failed charge with one of the four reasons ({@see GatewayRecords::reasonOf()}); a card
 * it does not hold, and a refund past what is left of its charge, fail for good. A fault of the
 * merchant's own setup, a card account it does not have or a method its accounts do not take, is never
 * the member's card failing: it is `unavailable`, logged as an error for an admin. A card is read as gone
 * on `resource_not_found` only when the gateway, asked for the card, has none. It refuses as
 * `unavailable` only when nothing was done: a read that was not answered, settings that do not let it
 * call, or a call the gateway refused with a code its reference gives for a refusal before acting
 * ({@see REFUSED_BEFORE_ACTING}). A call that acts and is answered with anything else at 400 to 499 (a
 * proxy's refusal looks like the gateway's), with the gateway's own failure, or with what cannot be read,
 * throws, and the gateway out of reach is a time-out: either way the outcome is not known, and the
 * charge is read again, or asked again under the same id. A card saved for a charge that is declined, or
 * that the gateway refuses before acting, is deleted again, and a deletion the gateway does not make
 * throws, so the repeat deletes it; a card the gateway declines to save is kept as that decline in the
 * plugin's own store, so a repeat answers it again. Every transaction read by the system's id is held to
 * that id by the reference it carries, and a refund to the charge it was asked of. A key refused and a
 * currency the account does not take last until an admin acts, so they are logged as errors.
 *
 * Its events are signed by nothing, so each is stored unproven and proven by asking the gateway for it by
 * its id, at the one fixed address, with the account's key ({@see verifyWithSender()}): the gateway answers only
 * this account's events, and a call is proven where the gateway holds an event of its id and its type,
 * whether or not this system made what it is about. Of a call only its event's id and type are kept
 * ({@see KeptEvent}, R351); processing reads the event from the gateway again and answers what the
 * gateway's copy reports, never the caller's ({@see GatewayEvent}), for the core to take. A 404 is
 * believed to say that the gateway has no such thing only when its body is the gateway's own and names
 * `resource_not_found`; any other is the gateway out of reach, and nothing is read as none from it. The listing of the cards saved in the account is written apart ({@see SavedCards}), and
 * adopting them is not declared until it is proven (MIG-10, MIG-12). The account's charges and refunds are
 * listed one by one for the reconciliation, a period at a time ({@see TransactionReading}), since the
 * gateway reports no payout to the bank and no fee. No card number, token, key or call body is ever
 * logged.
 */
final readonly class AffiniPayPlugin implements ExternalCharges, PaymentInterface, TransactionReports, WebhookReceiver
{
    /** The gateway's hosted fields, at the version the plugin's script is written for. */
    public const string FIELDS_SCRIPT = 'https://cdn.affinipay.com/hostedfields/1.5.3/fieldGen_1.5.3.js';

    /**
     * The integrity value the gateway's hosted fields page publishes for that version of the script, which
     * the digest of the file as the gateway serves it was checked against; the checkout page writes it,
     * with `crossorigin="anonymous"`, so a browser runs that file and no other.
     */
    public const string FIELDS_SCRIPT_INTEGRITY = 'sha384-OInNoiApwwsc6xI2N+o4KHZ522+EmLGDTJFLwDEmuUum73mVEuytiQgy1/xpoEJO';

    /** The key of the payer's entry, and of the script's settings, that names the checkout. */
    public const string CHECKOUT_KEY = 'checkout';

    /** The most characters the gateway keeps as a transaction's `reference`. */
    private const int REFERENCE_MAX_LENGTH = 128;

    /** The most characters the gateway keeps as a saved card's `reference`. */
    private const int CARD_REFERENCE_MAX_LENGTH = 64;

    /** What a digest sent in place of a reference longer than a card keeps begins with: a mark no reference of the system's holds. */
    private const string DIGEST_MARK = '~';

    /** How long a completion's claim on its checkout stands: past every call one completion makes, each held to the API's time limit. */
    private const int CLAIM_SECONDS = 60;

    /** What a one-time token, a card's id or a transaction's id looks like, so it can be put in a path. */
    private const string GATEWAY_ID = '/^[A-Za-z0-9_-]{1,200}\z/';

    /** The codes that say the method named is not there: a one-time token used or run out, or a card deleted. */
    private const array METHOD_GONE = ['resource_not_found', 'no_payment_method', 'no_card_details_or_token_present'];

    /** The codes of a fault of the merchant's own setup: no account takes the method, or it does not fit the account. */
    private const array SETUP_FAULT = ['no_account_for_payment_method', 'incorrect_payment_type'];

    /** The codes the reference gives for a call refused before the gateway acts: the key, the data sent, the currency, or a transaction's status. */
    private const array REFUSED_BEFORE_ACTING = ['not_authorized', 'invalid_data', 'unsupported_currency', 'currency_mismatch', 'not_valid_for_transaction_status'];

    /** The codes of a refusal before acting that lasts until an admin corrects the account: a currency it does not take. */
    private const array CURRENCY_FAULT = ['unsupported_currency', 'currency_mismatch'];

    /** How long a checkout runs, and a charge to a card it does not hold is remembered: a day. */
    private const int KEEP_SECONDS = PluginCache::MAX_SECONDS;

    /**
     * @param  PluginContext  $context  Its settings, and its memory of the checkouts it began.
     * @param  GatewayApi  $api  The gateway's API.
     * @param  ClockInterface  $clock  The time now.
     * @param  LoggerInterface  $log  The log.
     */
    public function __construct(
        private PluginContext $context,
        private GatewayApi $api,
        private ClockInterface $clock,
        private LoggerInterface $log,
    ) {}

    /**
     * Ask the gateway which merchant the secret key belongs to, which proves the key and changes nothing,
     * and say whether the account is in test mode and whether the card fields can be shown.
     *
     * @throws PluginTimedOut When the gateway cannot be reached in time.
     */
    #[\Override]
    public function selfTest(): SelfTestOutcome
    {
        $settings = AffiniPaySettings::read($this->context->settings);
        $refused = $settings->callRefusal();
        if ($refused !== null) {
            return new SelfTestOutcome(false, $refused->message);
        }
        $response = $this->api->get('/v1/merchant', [], (string) $settings->secretKey);
        if ($response->status === 401) {
            return new SelfTestOutcome(false, 'The payment gateway did not accept the secret key.');
        }
        $merchant = $response->record();
        if (! $response->succeeded() || $merchant === null) {
            return new SelfTestOutcome(false, 'The payment gateway answered the test with '.$response->describe().'.');
        }
        $account = self::accountRefusal($merchant, $settings->accountId);
        $mode = match ($merchant['test_mode'] ?? null) {
            true => ' in test mode, so nothing it takes is real',
            false => ' in live mode',
            default => ', and did not say whether the account is in live or test mode',
        };
        if ($account !== null) {
            return new SelfTestOutcome(false, 'The payment gateway accepted the secret key for its merchant account'.$mode.'. '.$account);
        }
        $fields = $settings->checkoutRefusal();

        // Giving back a payment needs the secret key alone; the card fields, which need the public key, are said and fail nothing.
        return new SelfTestOutcome(true, 'The payment gateway accepted the secret key for its merchant account'.$mode.'.'.($fields === null ? '' : ' '.$fields->message));
    }

    /**
     * Begin a checkout on the gateway's hosted fields, started with the account's public key, under an id
     * of the plugin's own that its reference and what it is for give. The same checkout begun again is
     * answered with the same id. Nothing is asked of the gateway yet, and nothing is remembered.
     *
     * @param  PaymentCheckoutRequest  $request  What it is for.
     */
    #[\Override]
    public function createCheckout(PaymentCheckoutRequest $request): PaymentCheckout|Refusal
    {
        $settings = AffiniPaySettings::read($this->context->settings);
        $refused = $settings->checkoutRefusal();
        if ($refused !== null) {
            return $refused;
        }
        $id = self::checkoutId($request->referenceId, $request->amount, $request->saveMethod, (string) $settings->secretKey);

        return new PaymentCheckout(PaymentPresentation::fields([self::FIELDS_SCRIPT], self::checkoutHosts(), [
            'publicKey' => $settings->publicKey,
            'saveMethod' => $request->saveMethod,
            self::CHECKOUT_KEY => $id,
        ], [self::FIELDS_SCRIPT => self::FIELDS_SCRIPT_INTEGRITY]), $id, $this->clock->now()->modify('+'.self::KEEP_SECONDS.' seconds'));
    }

    /**
     * Complete a checkout it began with the one-time token the hosted fields gave: charge it, save it as
     * a card and charge the card, or save it alone. A card saved for a charge that is declined, or that
     * the gateway refuses before acting, is deleted again, so nothing of it stands when the call answers.
     * A repeat reads the card by the checkout's reference and the charge by the system's own id first, and
     * answers what stands, a card the gateway declined to save among it, which the plugin keeps in its own
     * store; a completion made while another of the same checkout is acting does nothing.
     *
     * @param  PaymentCheckoutCompletion  $completion  The checkout, and the entry: the token as `token` beside the checkout's id.
     *
     * @throws PluginTimedOut When the gateway cannot be reached in time.
     * @throws PluginFailure When the gateway's answer to what it was asked to do cannot be read, it
     *                       charged in a currency it was not asked to, it saved the card and did not
     *                       charge it, whether it charged the card saved cannot be read, or it did not
     *                       delete a card saved for a charge it did not make.
     * @throws PluginNonsense When what it answers under the system's id is a transaction made under another.
     */
    #[\Override]
    public function completeCheckout(PaymentCheckoutCompletion $completion): PaymentCheckoutResult|Refusal
    {
        $secretKey = $this->secretKey();
        if ($secretKey instanceof Refusal) {
            return $secretKey;
        }
        $id = self::checkoutId($completion->referenceId, $completion->amount, $completion->saveMethod, $secretKey);
        if ($completion->providerReference !== $id || ($completion->entry[self::CHECKOUT_KEY] ?? null) !== $id) {
            return new Refusal(RefusalCode::InvalidArgument, 'That card entry is not for this checkout. Begin the checkout again.', 'The plugin completes only a checkout it began, as it was begun, from that checkout\'s own entry.');
        }
        $token = $completion->entry['token'] ?? null;
        if (! is_string($token) || preg_match(self::GATEWAY_ID, $token) !== 1) {
            return new Refusal(RefusalCode::InvalidArgument, 'The card fields gave nothing to pay with.', 'The entry holds no one-time token of the gateway\'s form under token.');
        }
        $claim = 'completing:'.hash('sha256', $completion->referenceId);
        if (! $completion->saveMethod) {
            $charge = $this->charge($completion->referenceId, $token, $completion->amount, $completion->description, $secretKey, $claim);

            return $charge === null ? self::entryUsed() : ($charge instanceof Refusal ? $charge : new PaymentCheckoutResult($charge));
        }
        $card = $this->cardSavedFor($completion->referenceId, $secretKey);
        if ($card === null) {
            $made = $completion->amount->amount === 0 ? null : $this->bySource($completion->referenceId, $secretKey);
            if ($made instanceof Refusal) {
                return $made;
            }
            if ($made !== null) {
                // Charged already, and its card gone since: deleted after a decline, or by its payer.
                return new PaymentCheckoutResult(self::inCurrency(GatewayRecords::charge($made, $completion->referenceId, $this->clock->now()), $completion->amount));
            }
            $kept = $this->context->store->get(self::declinedKey($completion->referenceId));
            $declined = is_string($kept) ? PaymentFailureReason::tryFrom($kept) : null;
            if ($declined !== null) {
                // The gateway declined to save the card the first time, and that is what is answered again.
                return self::declinedAtSaving($completion, $declined, $this->clock->now());
            }
            if (! $this->context->cache->claim($claim, self::CLAIM_SECONDS)) {
                return self::completing();
            }
            $card = $this->saveCard($completion->referenceId, $token, $secretKey);
            if ($card instanceof PaymentFailureReason) {
                $this->context->store->put(self::declinedKey($completion->referenceId), $card->value);
            }
        }
        if ($card instanceof Refusal) {
            return $card;
        }
        if ($card instanceof PaymentFailureReason) {
            return self::declinedAtSaving($completion, $card, $this->clock->now());
        }
        if ($card === false) {
            return self::entryUsed();
        }
        $method = GatewayRecords::savedMethod($card);
        if ($completion->amount->amount === 0) {
            return new PaymentCheckoutResult(null, $method);
        }
        $charge = $this->charge($completion->referenceId, $method->token, $completion->amount, $completion->description, $secretKey, null, true);
        if ($charge === null) {
            // The card was saved, so the call did something: its outcome is not known, and a repeat
            // finds the card by the checkout's reference and charges it.
            throw new PluginFailure('The payment gateway saved the card and then did not charge it.');
        }
        if ($charge instanceof Refusal) {
            // Refused before the gateway acted, so nothing was charged: the card saved for the checkout
            // is deleted, and the call is unavailable only once nothing of it stands.
            if ($this->deletePaymentMethod($method->token) !== true) {
                throw new PluginFailure('The payment gateway refused the charge and did not delete the card saved for it.');
            }

            return $charge;
        }
        if ($charge->outcome === PaymentOutcome::Failed) {
            if ($this->deletePaymentMethod($method->token) !== true) {
                // The card would stay at the gateway with no record of it: a repeat finds it by the
                // checkout's reference, reads the declined charge, and deletes it again.
                throw new PluginFailure('The payment gateway declined the charge and did not delete the card saved for it.');
            }

            return new PaymentCheckoutResult($charge);
        }

        return new PaymentCheckoutResult($charge, $method);
    }

    /**
     * Charge a saved card with the payer away. A card the gateway does not hold fails for good, and is
     * remembered under the reference, so that reading the charge answers the same.
     *
     * @param  PaymentChargeRequest  $request  The charge.
     *
     * @throws PluginTimedOut When the gateway cannot be reached in time.
     * @throws PluginFailure When the gateway's answer cannot be read, or it charged in a currency it was not asked to.
     * @throws PluginNonsense When what it answers under the system's id is a transaction made under another.
     */
    #[\Override]
    public function chargePaymentMethod(PaymentChargeRequest $request): PaymentCharge|Refusal
    {
        $secretKey = $this->secretKey();
        if ($secretKey instanceof Refusal) {
            return $secretKey;
        }
        $charge = preg_match(self::GATEWAY_ID, $request->methodToken) === 1
            ? $this->charge($request->referenceId, $request->methodToken, $request->amount, $request->description, $secretKey)
            : null;
        if ($charge !== null) {
            return $charge;
        }
        $now = $this->clock->now();
        $this->context->cache->put(self::goneKey($request->referenceId), json_encode(['amount' => $request->amount->amount, 'currency' => $request->amount->currency, 'at' => $now->getTimestamp()], JSON_THROW_ON_ERROR), self::KEEP_SECONDS);

        return self::neverWorks($request->referenceId, $request->amount, $now);
    }

    /**
     * Give back all or part of a charge, once for each of the system's refunds: a refund made already
     * under its id is answered as it now stands, and one past what is left of the charge, or of a charge
     * voided or failed, fails for good. A refusal or a decline is read by the system's id again first, so
     * a refund whose answer was lost and that a first read missed is answered as it stands, and never as
     * failed. One whose charge, read by the gateway's id the refund names, was not made under the system's
     * id for its charge is not found, and the gateway is asked to give back nothing. A charge made before
     * this system, which an import brought, is found by the gateway's id alone, and only where it carries
     * none of the system's ids: one made here is given back as a charge of its own.
     *
     * @param  PaymentRefundRequest  $request  The refund.
     *
     * @throws PluginTimedOut When the gateway cannot be reached in time.
     * @throws PluginFailure When the gateway's answer cannot be read, it holds a refund under the
     *                       system's id that it does not answer when read, or whether it gave back cannot
     *                       be read.
     * @throws PluginNonsense When what it answers under the system's id is a refund of another charge.
     */
    #[\Override]
    public function refund(PaymentRefundRequest $request): PaymentRefund|Refusal
    {
        $secretKey = $this->secretKey();
        if ($secretKey instanceof Refusal) {
            return $secretKey;
        }
        $now = $this->clock->now();
        $made = $this->bySource($request->referenceId, $secretKey);
        if ($made instanceof Refusal || is_array($made)) {
            return $made instanceof Refusal ? $made : self::refundOf($made, $request, $now);
        }
        if (preg_match(self::GATEWAY_ID, $request->chargeProviderReference) !== 1) {
            return new Refusal(RefusalCode::NotFound, 'The payment gateway has no such charge.', 'The charge\'s id is not of the gateway\'s form.');
        }
        $charge = $this->transaction($request->chargeProviderReference, $secretKey);
        if ($charge instanceof Refusal) {
            return $charge;
        }
        $data = is_array($charge) ? ($charge['data'] ?? null) : null;
        $madeUnder = is_array($data) ? ($data[GatewayEvent::REFERENCE_KEY] ?? null) : null;
        if (($charge['type'] ?? null) !== 'CHARGE' || ($request->externalCharge ? $madeUnder !== null : $madeUnder !== $request->chargeReferenceId)) {
            // The charge of the id the refund names was not made under the system's id for its charge, or,
            // for one made before this system, was made by it after all and is given back as its own.
            return new Refusal(RefusalCode::NotFound, 'The payment gateway has no such charge.', 'The charge of the gateway\'s id the refund names was not made under the system\'s id for it, or one said to be made elsewhere carries one.');
        }
        if ($request->externalCharge && ! self::givesBackAsMadeElsewhere($charge, $request, $now)) {
            // A charge made before this system is given back only while it was taken, is not voided, and took
            // exactly what the payment the import brought says it charged.
            return new Refusal(RefusalCode::NotFound, 'The payment gateway has no such charge.', 'The charge made elsewhere was not taken, was voided, or took another amount than the refund says it charged.');
        }
        $response = $this->api->post('/v1/charges/'.$request->chargeProviderReference.'/refund', [
            'amount' => $request->amount->amount,
            'currency' => $request->amount->currency,
            'source_id' => $request->referenceId,
            'data' => [GatewayEvent::REFERENCE_KEY => $request->referenceId],
        ], $secretKey);
        $refund = $response->record();
        if ($response->succeeded() && $refund !== null) {
            return self::refundOf($refund, $request, $now);
        }
        if ($response->hasCode('resource_exists')) {
            $again = $this->bySource($request->referenceId, $secretKey);
            if (! is_array($again)) {
                throw new PluginFailure('The payment gateway holds a refund under the system\'s id and did not answer it when read, so its status is not known.');
            }

            return self::refundOf($again, $request, $now);
        }
        if ($response->hasCode('resource_not_found')) {
            return new Refusal(RefusalCode::NotFound, 'The payment gateway has no such charge.', 'The gateway answered the refund with resource_not_found.');
        }
        if ($response->hasCode('refund_exceeds_transaction')) {
            // A refund made under this id whose answer was lost exceeds what is left when it is asked again.
            return $this->refundStanding($request, $secretKey, PaymentFailureReason::NeverWorks);
        }
        $decline = self::declineOf($response);
        if ($decline !== null) {
            return $this->refundStanding($request, $secretKey, GatewayRecords::reasonOf($decline));
        }
        if ($response->status >= 400 && $response->status < 500 && $response->hasCode('not_valid_for_transaction_status')) {
            return $this->refundOfChargeNotTaken($request, $response, $secretKey);
        }

        return $this->refusedOrUnknown('give the refund', $response);
    }

    /**
     * Read a charge the gateway made before this system, by the gateway's own id: what it took, whether it
     * was taken and since voided, when, the card's last four digits, and whether it carries the system's
     * own id, as a charge this system made does. A transaction that is not a charge is no such charge.
     *
     * @param  string  $providerReference  The gateway's own id for the charge.
     *
     * @throws PluginTimedOut When the gateway cannot be reached in time.
     * @throws PluginNonsense When it answers another transaction, or one not of its reference's form.
     */
    #[\Override]
    public function getExternalCharge(string $providerReference): ExternalCharge|Refusal|null
    {
        $secretKey = $this->secretKey();
        if ($secretKey instanceof Refusal) {
            return $secretKey;
        }
        $charge = $this->transaction($providerReference, $secretKey);
        if (! is_array($charge) || ($charge['type'] ?? null) !== 'CHARGE') {
            return $charge instanceof Refusal ? $charge : null;
        }
        $standing = GatewayRecords::standing($charge, 'CHARGE', $this->clock->now());
        $data = $charge['data'] ?? null;
        $method = $charge['method'] ?? null;
        $number = is_array($method) ? GatewayRecords::text($method, 'number') : null;

        return new ExternalCharge(
            $providerReference,
            $standing['amount'],
            $standing['captured'] ? $standing['outcome'] : PaymentOutcome::Pending,
            ($charge['status'] ?? null) === 'VOIDED',
            $standing['at'],
            $number !== null && preg_match('/(\d{4})$/', $number, $match) === 1 ? $match[1] : null,
            is_array($data) && ($data[GatewayEvent::REFERENCE_KEY] ?? null) !== null,
        );
    }

    /**
     * Whether a charge made before this system may be given back by a refund: it was taken, it is not
     * voided, and it took exactly what the refund says it charged (N6).
     *
     * @param  array<string, mixed>  $charge  The charge, as the gateway answers it.
     * @param  PaymentRefundRequest  $request  The refund.
     * @param  \DateTimeImmutable  $now  The time now.
     *
     * @throws PluginNonsense When the charge is not of its reference's form.
     */
    private static function givesBackAsMadeElsewhere(array $charge, PaymentRefundRequest $request, \DateTimeImmutable $now): bool
    {
        $standing = GatewayRecords::standing($charge, 'CHARGE', $now);

        return ($charge['status'] ?? null) !== 'VOIDED' && $standing['outcome'] === PaymentOutcome::Succeeded && $standing['captured']
            && $standing['amount']->amount === $request->charged->amount && $standing['amount']->currency === $request->charged->currency;
    }

    /**
     * Read one page of the charges and refunds the gateway made over a period, one by one, with the
     * settings read once for the call ({@see TransactionReading}).
     *
     * @param  PaymentPeriodRequest  $request  The period and the page.
     *
     * @throws PluginTimedOut When the gateway cannot be reached in time.
     * @throws PluginFailure When its answer is past the size limit.
     * @throws PluginNonsense When a record it lists is not of its reference's form.
     */
    #[\Override]
    public function listTransactions(PaymentPeriodRequest $request): PaymentTransactionPage|Refusal
    {
        return (new TransactionReading($this->api, $this->clock, $this->log))->page($request, AffiniPaySettings::read($this->context->settings));
    }

    /**
     * Delete a saved card. One the gateway no longer has, or one that is no card's id at all, is deleted
     * already.
     *
     * @param  string  $token  The card's id.
     *
     * @throws PluginTimedOut When the gateway cannot be reached in time.
     * @throws PluginFailure When the gateway's answer cannot be read.
     */
    #[\Override]
    public function deletePaymentMethod(#[\SensitiveParameter] string $token): true|Refusal
    {
        if (preg_match(self::GATEWAY_ID, $token) !== 1) {
            return true;
        }
        $secretKey = $this->secretKey();
        if ($secretKey instanceof Refusal) {
            return $secretKey;
        }
        $response = $this->api->delete('/v1/cards/'.$token, $secretKey);

        return $response->succeeded() || $response->hasCode('resource_not_found') ? true : $this->refusedOrUnknown('delete the card', $response);
    }

    /**
     * Read a charge by the system's own id for it, its `source_id`, or as the charge to a card it does not
     * hold that it answered under that id.
     *
     * @param  string  $referenceId  The system's own id for the charge.
     *
     * @throws PluginTimedOut When the gateway cannot be reached in time.
     * @throws PluginNonsense When what it answers under the system's id is a transaction made under another.
     */
    #[\Override]
    public function getCharge(string $referenceId): PaymentCharge|Refusal|null
    {
        $secretKey = $this->secretKey();
        if ($secretKey instanceof Refusal) {
            return $secretKey;
        }
        $found = $this->bySource($referenceId, $secretKey);
        if (is_array($found)) {
            return ($found['type'] ?? null) === 'CHARGE' ? GatewayRecords::charge($found, $referenceId, $this->clock->now()) : null;
        }
        if ($found instanceof Refusal) {
            return $found;
        }
        $gone = json_decode((string) $this->context->cache->get(self::goneKey($referenceId)), true);
        if (! is_array($gone) || ! is_int($gone['amount'] ?? null) || ! is_string($gone['currency'] ?? null) || ! is_int($gone['at'] ?? null)) {
            return null;
        }

        return self::neverWorks($referenceId, new Money($gone['amount'], $gone['currency']), new \DateTimeImmutable('@'.$gone['at']));
    }

    /**
     * An event verifies nothing by itself, so it is stored to be verified by asking the gateway, under the
     * record it names: a charge's id, or for a refund the charge it gives back from. One whose id, type or
     * record is not of the gateway's form is refused at the door, so its address is counted for it; nothing
     * else of its body is read.
     *
     * @param  IncomingWebhook  $call  The call as it arrived.
     */
    #[\Override]
    public function verify(IncomingWebhook $call): WebhookVerification
    {
        $event = GatewayEvent::fromJson($call->body);
        $record = $event?->recordKey();
        if (KeptEvent::read($call->body) === null || $record === null || preg_match(self::GATEWAY_ID, $record) !== 1) {
            return WebhookVerification::refused('It is not an event of the payment gateway.');
        }

        return WebhookVerification::verifyWithSender($record);
    }

    /**
     * What is kept of a call: its event's id and type alone ({@see KeptEvent}).
     *
     * @param  IncomingWebhook  $call  The call as it arrived.
     *
     * @throws \JsonException Never: an id and a type of their forms are always written.
     */
    #[\Override]
    public function redact(IncomingWebhook $call): string
    {
        return KeptEvent::of($call);
    }

    /**
     * Verify a stored event by asking the gateway for it by its id (`GET /v1/events/{id}`), which answers
     * only the account's own: genuine when the gateway holds an event of that id and that type, whether
     * or not this system made what it is about, and named by the record the gateway's copy is about. The
     * gateway's id for the event names the call, so a second arrival is taken once. Only a 404 that is the
     * gateway's own refuses it; any other answer it cannot be read from leaves it to be asked again.
     *
     * @param  IncomingWebhook  $call  The call as it was stored: its event's id and type.
     *
     * @throws PluginTimedOut When the gateway cannot be reached in time.
     * @throws PluginNonsense When the gateway answers with something that is not that event.
     */
    #[\Override]
    public function verifyWithSender(IncomingWebhook $call): WebhookVerification|Refusal
    {
        $kept = KeptEvent::read($call->body);
        if ($kept === null) {
            return WebhookVerification::refused('It is not an event of the payment gateway.');
        }
        $secretKey = $this->secretKey();
        if ($secretKey instanceof Refusal) {
            return $secretKey;
        }
        $held = $this->event($kept, $secretKey);
        if ($held === null) {
            return WebhookVerification::refused('The payment gateway has no event under the id it names.');
        }
        if ($held instanceof Refusal) {
            return $held;
        }
        if ($held->type !== $kept->type) {
            return WebhookVerification::refused('It does not say what the payment gateway says of that event.');
        }

        return WebhookVerification::verified($held->recordKey(), null, $held->id);
    }

    /**
     * Answer what a verified event reports, for the core to take: the event is read from the gateway again
     * by its id, and what is reported is the gateway's copy, never the caller's. A refund is reported only
     * where the charge it names, read from the gateway, is one the system made (R363). A read that cannot
     * be made now is unavailable, and the call is tried again.
     *
     * @param  IncomingWebhook  $call  The call as it was stored: its event's id and type.
     *
     * @throws PluginTimedOut When the gateway cannot be reached in time.
     * @throws PluginNonsense When the gateway answers with something that is not that event, or the event
     *                        carries a record its reference does not describe.
     */
    #[\Override]
    public function handle(IncomingWebhook $call): WebhookResult|Refusal
    {
        $kept = KeptEvent::read($call->body);
        if ($kept === null) {
            return new WebhookResult('An event of the payment gateway that reports nothing the core takes.');
        }
        $secretKey = $this->secretKey();
        if ($secretKey instanceof Refusal) {
            return $secretKey;
        }
        $held = $this->event($kept, $secretKey);
        if (! $held instanceof GatewayEvent) {
            return $held ?? new Refusal(RefusalCode::Unavailable, 'The payment gateway could not answer for the event now.', 'The gateway has no event under the id of a call it proved.');
        }
        if ($held->type !== $kept->type) {
            throw new PluginNonsense('The payment gateway answered an event it proved with another type.');
        }
        $chargeId = $held->refundOf();
        if ($chargeId !== null) {
            $charge = $this->transaction($chargeId, $secretKey);
            if ($charge instanceof Refusal) {
                return $charge;
            }
            if ($charge === null || ! GatewayEvent::isTheSystems($charge)) {
                return new WebhookResult("An event {$held->type} about a refund of a charge the system did not make, which reports nothing.");
            }
        }
        $report = $held->report($this->clock->now());
        if ($report === null) {
            return new WebhookResult('An event of the payment gateway that reports nothing the core takes.');
        }

        return new WebhookResult("An event {$held->type} reports a {$report->type->value}.", [$report]);
    }

    /**
     * The hosts a checkout page allows for the hosted fields: the gateway's script and its frames, and
     * the one host of the gateway's API that the fields call to make the token; the address this server
     * calls is not one the browser does. The manifest declares the same. The hosted fields page names the
     * script's host alone: the frame host and the connect host are still to confirm, by the browser test
     * of the checkout page that fails on a frame or a request outside the policy (R359, R365).
     */
    public static function checkoutHosts(): PaymentCheckoutHosts
    {
        return new PaymentCheckoutHosts(['cdn.affinipay.com'], ['cdn.affinipay.com'], ['api.affinipay.com']);
    }

    /**
     * Charge a method once for the system's reference, taking the money: read it by that reference first
     * and charge only when nothing is found, and read it again when the gateway answers that it was made
     * already.
     *
     * @param  string  $reference  The system's own id for the charge, sent as its `source_id`.
     * @param  string  $method  A one-time token or a saved card's id.
     * @param  Money  $amount  What to charge.
     * @param  string  $description  What it is for, kept as its `reference`.
     * @param  string  $secretKey  The account's secret key.
     * @param  ?string  $claim  The key to claim before it acts, so that a second call of the same checkout
     *                          does nothing while this one acts; null to claim nothing.
     * @param  bool  $unreadThrows  Whether a first read that cannot be made throws, for a caller whose
     *                              refusal would delete what it saved: so every refusal it answers is one
     *                              the gateway gave before acting.
     * @return PaymentCharge|Refusal|null Null when the gateway has no such method, and charged nothing: a
     *                                    token used or run out, or a card deleted or never saved.
     *
     * @throws PluginTimedOut When the gateway cannot be reached in time.
     * @throws PluginFailure When its answer cannot be read, it charged in a currency it was not asked
     *                       to, it holds a charge under the id that it does not answer when read, or
     *                       whether a charge stands under the id cannot be read when it must be.
     * @throws PluginNonsense When what it answers under the system's id is not a charge made under it.
     */
    private function charge(string $reference, #[\SensitiveParameter] string $method, Money $amount, string $description, #[\SensitiveParameter] string $secretKey, ?string $claim = null, bool $unreadThrows = false): PaymentCharge|Refusal|null
    {
        $now = $this->clock->now();
        $made = $this->bySource($reference, $secretKey);
        if ($made instanceof Refusal && $unreadThrows) {
            throw new PluginFailure('The payment gateway could not be read for a charge under the system\'s id, so whether the card saved was charged is not known.');
        }
        if ($made instanceof Refusal) {
            return $made;
        }
        if ($made !== null) {
            return self::inCurrency(GatewayRecords::charge($made, $reference, $now), $amount);
        }
        if ($claim !== null && ! $this->context->cache->claim($claim, self::CLAIM_SECONDS)) {
            return self::completing();
        }
        $accountId = AffiniPaySettings::read($this->context->settings)->accountId;
        $response = $this->api->post('/v1/charges', array_filter([
            'amount' => $amount->amount,
            'currency' => $amount->currency,
            'method' => $method,
            'account_id' => $accountId,
            'auto_capture' => true,
            'source_id' => $reference,
            'reference' => mb_substr($description, 0, self::REFERENCE_MAX_LENGTH),
            'data' => [GatewayEvent::REFERENCE_KEY => $reference],
        ], static fn (mixed $value): bool => $value !== null), $secretKey);
        $charge = $response->record();
        if ($response->succeeded() && $charge !== null) {
            $this->log->info('Charge answered by the payment gateway', ['reference' => $reference, 'status' => GatewayRecords::text($charge, 'status')]);

            return self::inCurrency(GatewayRecords::charge($charge, $reference, $now), $amount);
        }
        if ($response->hasCode('resource_exists')) {
            $again = $this->bySource($reference, $secretKey);
            if (! is_array($again)) {
                throw new PluginFailure('The payment gateway holds a charge under the system\'s id and did not answer it when read, so its status is not known.');
            }

            return self::inCurrency(GatewayRecords::charge($again, $reference, $now), $amount);
        }
        $decline = self::declineOf($response);
        if ($decline !== null) {
            $this->log->info('Charge declined by the payment gateway', ['reference' => $reference, 'code' => $decline]);

            return new PaymentCharge($reference, null, PaymentOutcome::Failed, GatewayRecords::reasonOf($decline), $amount, $now, true, $decline);
        }
        if ($response->hasCode(...self::SETUP_FAULT)) {
            return $this->setupFault('make the charge', $response);
        }
        if ($response->status >= 400 && $response->status < 500 && $response->hasCode(...self::METHOD_GONE)) {
            if ($response->hasCode('resource_not_found')) {
                $gone = $this->cardGone($method, $secretKey);
                if ($gone !== true) {
                    return $gone instanceof Refusal ? $gone : $this->setupFault('make the charge', $response);
                }
            }

            return $this->madeAfterAll($reference, $amount, $secretKey);
        }

        return $this->refusedOrUnknown('make the charge', $response);
    }

    /**
     * What a charge whose method the gateway no longer has stands at: the charge made under the system's
     * id, where a repeat finds the token used by its own first call, whose answer was lost and which a
     * first read missed; null when there is none, so nothing was charged.
     *
     * @param  string  $reference  The system's own id for the charge.
     * @param  Money  $amount  What was asked.
     * @param  string  $secretKey  The account's secret key.
     *
     * @throws PluginTimedOut When the gateway cannot be reached in time.
     * @throws PluginFailure When it cannot be read, so whether a charge stands is not known, or the charge
     *                       is in another currency.
     * @throws PluginNonsense When what it answers under the system's id is not a charge made under it.
     */
    private function madeAfterAll(string $reference, Money $amount, #[\SensitiveParameter] string $secretKey): ?PaymentCharge
    {
        $made = $this->bySource($reference, $secretKey);
        if ($made instanceof Refusal) {
            throw new PluginFailure('The payment gateway has no method under the one asked and could not be read for a charge under the system\'s id, so whether one was made is not known.');
        }

        return $made === null ? null : self::inCurrency(GatewayRecords::charge($made, $reference, $this->clock->now()), $amount);
    }

    /**
     * Whether the gateway, asked for a card by its id, has none, so that `resource_not_found` on a charge
     * to it is about the card and not about the merchant's account. A one-time token is no card's id, so
     * the gateway has none under it either.
     *
     * @param  string  $method  The card's id, or a one-time token.
     * @param  string  $secretKey  The account's secret key.
     * @return bool|Refusal True when it has no such card; a refusal when it could not be asked.
     *
     * @throws PluginTimedOut When the gateway cannot be reached in time.
     */
    private function cardGone(#[\SensitiveParameter] string $method, #[\SensitiveParameter] string $secretKey): bool|Refusal
    {
        $response = $this->api->get('/v1/cards/'.$method, [], $secretKey);
        if (self::notFound($response)) {
            return true;
        }

        return $response->succeeded() && $response->record() !== null ? false : $this->unavailable('read the card', $response);
    }

    /**
     * The card saved for a checkout already, under its reference; null when there is none. A list that
     * answers a card under another reference was not filtered, so whether one is saved cannot be told:
     * that is unavailable, and never none.
     *
     * @param  string  $reference  The system's own id for the checkout's charge, kept as the card's `reference`.
     * @param  string  $secretKey  The account's secret key.
     * @return array<string, mixed>|Refusal|null
     *
     * @throws PluginTimedOut When the gateway cannot be reached in time.
     */
    private function cardSavedFor(string $reference, #[\SensitiveParameter] string $secretKey): array|Refusal|null
    {
        $cardReference = self::cardReference($reference);
        $listed = $this->api->get('/v1/cards', ['reference' => $cardReference, 'page' => 1, 'page_size' => 1], $secretKey);
        $results = $listed->body['results'] ?? null;
        if (! $listed->succeeded() || ! is_array($results)) {
            return $this->unavailable('list its cards', $listed);
        }
        $first = $results[0] ?? null;
        if ($first === null) {
            return null;
        }
        if (! is_array($first) || ($first['reference'] ?? null) !== $cardReference || GatewayRecords::text($first, 'id') === null) {
            return $this->unavailable('list its cards by their reference', $listed);
        }

        /** @var array<string, mixed> $first A JSON object's keys are text. */
        return $first;
    }

    /**
     * Save a card from a one-time token, under its checkout's reference.
     *
     * @param  string  $reference  The system's own id for the checkout's charge, kept as the card's `reference`.
     * @param  string  $token  The one-time token.
     * @param  string  $secretKey  The account's secret key.
     * @return array<string, mixed>|PaymentFailureReason|Refusal|false The card; why the gateway declined
     *                                                                 to save it; false when the token is
     *                                                                 used or run out.
     *
     * @throws PluginTimedOut When the gateway cannot be reached in time.
     * @throws PluginFailure When its answer cannot be read.
     */
    private function saveCard(string $reference, #[\SensitiveParameter] string $token, #[\SensitiveParameter] string $secretKey): array|PaymentFailureReason|Refusal|false
    {
        $response = $this->api->post('/v1/cards', ['token_id' => $token, 'reference' => self::cardReference($reference)], $secretKey);
        $card = $response->record();
        if ($response->succeeded() && $card !== null) {
            return $card;
        }
        $decline = self::declineOf($response);
        if ($decline !== null) {
            return GatewayRecords::reasonOf($decline);
        }
        if ($response->hasCode(...self::SETUP_FAULT)) {
            return $this->setupFault('save the card', $response);
        }
        if ($response->status >= 400 && $response->status < 500 && $response->hasCode(...self::METHOD_GONE)) {
            return false;
        }

        return $this->refusedOrUnknown('save the card', $response);
    }

    /**
     * The transaction made under a `source_id`, held to that id by the system's reference it carries;
     * null when the gateway answers, in its own words, that there is none.
     *
     * @param  string  $sourceId  The system's own id.
     * @param  string  $secretKey  The account's secret key.
     * @return array<string, mixed>|Refusal|null
     *
     * @throws PluginTimedOut When the gateway cannot be reached in time.
     * @throws PluginNonsense When it answers a transaction made under another id.
     */
    private function bySource(string $sourceId, #[\SensitiveParameter] string $secretKey): array|Refusal|null
    {
        $response = $this->api->get('/v1/transactions/source-id', ['id' => $sourceId], $secretKey);
        if (self::notFound($response)) {
            return null;
        }
        $record = $response->record();
        if (! $response->succeeded() || $record === null) {
            return $this->unavailable('read the transaction', $response);
        }
        $data = $record['data'] ?? null;
        if (! is_array($data) || ($data[GatewayEvent::REFERENCE_KEY] ?? null) !== $sourceId) {
            throw new PluginNonsense('The payment gateway answered a read by the system\'s id with a transaction made under another.');
        }

        return $record;
    }

    /**
     * A transaction read by the gateway's own id for it; null when the gateway answers, in its own words,
     * that there is none, or the id is not of its form.
     *
     * @param  string  $id  The gateway's id for it.
     * @param  string  $secretKey  The account's secret key.
     * @return array<string, mixed>|Refusal|null
     *
     * @throws PluginTimedOut When the gateway cannot be reached in time.
     * @throws PluginNonsense When it answers another transaction.
     */
    private function transaction(string $id, #[\SensitiveParameter] string $secretKey): array|Refusal|null
    {
        if (preg_match(self::GATEWAY_ID, $id) !== 1) {
            return null;
        }
        $response = $this->api->get('/v1/transactions/'.$id, [], $secretKey);
        if (self::notFound($response)) {
            return null;
        }
        $record = $response->record();
        if (! $response->succeeded() || $record === null) {
            return $this->unavailable('read the transaction', $response);
        }
        if (($record['id'] ?? null) !== $id) {
            throw new PluginNonsense('The payment gateway answered a read of a transaction with another.');
        }

        return $record;
    }

    /**
     * An event read from the gateway by the id kept of a call; null when the gateway answers, in its own
     * words, that it has none.
     *
     * @param  KeptEvent  $kept  What was kept of the call.
     * @param  string  $secretKey  The account's secret key.
     *
     * @throws PluginTimedOut When the gateway cannot be reached in time.
     * @throws PluginNonsense When it answers with something that is not that event.
     */
    private function event(KeptEvent $kept, #[\SensitiveParameter] string $secretKey): GatewayEvent|Refusal|null
    {
        $response = $this->api->get('/v1/events/'.$kept->id, [], $secretKey);
        if (self::notFound($response)) {
            return null;
        }
        $record = $response->record();
        if (! $response->succeeded() || $record === null) {
            return $this->unavailable('answer for the event', $response);
        }
        $held = GatewayEvent::fromArray($record);
        if ($held === null || $held->id !== $kept->id) {
            throw new PluginNonsense('The payment gateway answered an event with something that is not that event.');
        }

        return $held;
    }

    /**
     * A refund the gateway holds under the system's id for it, held to the charge it was asked of.
     *
     * @param  array<string, mixed>  $refund  The transaction, as the gateway answers it.
     * @param  PaymentRefundRequest  $request  The refund asked.
     * @param  \DateTimeImmutable  $now  The time now.
     *
     * @throws PluginNonsense When it is not a refund, or gives back from another charge.
     */
    private static function refundOf(array $refund, PaymentRefundRequest $request, \DateTimeImmutable $now): PaymentRefund
    {
        if (($refund['type'] ?? null) === 'REFUND' && ($refund['charge_id'] ?? null) !== $request->chargeProviderReference) {
            throw new PluginNonsense('The payment gateway answered a refund of another charge under the system\'s id.');
        }

        return GatewayRecords::refund($refund, $request->referenceId, $now);
    }

    /**
     * A refund the gateway refused or declined, read by the system's id again: the refund made under it,
     * where one was made and its answer lost; otherwise a failed one, for the reason given.
     *
     * @param  PaymentRefundRequest  $request  The refund asked.
     * @param  string  $secretKey  The account's secret key.
     * @param  PaymentFailureReason  $reason  Why it failed, when none was made.
     *
     * @throws PluginTimedOut When the gateway cannot be reached in time.
     * @throws PluginFailure When it cannot be read, so whether the refund was made is not known.
     * @throws PluginNonsense When what it answers under the system's id is a refund of another charge.
     */
    private function refundStanding(PaymentRefundRequest $request, #[\SensitiveParameter] string $secretKey, PaymentFailureReason $reason): PaymentRefund
    {
        $kept = $this->bySource($request->referenceId, $secretKey);
        if ($kept instanceof Refusal) {
            throw new PluginFailure('The payment gateway refused the refund and could not be read for one under the system\'s id, so whether it was refunded is not known.');
        }

        return $kept === null
            ? new PaymentRefund($request->referenceId, null, PaymentOutcome::Failed, $reason, $request->amount, $this->clock->now())
            : self::refundOf($kept, $request, $this->clock->now());
    }

    /**
     * A refund the gateway refused for its charge's status, before acting: one of a charge voided or
     * failed never works; one of a charge that is to be taken still, or that cannot be read now, is
     * unavailable and is asked again.
     *
     * @param  PaymentRefundRequest  $request  The refund asked.
     * @param  GatewayResponse  $response  The gateway's refusal.
     * @param  string  $secretKey  The account's secret key.
     *
     * @throws PluginTimedOut When the gateway cannot be reached in time.
     * @throws PluginFailure When it cannot be read, so whether the refund was made is not known.
     * @throws PluginNonsense When what it answers is not the charge.
     */
    private function refundOfChargeNotTaken(PaymentRefundRequest $request, GatewayResponse $response, #[\SensitiveParameter] string $secretKey): PaymentRefund|Refusal
    {
        $charge = $this->transaction($request->chargeProviderReference, $secretKey);
        if (is_array($charge) && in_array($charge['status'] ?? null, ['VOIDED', 'FAILED'], true)) {
            return $this->refundStanding($request, $secretKey, PaymentFailureReason::NeverWorks);
        }

        return $this->unavailable('give the refund', $response);
    }

    /**
     * The secret key, or why the gateway cannot be called.
     */
    private function secretKey(): string|Refusal
    {
        $settings = AffiniPaySettings::read($this->context->settings);

        return $settings->callRefusal() ?? (string) $settings->secretKey;
    }

    /**
     * The refusal of a read the gateway did not answer, or of a call it refused, neither of which did
     * anything, so what was asked is asked again later: logged at warning, and at error where it lasts
     * until an admin corrects the account, a key refused or a currency it does not take.
     *
     * @param  string  $what  What the gateway was asked to do.
     * @param  GatewayResponse  $response  Its answer.
     */
    private function unavailable(string $what, GatewayResponse $response): Refusal
    {
        $context = ['asked' => $what, 'status' => $response->status, 'code' => $response->firstCode()];
        if ($response->status === 401 || $response->hasCode(...self::CURRENCY_FAULT)) {
            // A key refused and a currency the account does not take last until an admin corrects them.
            $this->log->error('The payment gateway refused a call for the merchant account\'s setup', $context);
        } else {
            $this->log->warning('The payment gateway did not do what it was asked', $context);
        }

        return new Refusal(
            RefusalCode::Unavailable,
            $response->status === 401 ? 'The payment gateway did not accept the secret key.' : "The payment gateway could not {$what} now.",
            "The gateway answered with {$response->describe()}.",
        );
    }

    /**
     * What a call that acts was answered with, when it was neither what was asked nor a decline: the key
     * refused, or a refusal whose code the reference gives for one made before acting, did nothing and is
     * unavailable; any other answer at 400 to 499, which a proxy's refusal looks like, the gateway's own
     * failure, or an answer that cannot be read, leaves the outcome unknown.
     *
     * @param  string  $what  What the gateway was asked to do.
     * @param  GatewayResponse  $response  Its answer.
     *
     * @throws PluginFailure When the outcome is not known.
     */
    private function refusedOrUnknown(string $what, GatewayResponse $response): Refusal
    {
        if ($response->status === 401 || ($response->status >= 400 && $response->status < 500 && $response->hasCode(...self::REFUSED_BEFORE_ACTING))) {
            return $this->unavailable($what, $response);
        }

        throw new PluginFailure("The payment gateway was asked to {$what} and answered with {$response->describe()}, so whether it did is not known.");
    }

    /**
     * The refusal of a call the gateway refused for the merchant's own setup, which did nothing and is
     * no fault of the payer's: logged as an error, for an admin to correct the account.
     *
     * @param  string  $what  What the gateway was asked to do.
     * @param  GatewayResponse  $response  Its answer.
     */
    private function setupFault(string $what, GatewayResponse $response): Refusal
    {
        $this->log->error('The payment gateway refused a call for the merchant account\'s setup', ['asked' => $what, 'status' => $response->status, 'code' => $response->firstCode()]);

        return new Refusal(RefusalCode::Unavailable, "The payment gateway could not {$what} now.", "The gateway answered with {$response->describe()}, a fault of the merchant account's setup.");
    }

    /**
     * The decline an answer carries: a refusal at 400 to 499 whose code says why a charge or a refund was
     * refused; null for any other.
     *
     * @param  GatewayResponse  $response  The answer.
     */
    private static function declineOf(GatewayResponse $response): ?string
    {
        if ($response->status < 400 || $response->status >= 500) {
            return null;
        }

        return array_values(array_filter($response->codes, GatewayRecords::isDecline(...)))[0] ?? null;
    }

    /**
     * A charge to a card the gateway does not hold, which will never work.
     *
     * @param  string  $reference  The system's own id for the charge.
     * @param  Money  $amount  What it asked for.
     * @param  \DateTimeImmutable  $at  When it was answered.
     */
    private static function neverWorks(string $reference, Money $amount, \DateTimeImmutable $at): PaymentCharge
    {
        return new PaymentCharge($reference, null, PaymentOutcome::Failed, PaymentFailureReason::NeverWorks, $amount, $at, true, 'no_payment_method');
    }

    /**
     * The plugin's own id for a checkout: a digest of its reference and what it is for, keyed with the
     * secret key, so the same checkout begun again has the same id, one begun otherwise another, and
     * nobody without the key can name one. The digest's hex is written with each digit as a letter (0 as
     * g to 9 as p), so the id holds no digit, and no run of them in it is ever read as a card's number.
     *
     * @param  string  $reference  The system's own id for its charge.
     * @param  Money  $amount  What it charges.
     * @param  bool  $saveMethod  Whether it saves the card.
     * @param  string  $secretKey  The account's secret key.
     */
    private static function checkoutId(string $reference, Money $amount, bool $saveMethod, #[\SensitiveParameter] string $secretKey): string
    {
        return 'co_'.strtr(substr(hash_hmac('sha256', "checkout\n{$reference}\n{$amount->amount} {$amount->currency}".($saveMethod ? ' save' : ''), $secretKey), 0, 32), '0123456789', 'ghijklmnop');
    }

    /**
     * What a card saved for a checkout is kept under at the gateway: the checkout's reference where the
     * gateway keeps it whole, and otherwise the mark and the reference's digest, found again by the same.
     *
     * @param  string  $reference  The system's own id for the checkout's charge.
     */
    private static function cardReference(string $reference): string
    {
        return strlen($reference) <= self::CARD_REFERENCE_MAX_LENGTH
            ? $reference
            : self::DIGEST_MARK.rtrim(strtr(base64_encode(hash('sha256', $reference, true)), '+/', '-_'), '=');
    }

    /**
     * Why the card account set is not one the merchant has, or null when it is, none is set, or the
     * merchant lists none to check it against.
     *
     * @param  array<string, mixed>  $merchant  The merchant, as the gateway answers it.
     * @param  ?string  $accountId  The card account set.
     */
    private static function accountRefusal(array $merchant, ?string $accountId): ?string
    {
        $accounts = $merchant['merchant_accounts'] ?? null;
        if (! is_array($accounts) || $accounts === []) {
            return 'The merchant has no card account, so it can neither charge nor refund a card payment.';
        }
        if ($accountId === null) {
            return null;
        }
        foreach ($accounts as $account) {
            if (is_array($account) && ($account['id'] ?? null) === $accountId) {
                return null;
            }
        }

        return 'The card account set for the payment gateway is not one of its merchant account\'s.';
    }

    /**
     * Whether an answer is the gateway's own that it has no such thing: a 404 whose body names
     * `resource_not_found`. A 404 of anything else, an edge or a proxy, says nothing of the gateway.
     *
     * @param  GatewayResponse  $response  The answer.
     */
    private static function notFound(GatewayResponse $response): bool
    {
        return $response->status === 404 && $response->hasCode('resource_not_found');
    }

    /**
     * What a checkout whose card the gateway declined to save answers, the first time and on a repeat: a
     * failed charge with the reason, or for a checkout that charges nothing the reason alone.
     *
     * @param  PaymentCheckoutCompletion  $completion  The checkout.
     * @param  PaymentFailureReason  $reason  Why the gateway declined.
     * @param  \DateTimeImmutable  $now  The time now.
     */
    private static function declinedAtSaving(PaymentCheckoutCompletion $completion, PaymentFailureReason $reason, \DateTimeImmutable $now): PaymentCheckoutResult
    {
        return $completion->amount->amount === 0
            ? new PaymentCheckoutResult(null, null, $reason)
            : new PaymentCheckoutResult(new PaymentCharge($completion->referenceId, null, PaymentOutcome::Failed, $reason, $completion->amount, $now));
    }

    /**
     * The key of the plugin's own store under which a checkout whose card the gateway declined to save
     * keeps the reason, so a repeat answers what the first did.
     *
     * @param  string  $reference  The system's own id for the checkout's charge.
     */
    private static function declinedKey(string $reference): string
    {
        return 'declinedAtSaving:'.hash('sha256', $reference);
    }

    /**
     * The refusal of a completion made while another of the same checkout is acting, which did nothing.
     */
    private static function completing(): Refusal
    {
        return new Refusal(RefusalCode::Unavailable, 'This checkout is being completed already. Wait a moment and look again.', 'Another completion of the same checkout holds its claim, and this one did nothing.');
    }

    /**
     * The key a charge to a card it does not hold is remembered under.
     *
     * @param  string  $reference  The system's own id for the charge.
     */
    private static function goneKey(string $reference): string
    {
        return 'gone:'.hash('sha256', $reference);
    }

    /**
     * The refusal of a one-time token the gateway no longer has: used once already, or run out.
     */
    private static function entryUsed(): Refusal
    {
        return new Refusal(RefusalCode::InvalidArgument, 'The card entry was already used or has expired. Enter the card again.', 'The gateway has no method under the one-time token: it was used, or its five minutes ran out.');
    }

    /**
     * A charge, held to the currency it was asked in.
     *
     * @param  PaymentCharge  $charge  The charge as the gateway answered it.
     * @param  Money  $asked  What was asked.
     *
     * @throws PluginFailure When it is in another currency, which an admin must look at.
     */
    private static function inCurrency(PaymentCharge $charge, Money $asked): PaymentCharge
    {
        if ($charge->amount->currency !== $asked->currency) {
            throw new PluginFailure("The payment gateway charged in {$charge->amount->currency} where {$asked->currency} was asked; its account is in another currency than the organization's.");
        }

        return $charge;
    }
}
