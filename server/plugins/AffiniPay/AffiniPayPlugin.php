<?php

declare(strict_types=1);

namespace Plugins\AffiniPay;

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
use App\Contracts\Capabilities\PaymentPresentation;
use App\Contracts\Capabilities\PaymentRefund;
use App\Contracts\Capabilities\PaymentRefundRequest;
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
 * charge is read again, or asked again under the same id. A card saved for a charge that is declined is
 * deleted again, and a deletion the gateway does not make throws, so the repeat deletes it.
 *
 * Its events are signed by nothing, so each is stored unproven and proven by asking the gateway for it by
 * its id, at the one fixed address, with the account's key ({@see askBack()}): the gateway answers only
 * this account's events, and a call that does not say what the gateway says of that event is refused;
 * one that does is proven, whether or not this system made what it is about.
 * What a proven event reports is answered in what processing it returns ({@see GatewayEvent}), for the
 * core to take. The listing of the cards saved in the account is written apart ({@see SavedCards}), and
 * adopting them is not declared until it is proven (MIG-10, MIG-12). No card number, token, key or call
 * body is ever logged.
 */
final readonly class AffiniPayPlugin implements PaymentInterface, WebhookReceiver
{
    /** The gateway's hosted fields, at the version the plugin's script is written for. */
    public const string FIELDS_SCRIPT = 'https://cdn.affinipay.com/hostedfields/1.5.3/fieldGen_1.5.3.js';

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
        $answer = $this->api->get('/v1/merchant', [], (string) $settings->secretKey);
        if ($answer->status === 401) {
            return new SelfTestOutcome(false, 'The payment gateway did not accept the secret key.');
        }
        $merchant = $answer->record();
        if (! $answer->succeeded() || $merchant === null) {
            return new SelfTestOutcome(false, 'The payment gateway answered the test with '.$answer->describe().'.');
        }
        $account = self::accountRefusal($merchant, $settings->accountId);
        if ($account !== null) {
            return new SelfTestOutcome(false, $account);
        }
        $mode = match ($merchant['test_mode'] ?? null) {
            true => ' in test mode, so nothing it takes is real',
            false => ' in live mode',
            default => '',
        };
        $fields = $settings->checkoutRefusal();

        return new SelfTestOutcome($fields === null, 'The payment gateway accepted the secret key for its merchant account'.$mode.'.'.($fields === null ? '' : ' '.$fields->message));
    }

    /**
     * Begin a checkout on the gateway's hosted fields, started with the account's public key, under an id
     * of the plugin's own that its reference and what it is for give. The same checkout begun again is
     * answered with the same id. Nothing is asked of the gateway yet, and nothing is remembered.
     *
     * @param  PaymentCheckoutRequest  $request  What it is for.
     */
    #[\Override]
    public function beginCheckout(PaymentCheckoutRequest $request): PaymentCheckoutStart|Refusal
    {
        $settings = AffiniPaySettings::read($this->context->settings);
        $refused = $settings->checkoutRefusal();
        if ($refused !== null) {
            return $refused;
        }
        $id = self::checkoutId($request->reference, $request->amount, $request->saveMethod, (string) $settings->secretKey);

        return new PaymentCheckoutStart(PaymentPresentation::fields([self::FIELDS_SCRIPT], self::checkoutHosts(), [
            'publicKey' => $settings->publicKey,
            'saveMethod' => $request->saveMethod,
            self::CHECKOUT_KEY => $id,
        ]), $id, $this->clock->now()->modify('+'.self::KEEP_SECONDS.' seconds'));
    }

    /**
     * Complete a checkout it began with the one-time token the hosted fields gave: charge it, save it as
     * a card and charge the card, or save it alone. A card saved for a charge that fails is deleted again.
     * A repeat reads the card by the checkout's reference and the charge by the system's own id first, and
     * answers what stands; a completion made while another of the same checkout is acting does nothing.
     *
     * @param  PaymentCheckoutCompletion  $completion  The checkout, and the entry: the token as `token` beside the checkout's id.
     *
     * @throws PluginTimedOut When the gateway cannot be reached in time.
     * @throws PluginFailure When the gateway's answer to what it was asked to do cannot be read, it
     *                       charged in a currency it was not asked to, it saved the card and did not
     *                       charge it, or it did not delete a card saved for a declined charge.
     */
    #[\Override]
    public function completeCheckout(PaymentCheckoutCompletion $completion): PaymentCheckoutOutcome|Refusal
    {
        $secretKey = $this->secretKey();
        if ($secretKey instanceof Refusal) {
            return $secretKey;
        }
        $id = self::checkoutId($completion->reference, $completion->amount, $completion->saveMethod, $secretKey);
        if ($completion->companyReference !== $id || ($completion->entry[self::CHECKOUT_KEY] ?? null) !== $id) {
            return new Refusal(RefusalCode::Malformed, 'That card entry is not for this checkout. Begin the checkout again.', 'The plugin completes only a checkout it began, as it was begun, from that checkout\'s own entry.');
        }
        $token = $completion->entry['token'] ?? null;
        if (! is_string($token) || preg_match(self::GATEWAY_ID, $token) !== 1) {
            return new Refusal(RefusalCode::Malformed, 'The card fields gave nothing to pay with.', 'The entry holds no one-time token of the gateway\'s form under token.');
        }
        $claim = 'completing:'.hash('sha256', $completion->reference);
        if (! $completion->saveMethod) {
            $charge = $this->charge($completion->reference, $token, $completion->amount, $completion->description, $secretKey, $claim);

            return $charge === null ? self::entryUsed() : ($charge instanceof Refusal ? $charge : new PaymentCheckoutOutcome($charge));
        }
        $card = $this->cardSavedFor($completion->reference, $secretKey);
        $savedNow = false;
        if ($card === null) {
            $made = $completion->amount->amount === 0 ? null : $this->bySource($completion->reference, $secretKey);
            if ($made instanceof Refusal) {
                return $made;
            }
            if ($made !== null) {
                // Charged already, and its card gone since: deleted after a decline, or by its payer.
                return new PaymentCheckoutOutcome(self::inCurrency(GatewayRecords::charge($made, $completion->reference, $this->clock->now()), $completion->amount));
            }
            if (! $this->context->cache->claim($claim, self::CLAIM_SECONDS)) {
                return self::completing();
            }
            $card = $this->saveCard($completion->reference, $token, $secretKey);
            $savedNow = is_array($card);
        }
        if ($card instanceof Refusal) {
            return $card;
        }
        if ($card instanceof PaymentFailureReason) {
            return $completion->amount->amount === 0
                ? new PaymentCheckoutOutcome(null, null, $card)
                : new PaymentCheckoutOutcome(new PaymentCharge($completion->reference, null, PaymentOutcome::Failed, $card, $completion->amount, $this->clock->now()));
        }
        if ($card === false) {
            return self::entryUsed();
        }
        $method = GatewayRecords::savedMethod($card);
        if ($completion->amount->amount === 0) {
            return new PaymentCheckoutOutcome(null, $method);
        }
        $charge = $this->charge($completion->reference, $method->token, $completion->amount, $completion->description, $secretKey);
        if ($charge === null || ($charge instanceof Refusal && $savedNow)) {
            // The card was saved, so the call did something: its outcome is not known, and a repeat
            // finds the card by the checkout's reference and charges it.
            throw new PluginFailure('The payment gateway saved the card and then did not charge it.');
        }
        if ($charge instanceof Refusal) {
            return $charge;
        }
        if ($charge->outcome === PaymentOutcome::Failed) {
            if ($this->removeMethod($method->token) !== true) {
                // The card would stay at the gateway with no record of it: a repeat finds it by the
                // checkout's reference, reads the declined charge, and deletes it again.
                throw new PluginFailure('The payment gateway declined the charge and did not delete the card saved for it.');
            }

            return new PaymentCheckoutOutcome($charge);
        }

        return new PaymentCheckoutOutcome($charge, $method);
    }

    /**
     * Charge a saved card with the payer away. A card the gateway does not hold fails for good, and is
     * remembered under the reference, so that reading the charge answers the same.
     *
     * @param  PaymentChargeRequest  $request  The charge.
     *
     * @throws PluginTimedOut When the gateway cannot be reached in time.
     * @throws PluginFailure When the gateway's answer cannot be read, or it charged in a currency it was not asked to.
     */
    #[\Override]
    public function chargeSavedMethod(PaymentChargeRequest $request): PaymentCharge|Refusal
    {
        $secretKey = $this->secretKey();
        if ($secretKey instanceof Refusal) {
            return $secretKey;
        }
        $charge = preg_match(self::GATEWAY_ID, $request->methodToken) === 1
            ? $this->charge($request->reference, $request->methodToken, $request->amount, $request->description, $secretKey)
            : null;
        if ($charge !== null) {
            return $charge;
        }
        $now = $this->clock->now();
        $this->context->cache->put(self::goneKey($request->reference), json_encode(['amount' => $request->amount->amount, 'currency' => $request->amount->currency, 'at' => $now->getTimestamp()], JSON_THROW_ON_ERROR), self::KEEP_SECONDS);

        return self::neverWorks($request->reference, $request->amount, $now);
    }

    /**
     * Give back all or part of a charge, once for each of the system's refunds: a refund made already
     * under its id is answered as it now stands, and one past what is left of the charge fails for good.
     *
     * @param  PaymentRefundRequest  $request  The refund.
     *
     * @throws PluginTimedOut When the gateway cannot be reached in time.
     * @throws PluginFailure When the gateway's answer cannot be read, or it holds a refund under the
     *                       system's id that it does not answer when read.
     */
    #[\Override]
    public function refund(PaymentRefundRequest $request): PaymentRefund|Refusal
    {
        $secretKey = $this->secretKey();
        if ($secretKey instanceof Refusal) {
            return $secretKey;
        }
        $now = $this->clock->now();
        $made = $this->bySource($request->reference, $secretKey);
        if ($made instanceof Refusal || is_array($made)) {
            return $made instanceof Refusal ? $made : GatewayRecords::refund($made, $request->reference, $now);
        }
        if (preg_match(self::GATEWAY_ID, $request->chargeCompanyReference) !== 1) {
            return new Refusal(RefusalCode::NotFound, 'The payment gateway has no such charge.', 'The charge\'s id is not of the gateway\'s form.');
        }
        $answer = $this->api->post('/v1/charges/'.$request->chargeCompanyReference.'/refund', [
            'amount' => $request->amount->amount,
            'currency' => $request->amount->currency,
            'source_id' => $request->reference,
            'data' => [GatewayEvent::REFERENCE_KEY => $request->reference],
        ], $secretKey);
        $refund = $answer->record();
        if ($answer->succeeded() && $refund !== null) {
            return GatewayRecords::refund($refund, $request->reference, $now);
        }
        if ($answer->hasCode('resource_exists')) {
            $again = $this->bySource($request->reference, $secretKey);
            if (! is_array($again)) {
                throw new PluginFailure('The payment gateway holds a refund under the system\'s id and did not answer it when read, so where it stands is not known.');
            }

            return GatewayRecords::refund($again, $request->reference, $now);
        }
        if ($answer->hasCode('resource_not_found')) {
            return new Refusal(RefusalCode::NotFound, 'The payment gateway has no such charge.', 'The gateway answered the refund with resource_not_found.');
        }
        if ($answer->hasCode('refund_exceeds_transaction')) {
            return new PaymentRefund($request->reference, null, PaymentOutcome::Failed, PaymentFailureReason::NeverWorks, $request->amount, $now);
        }
        $decline = self::declineOf($answer);
        if ($decline !== null) {
            $kept = $this->bySource($request->reference, $secretKey);

            return is_array($kept)
                ? GatewayRecords::refund($kept, $request->reference, $now)
                : new PaymentRefund($request->reference, null, PaymentOutcome::Failed, GatewayRecords::reasonOf($decline), $request->amount, $now);
        }

        return $this->refusedOrUnknown('give the refund', $answer);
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
    public function removeMethod(#[\SensitiveParameter] string $token): true|Refusal
    {
        if (preg_match(self::GATEWAY_ID, $token) !== 1) {
            return true;
        }
        $secretKey = $this->secretKey();
        if ($secretKey instanceof Refusal) {
            return $secretKey;
        }
        $answer = $this->api->delete('/v1/cards/'.$token, $secretKey);

        return $answer->succeeded() || $answer->hasCode('resource_not_found') ? true : $this->refusedOrUnknown('delete the card', $answer);
    }

    /**
     * Read a charge by the system's own id for it, its `source_id`, or as the charge to a card it does not
     * hold that it answered under that id.
     *
     * @param  string  $reference  The system's own id for the charge.
     *
     * @throws PluginTimedOut When the gateway cannot be reached in time.
     */
    #[\Override]
    public function readCharge(string $reference): PaymentCharge|Refusal|null
    {
        $secretKey = $this->secretKey();
        if ($secretKey instanceof Refusal) {
            return $secretKey;
        }
        $found = $this->bySource($reference, $secretKey);
        if (is_array($found)) {
            return ($found['type'] ?? null) === 'CHARGE' ? GatewayRecords::charge($found, $reference, $this->clock->now()) : null;
        }
        if ($found instanceof Refusal) {
            return $found;
        }
        $gone = json_decode((string) $this->context->cache->get(self::goneKey($reference)), true);
        if (! is_array($gone) || ! is_int($gone['amount'] ?? null) || ! is_string($gone['currency'] ?? null) || ! is_int($gone['at'] ?? null)) {
            return null;
        }

        return self::neverWorks($reference, new Money($gone['amount'], $gone['currency']), new \DateTimeImmutable('@'.$gone['at']));
    }

    /**
     * An event proves nothing by itself, so it is stored to be proven by asking the gateway; one that is
     * no event of the gateway's is refused at the door.
     *
     * @param  IncomingCall  $call  The call as it arrived.
     */
    #[\Override]
    public function prove(IncomingCall $call): CallProof
    {
        $event = GatewayEvent::fromJson($call->body);

        return $event === null ? CallProof::refused('It is not an event of the payment gateway.') : CallProof::askBack($event->recordKey());
    }

    /**
     * What is kept of a call ({@see KeptEvent}).
     *
     * @param  IncomingCall  $call  The call as it arrived.
     *
     * @throws \JsonException When what is kept cannot be written, which a value read from JSON always can.
     */
    #[\Override]
    public function keep(IncomingCall $call): string
    {
        return KeptEvent::of($call);
    }

    /**
     * Prove a stored event by asking the gateway for it by its id (`GET /v1/events/{id}`), which answers
     * only the account's own: genuine when the gateway has that event and what was kept of the call says
     * what the same is kept of the gateway's copy, word for word ({@see KeptEvent}), or reports exactly
     * what it reports. An event about what this system did not
     * make is genuine as well, and one whose record cannot be reported is genuine when it says what the
     * copy says. The gateway's id for the event names the call, so a second arrival is taken once.
     *
     * @param  IncomingCall  $call  The call as it was stored.
     *
     * @throws PluginTimedOut When the gateway cannot be reached in time.
     * @throws PluginNonsense When the gateway answers with something that is not an event.
     * @throws \JsonException When what is kept of the gateway's copy cannot be written, which a value read from JSON always can.
     */
    #[\Override]
    public function askBack(IncomingCall $call): CallProof|Refusal
    {
        $event = GatewayEvent::fromJson($call->body);
        if ($event === null) {
            return CallProof::refused('It is not an event of the payment gateway.');
        }
        $secretKey = $this->secretKey();
        if ($secretKey instanceof Refusal) {
            return $secretKey;
        }
        $answer = $this->api->get('/v1/events/'.$event->id, [], $secretKey);
        if ($answer->status === 404) {
            return CallProof::refused('The payment gateway has no event under the id it names.');
        }
        $record = $answer->record();
        if (! $answer->succeeded() || $record === null) {
            return $this->unavailable('answer for the event', $answer);
        }
        $held = GatewayEvent::fromArray($record);
        if ($held === null || $held->id !== $event->id) {
            throw new PluginNonsense('The payment gateway answered an event with something that is not that event.');
        }
        $heldKept = GatewayEvent::fromJson(KeptEvent::ofRecord($record));
        if ($heldKept?->sameAs($event) !== true && ! self::reportsAlike($held, $event, $this->clock->now())) {
            return CallProof::refused('It does not say what the payment gateway says of that event.');
        }

        return CallProof::proven($event->recordKey(), null, $event->id);
    }

    /**
     * Answer what a proven event reports, for the core to take.
     *
     * @param  IncomingCall  $call  The call as it was stored.
     *
     * @throws PluginNonsense When the event carries a record its reference does not describe.
     */
    #[\Override]
    public function process(IncomingCall $call): ProcessedCall
    {
        $event = GatewayEvent::fromJson($call->body);
        $report = $event?->report($this->clock->now());
        if ($event === null || $report === null) {
            return new ProcessedCall('An event of the payment gateway that reports nothing the core takes.');
        }

        return new ProcessedCall("An event {$event->type} reports a {$report->kind->value}.", [$report]);
    }

    /**
     * The hosts a checkout page allows for the hosted fields: the gateway's script and its frames, and
     * the one host of the gateway's API that the fields call to make the token; the address this server
     * calls is not one the browser does. The manifest declares the same.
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
     * @return PaymentCharge|Refusal|null Null when the gateway has no such method, and charged nothing: a
     *                                    token used or run out, or a card deleted or never saved.
     *
     * @throws PluginTimedOut When the gateway cannot be reached in time.
     * @throws PluginFailure When its answer cannot be read, it charged in a currency it was not asked
     *                       to, or it holds a charge under the id that it does not answer when read.
     */
    private function charge(string $reference, #[\SensitiveParameter] string $method, Money $amount, string $description, #[\SensitiveParameter] string $secretKey, ?string $claim = null): PaymentCharge|Refusal|null
    {
        $now = $this->clock->now();
        $made = $this->bySource($reference, $secretKey);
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
        $answer = $this->api->post('/v1/charges', array_filter([
            'amount' => $amount->amount,
            'currency' => $amount->currency,
            'method' => $method,
            'account_id' => $accountId,
            'auto_capture' => true,
            'source_id' => $reference,
            'reference' => mb_substr($description, 0, self::REFERENCE_MAX_LENGTH),
            'data' => [GatewayEvent::REFERENCE_KEY => $reference],
        ], static fn (mixed $value): bool => $value !== null), $secretKey);
        $charge = $answer->record();
        if ($answer->succeeded() && $charge !== null) {
            $this->log->info('Charge answered by the payment gateway', ['reference' => $reference, 'status' => GatewayRecords::text($charge, 'status')]);

            return self::inCurrency(GatewayRecords::charge($charge, $reference, $now), $amount);
        }
        if ($answer->hasCode('resource_exists')) {
            $again = $this->bySource($reference, $secretKey);
            if (! is_array($again)) {
                throw new PluginFailure('The payment gateway holds a charge under the system\'s id and did not answer it when read, so where it stands is not known.');
            }

            return self::inCurrency(GatewayRecords::charge($again, $reference, $now), $amount);
        }
        $decline = self::declineOf($answer);
        if ($decline !== null) {
            $this->log->info('Charge declined by the payment gateway', ['reference' => $reference, 'code' => $decline]);

            return new PaymentCharge($reference, null, PaymentOutcome::Failed, GatewayRecords::reasonOf($decline), $amount, $now, true, $decline);
        }
        if ($answer->hasCode(...self::SETUP_FAULT)) {
            return $this->setupFault('make the charge', $answer);
        }
        if ($answer->status >= 400 && $answer->status < 500 && $answer->hasCode(...self::METHOD_GONE)) {
            if (! $answer->hasCode('resource_not_found')) {
                return null;
            }
            $gone = $this->cardGone($method, $secretKey);

            return $gone === true ? null : ($gone instanceof Refusal ? $gone : $this->setupFault('make the charge', $answer));
        }

        return $this->refusedOrUnknown('make the charge', $answer);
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
        $answer = $this->api->get('/v1/cards/'.$method, [], $secretKey);
        if ($answer->status === 404 || $answer->hasCode('resource_not_found')) {
            return true;
        }

        return $answer->succeeded() && $answer->record() !== null ? false : $this->unavailable('read the card', $answer);
    }

    /**
     * The card saved for a checkout already, under its reference; null when there is none.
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
        if (is_array($first) && ($first['reference'] ?? null) === $cardReference && GatewayRecords::text($first, 'id') !== null) {
            /** @var array<string, mixed> $first A JSON object's keys are text. */
            return $first;
        }

        return null;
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
        $answer = $this->api->post('/v1/cards', ['token_id' => $token, 'reference' => self::cardReference($reference)], $secretKey);
        $card = $answer->record();
        if ($answer->succeeded() && $card !== null) {
            return $card;
        }
        $decline = self::declineOf($answer);
        if ($decline !== null) {
            return GatewayRecords::reasonOf($decline);
        }
        if ($answer->hasCode(...self::SETUP_FAULT)) {
            return $this->setupFault('save the card', $answer);
        }
        if ($answer->status >= 400 && $answer->status < 500 && $answer->hasCode(...self::METHOD_GONE)) {
            return false;
        }

        return $this->refusedOrUnknown('save the card', $answer);
    }

    /**
     * The transaction made under a `source_id`; null when there is none.
     *
     * @param  string  $sourceId  The system's own id.
     * @param  string  $secretKey  The account's secret key.
     * @return array<string, mixed>|Refusal|null
     *
     * @throws PluginTimedOut When the gateway cannot be reached in time.
     */
    private function bySource(string $sourceId, #[\SensitiveParameter] string $secretKey): array|Refusal|null
    {
        $answer = $this->api->get('/v1/transactions/source-id', ['id' => $sourceId], $secretKey);
        if ($answer->status === 404 || $answer->hasCode('resource_not_found')) {
            return null;
        }
        $record = $answer->record();

        return $answer->succeeded() && $record !== null ? $record : $this->unavailable('read the transaction', $answer);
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
     * anything, so what was asked is asked again later.
     *
     * @param  string  $what  What the gateway was asked to do.
     * @param  GatewayAnswer  $answer  Its answer.
     */
    private function unavailable(string $what, GatewayAnswer $answer): Refusal
    {
        $this->log->warning('The payment gateway did not do what it was asked', ['asked' => $what, 'status' => $answer->status, 'code' => $answer->firstCode()]);

        return new Refusal(
            RefusalCode::Unavailable,
            $answer->status === 401 ? 'The payment gateway did not accept the secret key.' : "The payment gateway could not {$what} now.",
            "The gateway answered with {$answer->describe()}.",
        );
    }

    /**
     * What a call that acts was answered with, when it was neither what was asked nor a decline: the key
     * refused, or a refusal whose code the reference gives for one made before acting, did nothing and is
     * unavailable; any other answer at 400 to 499, which a proxy's refusal looks like, the gateway's own
     * failure, or an answer that cannot be read, leaves the outcome unknown.
     *
     * @param  string  $what  What the gateway was asked to do.
     * @param  GatewayAnswer  $answer  Its answer.
     *
     * @throws PluginFailure When the outcome is not known.
     */
    private function refusedOrUnknown(string $what, GatewayAnswer $answer): Refusal
    {
        if ($answer->status === 401 || ($answer->status >= 400 && $answer->status < 500 && $answer->hasCode(...self::REFUSED_BEFORE_ACTING))) {
            return $this->unavailable($what, $answer);
        }

        throw new PluginFailure("The payment gateway was asked to {$what} and answered with {$answer->describe()}, so whether it did is not known.");
    }

    /**
     * The refusal of a call the gateway refused for the merchant's own setup, which did nothing and is
     * no fault of the payer's: logged as an error, for an admin to correct the account.
     *
     * @param  string  $what  What the gateway was asked to do.
     * @param  GatewayAnswer  $answer  Its answer.
     */
    private function setupFault(string $what, GatewayAnswer $answer): Refusal
    {
        $this->log->error('The payment gateway refused a call for the merchant account\'s setup', ['asked' => $what, 'status' => $answer->status, 'code' => $answer->firstCode()]);

        return new Refusal(RefusalCode::Unavailable, "The payment gateway could not {$what} now.", "The gateway answered with {$answer->describe()}, a fault of the merchant account's setup.");
    }

    /**
     * The decline an answer carries: a refusal at 400 to 499 whose code says why a charge or a refund was
     * refused; null for any other.
     *
     * @param  GatewayAnswer  $answer  The answer.
     */
    private static function declineOf(GatewayAnswer $answer): ?string
    {
        if ($answer->status < 400 || $answer->status >= 500) {
            return null;
        }

        return array_values(array_filter($answer->codes, GatewayRecords::isDecline(...)))[0] ?? null;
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
     * nobody without the key can name one.
     *
     * @param  string  $reference  The system's own id for its charge.
     * @param  Money  $amount  What it charges.
     * @param  bool  $saveMethod  Whether it saves the card.
     * @param  string  $secretKey  The account's secret key.
     */
    private static function checkoutId(string $reference, Money $amount, bool $saveMethod, #[\SensitiveParameter] string $secretKey): string
    {
        return 'co_'.substr(hash_hmac('sha256', "checkout\n{$reference}\n{$amount->amount} {$amount->currency}".($saveMethod ? ' save' : ''), $secretKey), 0, 32);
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
        if ($accountId === null || ! is_array($accounts)) {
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
     * Whether a call reports exactly what the gateway's copy of its event reports, by what the core would
     * be told and in the same words; false where either cannot be reported.
     *
     * @param  GatewayEvent  $held  The gateway's copy.
     * @param  GatewayEvent  $call  The call.
     * @param  \DateTimeImmutable  $now  The time now.
     */
    private static function reportsAlike(GatewayEvent $held, GatewayEvent $call, \DateTimeImmutable $now): bool
    {
        try {
            $says = $call->report($now);
            $copy = $held->report($now);
        } catch (PluginNonsense) {
            return false;
        }

        return $held->type === $call->type && $held->recordKey() === $call->recordKey()
            && $copy?->companyReference === $says?->companyReference && $copy?->jsonSerialize() === $says?->jsonSerialize();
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
        return new Refusal(RefusalCode::Malformed, 'The card entry was used already or has run out. Enter the card again.', 'The gateway has no method under the one-time token: it was used, or its five minutes ran out.');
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
