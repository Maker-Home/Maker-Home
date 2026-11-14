<?php

declare(strict_types=1);

namespace Providers\AffiniPay;

use App\Contracts\Capabilities\CallProof;
use App\Contracts\Capabilities\IncomingCall;
use App\Contracts\Capabilities\PaymentCharge;
use App\Contracts\Capabilities\PaymentChargeRequest;
use App\Contracts\Capabilities\PaymentCheckoutCompletion;
use App\Contracts\Capabilities\PaymentCheckoutHosts;
use App\Contracts\Capabilities\PaymentCheckoutOutcome;
use App\Contracts\Capabilities\PaymentCheckoutRequest;
use App\Contracts\Capabilities\PaymentCheckoutStart;
use App\Contracts\Capabilities\PaymentPresentation;
use App\Contracts\Capabilities\PaymentProvider;
use App\Contracts\Capabilities\PaymentRefund;
use App\Contracts\Capabilities\PaymentRefundRequest;
use App\Contracts\Capabilities\ProcessedCall;
use App\Contracts\Capabilities\ProviderCache;
use App\Contracts\Capabilities\ProviderContext;
use App\Contracts\Capabilities\ProviderFailure;
use App\Contracts\Capabilities\ProviderNonsense;
use App\Contracts\Capabilities\ProviderTimedOut;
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
 * D137), whose developer reference is published under the name 8am: the first payment provider.
 *
 * A checkout shows the gateway's hosted fields, framed from its own host and started with the account's
 * public key, so the card's number and security code are typed into the gateway's frames and never reach
 * this system (PAY-1, PAY-2). Beginning one asks the gateway nothing: the provider names the checkout
 * with an id of its own, which it remembers for a day with what the checkout was begun for, and which its
 * script (`checkout.js`) hands back beside the one-time token the fields give. A completion is taken
 * only for a checkout it began under that id, for what it was begun with, and with an entry that names
 * that checkout, so an entry brought back from another checkout completes nothing. Completing turns the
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
 * in its events; a saved card carries its checkout's id as its `reference`, which its list is filtered
 * by. A repeat reads first, by those, and acts only when it finds nothing; a charge the gateway refuses
 * as made already is read again. So a charge is taken once however often it is asked, a lost answer is
 * found by the system's own id alone, and a refund asked again is answered as it now stands.
 *
 * A decline is a failed charge with one of the four reasons ({@see GatewayRecords::reasonOf()}); a card
 * it does not hold, and a refund past what is left of its charge, fail for good. It refuses as
 * `unavailable` only when nothing was done: a read that was not answered, settings that do not let it
 * call, or a call the gateway refused. A call that acts and is answered with the gateway's own failure,
 * or with what cannot be read, throws, and the gateway out of reach is a time-out: either way the outcome
 * is not known, and the charge is read again, or asked again under the same id.
 *
 * Its events are signed by nothing, so each is stored unproven and proven by asking the gateway for it by
 * its id, at the one fixed address, with the account's key ({@see askBack()}): the gateway answers only
 * this account's events, and a call that does not say what the gateway says of that event is refused.
 * What a proven event reports is answered in what processing it returns ({@see GatewayEvent}), for the
 * core to take. The listing of the cards saved in the account is written apart ({@see SavedCards}), and
 * adopting them is not declared until it is proven (MIG-10, MIG-12). No card number, token, key or call
 * body is ever logged.
 */
