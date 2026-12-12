<?php

declare(strict_types=1);

namespace Tests\Support\Integrations\DevelopmentPlugins\SamplePayments;

use App\Contracts\Capabilities\PaymentCharge;
use App\Contracts\Capabilities\PaymentChargeRequest;
use App\Contracts\Capabilities\PaymentCheckout;
use App\Contracts\Capabilities\PaymentCheckoutCompletion;
use App\Contracts\Capabilities\PaymentCheckoutHosts;
use App\Contracts\Capabilities\PaymentCheckoutRequest;
use App\Contracts\Capabilities\PaymentCheckoutResult;
use App\Contracts\Capabilities\PaymentInterface;
use App\Contracts\Capabilities\PaymentPresentation;
use App\Contracts\Capabilities\PaymentRefund;
use App\Contracts\Capabilities\PaymentRefundRequest;
use App\Contracts\Capabilities\PluginCache;
use App\Contracts\Capabilities\PluginContext;
use App\Contracts\Capabilities\SavedPaymentMethod;
use App\Contracts\Capabilities\SelfTestOutcome;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\PaymentFailureReason;
use App\Enums\Integrations\PaymentMethodType;
use App\Enums\Integrations\PaymentOutcome;
use App\Support\Integrations\PaymentCardDigits;
use App\Support\Memberships\Money;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Psr\Clock\ClockInterface;

/**
 * The payment plugin of a developer's machine and of the browser stage (docs/design.md INT-5, OPS-6,
 * PAY-1): it plays a payment company that is nowhere but here, and is held to the same contract as any
 * plugin. Its checkout shows plain test fields of its own, mounted by its own script (`checkout.js` in
 * this folder), whose values choose the outcome: `testOutcome` for the checkout's charge, `laterOutcome` for later
 * charges to the method it saves, each `succeeded`, `pending` or a failure reason, and `refundOutcome`
 * for refunds of the charge, or of later charges to the method, `succeeded`, `pending` or a reason. It
 * holds no card and takes none: an entry that holds what could be a card's number is refused. Nothing
 * leaves the machine, and the registry lists it on a developer's machine and at the stage alone.
 *
 * What it began, took and gave back is kept in its short-lived memory for a day, which every process of
 * the machine shares, so a charge made by one process is read by another under the system's own
 * reference. A method it saves is kept nowhere: its token says how its later charges and their refunds
 * end, sealed with a key this machine makes once and keeps as the plugin's own secret, so the method
 * lasts through restarts, a cleared memory and the days passing, and a token from any other machine is
 * no method. Its hints are a test card's: the brand in words and the last four digits 4242, never a
 * whole number. A method removed is marked so in the plugin's own store, and stays removed. A checkout completes only as it was begun, from the entry its own script gave for it. A
 * charge or a refund asked again under a reference it holds is answered as it now stands and never made
 * twice; a refund gives back no more than is left of its charge, and one past that fails for good; a
 * charge to a method it did not make on this machine, or removed, fails for good. A pending
 * charge or refund stays pending until it is read a minute or more after it was made, and is then read
 * as succeeded, so a page that waits on it sees it settle.
 */
final readonly class SamplePayments implements PaymentInterface
{
    /** How long it remembers what it did, in seconds: a day, the most its memory keeps. */
    private const int KEEP_SECONDS = PluginCache::MAX_SECONDS;

    /** How long a pending charge or refund stays pending, in seconds. */
    private const int PENDING_SECONDS = 60;

    /** What its tokens begin with. */
    private const string TOKEN_PREFIX = 'sample-pm-';

    /** The brand a saved method's hints name, as a payment company names its test card. */
    private const string CARD_BRAND = 'Visa';

    /** The last four digits a saved method's hints give, those of the test card every company uses. */
    private const string CARD_LAST_FOUR = '4242';

    /**
     * @param  PluginContext  $context  Its memory.
     * @param  ClockInterface  $clock  The time now.
     */
    public function __construct(
        private PluginContext $context,
        private ClockInterface $clock,
    ) {}

    /**
     * It always passes: there is nothing outside to reach.
     */
    #[\Override]
    public function selfTest(): SelfTestOutcome
    {
        return new SelfTestOutcome(true, 'The sample payment company is on this machine, and its test fields choose each outcome.');
    }

    /**
     * Begin a checkout on its own test fields, loading nothing from outside, and remember it as begun.
     *
     * @param  PaymentCheckoutRequest  $request  What it is for.
     */
    #[\Override]
    public function createCheckout(PaymentCheckoutRequest $request): PaymentCheckout
    {
        $id = 'sample-co-'.$request->referenceId;
        $this->context->cache->put('checkout:'.$request->referenceId, json_encode(['amount' => $request->amount->amount, 'currency' => $request->amount->currency, 'saveMethod' => $request->saveMethod], JSON_THROW_ON_ERROR), self::KEEP_SECONDS);

        return new PaymentCheckout(
            PaymentPresentation::fields([], new PaymentCheckoutHosts, ['checkout' => $id, 'saveMethod' => $request->saveMethod]),
            $id,
            $this->now()->addSeconds(self::KEEP_SECONDS)->toDateTimeImmutable(),
        );
    }

    /**
     * Complete a checkout it began, as it was begun, with the outcome its fields chose.
     *
     * @param  PaymentCheckoutCompletion  $completion  The checkout and what its fields gave.
     */
    #[\Override]
    public function completeCheckout(PaymentCheckoutCompletion $completion): PaymentCheckoutResult|Refusal
    {
        if (PaymentCardDigits::payerEntry()->anyHolds($completion->entry)) {
            return new Refusal(RefusalCode::InvalidArgument, 'The sample fields take no card.', 'The entry holds what could be a card\'s number.');
        }
        $kept = $this->context->cache->get('checkout:'.$completion->referenceId);
        $begun = $kept === null ? null : json_decode($kept, true);
        $id = 'sample-co-'.$completion->referenceId;
        if (! is_array($begun) || $begun !== ['amount' => $completion->amount->amount, 'currency' => $completion->amount->currency, 'saveMethod' => $completion->saveMethod]
            || $completion->providerReference !== $id || ($completion->entry['checkout'] ?? null) !== $id) {
            return new Refusal(RefusalCode::InvalidArgument, 'That entry is not for this checkout.', 'The sample company completes only a checkout it began, as it was begun, from that checkout\'s own entry.');
        }
        $given = $completion->entry['testOutcome'] ?? null;
        $word = is_string($given) ? $given : '';
        $chosen = self::outcomeOf($word);
        if ($chosen === null) {
            return new Refusal(RefusalCode::InvalidArgument, 'Choose an outcome in the sample fields.', 'The entry names no testOutcome the sample company knows.');
        }
        $refunds = $completion->entry['refundOutcome'] ?? null;
        $refundWord = is_string($refunds) && self::outcomeOf($refunds) !== null ? $refunds : PaymentOutcome::Succeeded->value;
        $later = $completion->entry['laterOutcome'] ?? $word;
        $saved = $completion->saveMethod && $chosen[0] !== PaymentOutcome::Failed
            ? $this->saveMethod(is_string($later) && self::outcomeOf($later) !== null ? $later : $word, $completion->referenceId, $refundWord)
            : null;
        if ($completion->amount->amount === 0) {
            return $saved === null ? new PaymentCheckoutResult(null, null, $chosen[1] ?? PaymentFailureReason::CompanyFault) : new PaymentCheckoutResult(null, $saved);
        }

        return new PaymentCheckoutResult($this->take($completion->referenceId, $completion->amount, $chosen[0], $chosen[1], $refundWord), $saved);
    }

    /**
     * Charge a saved method, ending as it was saved to; a token it did not make on this machine, and a
     * method removed, fail for good.
     *
     * @param  PaymentChargeRequest  $request  The charge.
     */
    #[\Override]
    public function chargePaymentMethod(PaymentChargeRequest $request): PaymentCharge
    {
        $method = $this->methodOf($request->methodToken);
        $chosen = $method === null ? null : self::outcomeOf($method['later']);
        $refundWord = $method['refunds'] ?? PaymentOutcome::Succeeded->value;

        return $this->take($request->referenceId, $request->amount, ...($chosen ?? [PaymentOutcome::Failed, PaymentFailureReason::NeverWorks]), refundWord: $refundWord);
    }

    /**
     * Give back all or part of a charge it took, once for each reference, never more than is left of
     * it, ending as the charge's fields chose; a refund asked again is answered as it now stands.
     *
     * @param  PaymentRefundRequest  $request  The refund.
     */
    #[\Override]
    public function refund(PaymentRefundRequest $request): PaymentRefund|Refusal
    {
        $kept = $this->readRefund($request->referenceId);
        if ($kept !== null) {
            return $kept;
        }
        $charge = $this->getCharge($request->chargeReferenceId);
        if ($charge === null || $charge->outcome !== PaymentOutcome::Succeeded || $charge->providerReference !== $request->chargeProviderReference) {
            return new Refusal(RefusalCode::NotFound, 'That charge was not taken by the sample company.', 'No charge that succeeded is held under that reference and id.');
        }
        $data = $this->kept('charge:'.$request->chargeReferenceId);
        $given = (int) ($this->context->cache->get('refunded:'.$request->chargeReferenceId) ?? 0);
        if ($given + $request->amount->amount > $charge->amount->amount) {
            [$outcome, $reason] = [PaymentOutcome::Failed, PaymentFailureReason::NeverWorks];
        } else {
            [$outcome, $reason] = self::outcomeOf(is_string($data['refunds'] ?? null) ? $data['refunds'] : PaymentOutcome::Succeeded->value) ?? [PaymentOutcome::Succeeded, null];
        }
        if ($outcome !== PaymentOutcome::Failed) {
            $this->context->cache->put('refunded:'.$request->chargeReferenceId, (string) ($given + $request->amount->amount), self::KEEP_SECONDS);
            $this->context->cache->put('givenBack:'.$request->referenceId, (string) ($this->timesGivenBack($request->referenceId) + 1), self::KEEP_SECONDS);
        }
        $record = ['outcome' => $outcome->value, 'reason' => $reason?->value, 'amount' => $request->amount->amount, 'currency' => $request->amount->currency, 'at' => $this->now()->getTimestamp()];
        $this->context->cache->put('refund:'.$request->referenceId, json_encode($record, JSON_THROW_ON_ERROR), self::KEEP_SECONDS);

        // Its memory keeps a value once the transaction it was asked in has ended, so the refund is
        // answered as it was just made, never read back.
        return $this->refundFrom($request->referenceId, $record);
    }

    /**
     * Forget a method: it is marked removed in the plugin's own store, which lasts, and is charged no more.
     *
     * @param  string  $token  The token.
     */
    #[\Override]
    public function deletePaymentMethod(#[\SensitiveParameter] string $token): true
    {
        $key = self::methodKey($token);
        if ($this->context->store->get('removed:'.$key) === null && $this->context->cache->get('method:'.$key) !== null) {
            $this->context->cache->put('methodsHeld', (string) max(0, $this->methodsHeld() - 1), self::KEEP_SECONDS);
        }
        $this->context->store->put('removed:'.$key, true);

        return true;
    }

    /**
     * A charge by the system's own reference; a pending one a minute old is read as succeeded.
     *
     * @param  string  $referenceId  The reference.
     */
    #[\Override]
    public function getCharge(string $referenceId): ?PaymentCharge
    {
        $data = $this->kept('charge:'.$referenceId);

        return $data === null ? null : $this->chargeFrom($referenceId, $data);
    }

    /**
     * A charge as its record says it stands now.
     *
     * @param  string  $reference  The reference.
     * @param  array{outcome: string, reason: ?string, amount: int, currency: string, at: int, refunds?: string}  $data  Its record.
     */
    private function chargeFrom(string $reference, array $data): PaymentCharge
    {
        [$outcome, $reason, $at] = $this->standing($data);

        return new PaymentCharge($reference, $outcome === PaymentOutcome::Failed ? null : 'sample-ch-'.$reference, $outcome, $reason, new Money((int) $data['amount'], (string) $data['currency']), $at, true, $reason === null ? null : 'sample_'.$reason->value);
    }

    /**
     * How many times money was taken under a reference, for a test.
     *
     * @param  string  $reference  The reference.
     */
    public function timesTaken(string $reference): int
    {
        return (int) ($this->context->cache->get('taken:'.$reference) ?? 0);
    }

    /**
     * How many of the methods it saved it holds now, none removed, for a test.
     */
    public function methodsHeld(): int
    {
        return (int) ($this->context->cache->get('methodsHeld') ?? 0);
    }

    /**
     * How many times money was given back, or began to be, under a refund's reference, for a test.
     *
     * @param  string  $reference  The refund's reference.
     */
    public function timesGivenBack(string $reference): int
    {
        return (int) ($this->context->cache->get('givenBack:'.$reference) ?? 0);
    }

    /**
     * A refund by the system's own reference, as it now stands; null for one it was never asked for.
     *
     * @param  string  $reference  The refund's reference.
     */
    private function readRefund(string $reference): ?PaymentRefund
    {
        $data = $this->kept('refund:'.$reference);

        return $data === null ? null : $this->refundFrom($reference, $data);
    }

    /**
     * A refund as its record says it stands now.
     *
     * @param  string  $reference  The refund's reference.
     * @param  array{outcome: string, reason: ?string, amount: int, currency: string, at: int, refunds?: string}  $data  Its record.
     */
    private function refundFrom(string $reference, array $data): PaymentRefund
    {
        [$outcome, $reason, $at] = $this->standing($data);

        return new PaymentRefund($reference, $outcome === PaymentOutcome::Failed ? null : 'sample-re-'.$reference, $outcome, $reason, new Money((int) $data['amount'], (string) $data['currency']), $at);
    }

    /**
     * What its memory keeps under a key, when it is a charge's or a refund's record.
     *
     * @param  string  $key  The key.
     * @return ?array{outcome: string, reason: ?string, amount: int, currency: string, at: int, refunds?: string}
     */
    private function kept(string $key): ?array
    {
        $kept = $this->context->cache->get($key);
        $data = $kept === null ? null : json_decode($kept, true);
        if (! is_array($data) || ! is_string($data['outcome'] ?? null) || PaymentOutcome::tryFrom($data['outcome']) === null || ! is_int($data['amount'] ?? null)
            || ! is_string($data['currency'] ?? null) || ! is_int($data['at'] ?? null)) {
            return null;
        }

        /** @var array{outcome: string, reason: ?string, amount: int, currency: string, at: int, refunds?: string} $data */
        return $data;
    }

    /**
     * Where a kept charge or refund stands now: a pending one a minute old has succeeded.
     *
     * @param  array{outcome: string, reason: ?string, amount: int, currency: string, at: int, refunds?: string}  $data  What was kept.
     * @return array{0: PaymentOutcome, 1: ?PaymentFailureReason, 2: \DateTimeImmutable}
     */
    private function standing(array $data): array
    {
        $outcome = PaymentOutcome::from($data['outcome']);
        $reason = is_string($data['reason'] ?? null) ? PaymentFailureReason::tryFrom($data['reason']) : null;
        $at = new \DateTimeImmutable('@'.$data['at']);
        if ($outcome === PaymentOutcome::Pending && $this->now()->getTimestamp() - $data['at'] >= self::PENDING_SECONDS) {
            return [PaymentOutcome::Succeeded, null, $at->modify('+'.self::PENDING_SECONDS.' seconds')];
        }

        return [$outcome, $outcome === PaymentOutcome::Failed ? ($reason ?? PaymentFailureReason::CompanyFault) : null, $at];
    }

    /**
     * The start of the token of the method saved under a reference: the same for the same reference, its
     * digest written with each digit as a letter (0 as g to 9 as p), so no token, however the digest falls,
     * reads as a card's number. The token goes on with its method's outcomes and its seal.
     *
     * @param  string  $reference  The system's own reference.
     */
    public static function tokenFor(string $reference): string
    {
        return self::TOKEN_PREFIX.self::letters(hash('sha256', $reference));
    }

    /**
     * Take money once for a reference: a reference it holds is answered as it stands.
     *
     * @param  string  $reference  The system's own reference.
     * @param  Money  $amount  The amount.
     * @param  PaymentOutcome  $outcome  How it ends.
     * @param  ?PaymentFailureReason  $reason  Why, when it fails.
     * @param  string  $refundWord  How a refund of it ends.
     */
    private function take(string $reference, Money $amount, PaymentOutcome $outcome, ?PaymentFailureReason $reason, string $refundWord = 'succeeded'): PaymentCharge
    {
        $held = $this->getCharge($reference);
        if ($held !== null) {
            return $held;
        }
        $record = ['outcome' => $outcome->value, 'reason' => $reason?->value, 'amount' => $amount->amount, 'currency' => $amount->currency, 'at' => $this->now()->getTimestamp(), 'refunds' => $refundWord];
        $this->context->cache->put('charge:'.$reference, json_encode($record, JSON_THROW_ON_ERROR), self::KEEP_SECONDS);
        if ($outcome !== PaymentOutcome::Failed) {
            $this->context->cache->put('taken:'.$reference, (string) ($this->timesTaken($reference) + 1), self::KEEP_SECONDS);
        }

        // Its memory keeps a value once the transaction it was asked in has ended, so the charge is
        // answered as it was just made, never read back.
        return $this->chargeFrom($reference, $record);
    }

    /**
     * Save a method whose later charges end as a word chooses, and whose charges' refunds end as another does.
     *
     * @param  string  $word  The word for its later charges.
     * @param  string  $reference  The checkout's reference, which makes the token its own.
     * @param  string  $refundWord  The word for refunds of its charges.
     */
    private function saveMethod(string $word, string $reference, string $refundWord): SavedPaymentMethod
    {
        $body = self::tokenFor($reference).'-'.$word.'-'.$refundWord;
        $token = $body.'-'.self::letters(hash_hmac('sha256', $body, $this->machineKey()));
        $key = self::methodKey($token);
        if ($this->context->store->get('removed:'.$key) === null && $this->context->cache->get('method:'.$key) === null) {
            $this->context->cache->put('method:'.$key, '1', self::KEEP_SECONDS);
            $this->context->cache->put('methodsHeld', (string) ($this->methodsHeld() + 1), self::KEEP_SECONDS);
        }

        return new SavedPaymentMethod($token, PaymentMethodType::Card, self::CARD_BRAND, self::CARD_LAST_FOUR, 12, (int) $this->now()->addYears(3)->format('Y'));
    }

    /**
     * What a token says of its method, where it is one this plugin made on this machine and not removed:
     * how its later charges and their refunds end. Nothing about a method is remembered: its token says it,
     * and its last part is a seal made with a key of this machine's own, so a token from anywhere else,
     * or one altered, is no method at all.
     *
     * @param  string  $token  The token.
     * @return ?array{later: string, refunds: string}
     */
    private function methodOf(#[\SensitiveParameter] string $token): ?array
    {
        if (! str_starts_with($token, self::TOKEN_PREFIX)) {
            return null;
        }
        $parts = explode('-', substr($token, strlen(self::TOKEN_PREFIX)));
        if (count($parts) !== 4) {
            return null;
        }
        [, $later, $refunds, $seal] = $parts;
        $body = substr($token, 0, strlen($token) - strlen($seal) - 1);
        if (! hash_equals(self::letters(hash_hmac('sha256', $body, $this->machineKey())), $seal)
            || self::outcomeOf($later) === null || self::outcomeOf($refunds) === null
            || $this->context->store->get('removed:'.self::methodKey($token)) !== null) {
            return null;
        }

        return ['later' => $later, 'refunds' => $refunds];
    }

    /**
     * The key this machine seals its tokens with: made the first time it is asked, and kept as the plugin's
     * own secret in its own store, which a restart, a cleared memory and the days passing leave in place.
     */
    private function machineKey(): string
    {
        $key = $this->context->store->getSecret('tokenSealKey');
        if ($key === null) {
            $key = bin2hex(random_bytes(32));
            $this->context->store->putSecret('tokenSealKey', $key);
        }

        return $key;
    }

    /**
     * The key a method is kept under in the plugin's own store and memory: its token's digest, so no token
     * is written there.
     *
     * @param  string  $token  The token.
     */
    private static function methodKey(#[\SensitiveParameter] string $token): string
    {
        return hash('sha256', $token);
    }

    /**
     * A digest written with each digit as a letter (0 as g to 9 as p), so it never reads as a card's number.
     *
     * @param  string  $digest  The digest, in hex.
     */
    private static function letters(string $digest): string
    {
        return strtr($digest, '0123456789', 'ghijklmnop');
    }

    /**
     * The outcome a word chooses; null for a word that chooses none.
     *
     * @param  string  $word  The word.
     * @return ?array{0: PaymentOutcome, 1: ?PaymentFailureReason}
     */
    private static function outcomeOf(string $word): ?array
    {
        $outcome = PaymentOutcome::tryFrom($word);
        if ($outcome === PaymentOutcome::Succeeded || $outcome === PaymentOutcome::Pending) {
            return [$outcome, null];
        }
        $reason = PaymentFailureReason::tryFrom($word);

        return $reason === null ? null : [PaymentOutcome::Failed, $reason];
    }

    /**
     * The time now.
     */
    private function now(): CarbonImmutable
    {
        return CarbonImmutable::instance($this->clock->now());
    }
}