final readonly class AffiniPayProvider implements PaymentProvider, WebhookReceiver
{
    /** The gateway's hosted fields, at the version the provider's script is written for. */
    public const string FIELDS_SCRIPT = 'https://cdn.affinipay.com/hostedfields/1.5.3/fieldGen_1.5.3.js';

    /** The key of the payer's entry, and of the script's settings, that names the checkout. */
    public const string CHECKOUT_KEY = 'checkout';

    /** The most characters the gateway keeps as a transaction's `reference`. */
    private const int REFERENCE_MAX_LENGTH = 128;

    /** What a one-time token, a card's id or a transaction's id looks like, so it can be put in a path. */
    private const string GATEWAY_ID = '/^[A-Za-z0-9_-]{1,200}\z/';

    /** What the provider's own id for a checkout looks like. */
    private const string CHECKOUT_ID = '/^co_[0-9a-f]{32}\z/';

    /** The codes that say the method named is not there: a one-time token used or run out, or a card deleted. */
    private const array METHOD_GONE = ['resource_not_found', 'no_payment_method', 'no_card_details_or_token_present'];

    /** How long a begun checkout, and a charge to a card it does not hold, are remembered: a day. */
    private const int KEEP_SECONDS = ProviderCache::MAX_SECONDS;

    /**
     * @param  ProviderContext  $context  Its settings, and its memory of the checkouts it began.
     * @param  GatewayApi  $api  The gateway's API.
     * @param  ClockInterface  $clock  The time now.
     * @param  LoggerInterface  $log  The log.
     */
    public function __construct(
        private ProviderContext $context,
        private GatewayApi $api,
        private ClockInterface $clock,
        private LoggerInterface $log,
    ) {}

    /**
     * Ask the gateway which merchant the secret key belongs to, which proves the key and changes nothing,
     * and say whether the account is in test mode and whether the card fields can be shown.
     *
     * @throws ProviderTimedOut When the gateway cannot be reached in time.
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
     * of the provider's own, which it remembers with what the checkout is for. The same checkout begun
     * again is answered with the same id. Nothing is asked of the gateway yet.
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
        $for = self::checkoutFor($request->amount, $request->saveMethod);
        $begun = $this->begun($request->reference);
        $id = $begun !== null && $begun['for'] === $for ? $begun['id'] : 'co_'.bin2hex(random_bytes(16));
        $this->context->cache->put(self::checkoutKey($request->reference), json_encode(['id' => $id, 'for' => $for], JSON_THROW_ON_ERROR), self::KEEP_SECONDS);

        return new PaymentCheckoutStart(PaymentPresentation::fields([self::FIELDS_SCRIPT], self::checkoutHosts(), [
            'publicKey' => $settings->publicKey,
            'saveMethod' => $request->saveMethod,
            self::CHECKOUT_KEY => $id,
        ]), $id, $this->clock->now()->modify('+'.self::KEEP_SECONDS.' seconds'));
    }

    /**
     * Complete a checkout it began with the one-time token the hosted fields gave: charge it, save it as
     * a card and charge the card, or save it alone. A card saved for a charge that fails is deleted again.
     *
     * @param  PaymentCheckoutCompletion  $completion  The checkout, and the entry: the token as `token` beside the checkout's id.
     *
     * @throws ProviderTimedOut When the gateway cannot be reached in time.
     * @throws ProviderFailure When the gateway's answer to what it was asked to do cannot be read, or it
     *                         charged in a currency it was not asked to.
     */
    #[\Override]
    public function completeCheckout(PaymentCheckoutCompletion $completion): PaymentCheckoutOutcome|Refusal
    {
        $begun = $this->begun($completion->reference);
        if ($begun === null || $begun['for'] !== self::checkoutFor($completion->amount, $completion->saveMethod)
            || $completion->providerReference !== $begun['id'] || ($completion->entry[self::CHECKOUT_KEY] ?? null) !== $begun['id']) {
            return new Refusal(RefusalCode::Malformed, 'That card entry is not for this checkout. Begin the checkout again.', 'The provider completes only a checkout it began, as it was begun, from that checkout\'s own entry.');
        }
        $secretKey = $this->secretKey();
        if ($secretKey instanceof Refusal) {
            return $secretKey;
        }
        $token = $completion->entry['token'] ?? null;
        if (! is_string($token) || preg_match(self::GATEWAY_ID, $token) !== 1) {
            return new Refusal(RefusalCode::Malformed, 'The card fields gave nothing to pay with.', 'The entry holds no one-time token of the gateway\'s form under token.');
        }
        if (! $completion->saveMethod) {
            $charge = $this->charge($completion->reference, $token, $completion->amount, $completion->description, $secretKey);

            return $charge === null ? self::entryUsed() : ($charge instanceof Refusal ? $charge : new PaymentCheckoutOutcome($charge));
        }
        $card = $this->cardSavedFor($completion->reference, $secretKey);
        $savedNow = false;
        if ($card === null) {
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
            // finds the card by the checkout's id and charges it.
            throw new ProviderFailure('The payment gateway saved the card and then did not charge it.');
        }
        if ($charge instanceof Refusal) {
            return $charge;
        }
        if ($charge->outcome === PaymentOutcome::Failed) {
            $this->removeMethod($method->token);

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
     * @throws ProviderTimedOut When the gateway cannot be reached in time.
     * @throws ProviderFailure When the gateway's answer cannot be read, or it charged in a currency it was not asked to.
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
     * @throws ProviderTimedOut When the gateway cannot be reached in time.
     * @throws ProviderFailure When the gateway's answer cannot be read.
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
        if (preg_match(self::GATEWAY_ID, $request->chargeProviderReference) !== 1) {
            return new Refusal(RefusalCode::NotFound, 'The payment gateway has no such charge.', 'The charge\'s id is not of the gateway\'s form.');
        }
        $answer = $this->api->post('/v1/charges/'.$request->chargeProviderReference.'/refund', [
            'amount' => $request->amount->amount,
            'source_id' => $request->reference,
            'data' => [GatewayEvent::REFERENCE_KEY => $request->reference],
        ], $secretKey);
        $refund = $answer->record();
        if ($answer->succeeded() && $refund !== null) {
            return GatewayRecords::refund($refund, $request->reference, $now);
        }
        if ($answer->hasCode('resource_exists')) {
            $again = $this->bySource($request->reference, $secretKey);
            if (is_array($again)) {
                return GatewayRecords::refund($again, $request->reference, $now);
            }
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
     * @throws ProviderTimedOut When the gateway cannot be reached in time.
     * @throws ProviderFailure When the gateway's answer cannot be read.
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
     * @throws ProviderTimedOut When the gateway cannot be reached in time.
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
     * Prove a stored event by asking the gateway for it by its id (`GET /v1/events/{id}`), which answers
     * only the account's own: genuine when the gateway has that event and the call reports what the
     * gateway's copy reports. The gateway's id for the event names the call, so a second arrival is taken
     * once.
     *
     * @param  IncomingCall  $call  The call as it was stored.
     *
     * @throws ProviderTimedOut When the gateway cannot be reached in time.
     * @throws ProviderNonsense When the gateway answers with something that is not an event.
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
            throw new ProviderNonsense('The payment gateway answered an event with something that is not that event.');
        }
        $now = $this->clock->now();
        try {
            $says = $event->report($now);
        } catch (ProviderNonsense) {
            return CallProof::refused('It does not say what the payment gateway says of that event.');
        }
        if ($held->type !== $event->type || $held->recordKey() !== $event->recordKey() || $held->report($now) != $says) {
            return CallProof::refused('It does not say what the payment gateway says of that event.');
        }

        return CallProof::proven($event->recordKey(), null, $event->id);
    }

    /**
     * Answer what a proven event reports, for the core to take.
     *
     * @param  IncomingCall  $call  The call as it was stored.
     *
     * @throws ProviderNonsense When the event carries a record its reference does not describe.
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
     * the gateway's API, which the fields call to make the token. The manifest declares the same.
     */
    public static function checkoutHosts(): PaymentCheckoutHosts
    {
        return new PaymentCheckoutHosts(['cdn.affinipay.com'], ['cdn.affinipay.com'], ['api.affinipay.com', 'api.8am.com']);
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
     * @return PaymentCharge|Refusal|null Null when the gateway has no such method, and charged nothing: a
     *                                    token used or run out, or a card deleted or never saved.
     *
     * @throws ProviderTimedOut When the gateway cannot be reached in time.
     * @throws ProviderFailure When its answer cannot be read, or it charged in a currency it was not asked to.
     */
    private function charge(string $reference, #[\SensitiveParameter] string $method, Money $amount, string $description, #[\SensitiveParameter] string $secretKey): PaymentCharge|Refusal|null
    {
        $now = $this->clock->now();
        $made = $this->bySource($reference, $secretKey);
        if ($made instanceof Refusal) {
            return $made;
        }
        if ($made !== null) {
            return self::inCurrency(GatewayRecords::charge($made, $reference, $now), $amount);
        }
        $accountId = AffiniPaySettings::read($this->context->settings)->accountId;
        $answer = $this->api->post('/v1/charges', array_filter([
            'amount' => $amount->amount,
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
            if (is_array($again)) {
                return self::inCurrency(GatewayRecords::charge($again, $reference, $now), $amount);
            }
        }
        $decline = self::declineOf($answer);
        if ($decline !== null) {
            $this->log->info('Charge declined by the payment gateway', ['reference' => $reference, 'code' => $decline]);

            return new PaymentCharge($reference, null, PaymentOutcome::Failed, GatewayRecords::reasonOf($decline), $amount, $now, true, $decline);
        }
        if ($answer->status >= 400 && $answer->status < 500 && $answer->hasCode(...self::METHOD_GONE)) {
            return null;
        }

        return $this->refusedOrUnknown('make the charge', $answer);
    }

    /**
     * The card saved for a checkout already, under its id; null when there is none.
     *
     * @param  string  $reference  The checkout's id, kept as the card's `reference`.
     * @param  string  $secretKey  The account's secret key.
     * @return array<string, mixed>|Refusal|null
     *
     * @throws ProviderTimedOut When the gateway cannot be reached in time.
     */
    private function cardSavedFor(string $reference, #[\SensitiveParameter] string $secretKey): array|Refusal|null
    {
        $listed = $this->api->get('/v1/cards', ['reference' => $reference, 'page' => 1, 'page_size' => 1], $secretKey);
        $results = $listed->body['results'] ?? null;
        if (! $listed->succeeded() || ! is_array($results)) {
            return $this->unavailable('list its cards', $listed);
        }
        $first = $results[0] ?? null;
        if (is_array($first) && ($first['reference'] ?? null) === $reference && GatewayRecords::text($first, 'id') !== null) {
            /** @var array<string, mixed> $first A JSON object's keys are text. */
            return $first;
        }

        return null;
    }

    /**
     * Save a card from a one-time token, under its checkout's id.
     *
     * @param  string  $reference  The checkout's id, kept as the card's `reference`.
     * @param  string  $token  The one-time token.
     * @param  string  $secretKey  The account's secret key.
     * @return array<string, mixed>|PaymentFailureReason|Refusal|false The card; why the gateway declined
     *                                                                 to save it; false when the token is
     *                                                                 used or run out.
     *
     * @throws ProviderTimedOut When the gateway cannot be reached in time.
     * @throws ProviderFailure When its answer cannot be read.
     */
    private function saveCard(string $reference, #[\SensitiveParameter] string $token, #[\SensitiveParameter] string $secretKey): array|PaymentFailureReason|Refusal|false
    {
        $answer = $this->api->post('/v1/cards', ['token_id' => $token, 'reference' => $reference], $secretKey);
        $card = $answer->record();
        if ($answer->succeeded() && $card !== null) {
            return $card;
        }
        $decline = self::declineOf($answer);
        if ($decline !== null) {
            return GatewayRecords::reasonOf($decline);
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
     * @throws ProviderTimedOut When the gateway cannot be reached in time.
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
     * The checkout it began under a reference, with what it was begun for; null when it began none, or
     * has forgotten it.
     *
     * @param  string  $reference  The system's own id for the checkout's charge.
     * @return ?array{id: string, for: string}
     */
    private function begun(string $reference): ?array
    {
        $kept = json_decode((string) $this->context->cache->get(self::checkoutKey($reference)), true);
        if (! is_array($kept) || ! is_string($kept['id'] ?? null) || preg_match(self::CHECKOUT_ID, $kept['id']) !== 1 || ! is_string($kept['for'] ?? null)) {
            return null;
        }

        return ['id' => $kept['id'], 'for' => $kept['for']];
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
     * What a call that acts was answered with, when it was neither what was asked nor a decline: a refusal
     * of the gateway's own, a status of 400 to 499 other than a time-out, did nothing and is unavailable;
     * its own failure, or an answer that cannot be read, leaves the outcome unknown.
     *
     * @param  string  $what  What the gateway was asked to do.
     * @param  GatewayAnswer  $answer  Its answer.
     *
     * @throws ProviderFailure When the outcome is not known.
     */
    private function refusedOrUnknown(string $what, GatewayAnswer $answer): Refusal
    {
        if ($answer->status >= 400 && $answer->status < 500 && $answer->status !== 408) {
            return $this->unavailable($what, $answer);
        }

        throw new ProviderFailure("The payment gateway was asked to {$what} and answered with {$answer->describe()}, so whether it did is not known.");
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
     * What a checkout was begun for, as it is remembered and compared.
     *
     * @param  Money  $amount  What it charges.
     * @param  bool  $saveMethod  Whether it saves the card.
     */
    private static function checkoutFor(Money $amount, bool $saveMethod): string
    {
        return $amount->amount.' '.$amount->currency.($saveMethod ? ' save' : '');
    }

    /**
     * The key a begun checkout is remembered under.
     *
     * @param  string  $reference  The system's own id for its charge.
     */
    private static function checkoutKey(string $reference): string
    {
        return 'checkout:'.hash('sha256', $reference);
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
     * @throws ProviderFailure When it is in another currency, which an admin must look at.
     */
    private static function inCurrency(PaymentCharge $charge, Money $asked): PaymentCharge
    {
        if ($charge->amount->currency !== $asked->currency) {
            throw new ProviderFailure("The payment gateway charged in {$charge->amount->currency} where {$asked->currency} was asked; its account is in another currency than the organization's.");
        }

        return $charge;
    }
}
