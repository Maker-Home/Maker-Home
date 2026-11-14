<?php

declare(strict_types=1);

namespace Tests\Support\Integrations\DevelopmentProviders\SamplePayments;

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
use App\Contracts\Capabilities\PaymentSavedMethod;
use App\Contracts\Capabilities\ProviderCache;
use App\Contracts\Capabilities\ProviderContext;
use App\Contracts\Capabilities\SelfTestOutcome;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\PaymentFailureReason;
use App\Enums\Integrations\PaymentMethodKind;
use App\Enums\Integrations\PaymentOutcome;
use App\Support\Integrations\PaymentCardDigits;
use App\Support\Memberships\Money;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Psr\Clock\ClockInterface;

/**
 * The payment provider of a developer's machine and of the browser stage (docs/design.md INT-5, OPS-6,
 * PAY-1): a payment company that is nowhere but here. Its checkout shows plain test fields of its own,
 * mounted by its own script (`checkout.js` in this folder), whose values choose the outcome: `testOutcome`
 * for the checkout's charge, and `laterOutcome` for later charges to the method it saves. Each is
 * `succeeded`, `pending` or a failure reason. It holds no card and takes none: an entry that holds what
 * could be a card's number is refused. Nothing leaves the machine, and the registry lists it on a
 * developer's machine and at the stage alone.
 *
 * What it took, gave back and saved is kept in its short-lived memory for a day, which every process of
 * the machine shares, so a charge made by one process is read by another under the system's own
 * reference. A charge or a refund asked again under a reference it holds is answered as it stands and
 * never taken twice. A pending charge stays pending until it is read a minute or more after it was made,
 * and is then read as succeeded, so a page that waits on it sees it settle.
 */
final readonly class SamplePayments implements PaymentProvider
{
    /** How long it remembers what it did, in seconds: a day, the most its memory keeps. */
    private const int KEEP_SECONDS = ProviderCache::MAX_SECONDS;

    /** How long a pending charge stays pending, in seconds. */
    private const int PENDING_SECONDS = 60;

    /** What its tokens begin with. */
    private const string TOKEN_PREFIX = 'sample-pm-';

    /**
     * @param  ProviderContext  $context  Its memory.
     * @param  ClockInterface  $clock  The time now.
     */
    public function __construct(
        private ProviderContext $context,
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
     * Begin a checkout on its own test fields, loading nothing from outside.
     *
     * @param  PaymentCheckoutRequest  $request  What it is for.
     */
    #[\Override]
    public function beginCheckout(PaymentCheckoutRequest $request): PaymentCheckoutStart
    {
        return new PaymentCheckoutStart(
            PaymentPresentation::fields([], new PaymentCheckoutHosts, ['saveMethod' => $request->saveMethod]),
            'sample-co-'.$request->reference,
            $this->now()->addSeconds(self::KEEP_SECONDS)->toDateTimeImmutable(),
        );
    }

    /**
     * Complete a checkout with the outcome its fields chose.
     *
     * @param  PaymentCheckoutCompletion  $completion  The checkout and what its fields gave.
     */
    #[\Override]
    public function completeCheckout(PaymentCheckoutCompletion $completion): PaymentCheckoutOutcome|Refusal
    {
        if (PaymentCardDigits::anyHoldsCardNumber($completion->entry)) {
            return new Refusal(RefusalCode::Malformed, 'The sample fields take no card.', 'The entry holds what could be a card\'s number.');
        }
        $given = $completion->entry['testOutcome'] ?? null;
        $word = is_string($given) ? $given : '';
        $chosen = self::outcomeOf($word);
        if ($chosen === null) {
            return new Refusal(RefusalCode::Malformed, 'Choose an outcome in the sample fields.', 'The entry names no testOutcome the sample company knows.');
        }
        $later = $completion->entry['laterOutcome'] ?? $word;
        $saved = $completion->saveMethod && $chosen[0] !== PaymentOutcome::Failed
            ? $this->saveMethod(is_string($later) && self::outcomeOf($later) !== null ? $later : $word, $completion->reference)
            : null;
        if ($completion->amount->amount === 0) {
            return $saved === null ? new PaymentCheckoutOutcome(null, null, $chosen[1] ?? PaymentFailureReason::ProviderFault) : new PaymentCheckoutOutcome(null, $saved);
        }

        return new PaymentCheckoutOutcome($this->take($completion->reference, $completion->amount, $chosen[0], $chosen[1]), $saved);
    }

    /**
     * Charge a saved method, ending as it was saved to.
     *
     * @param  PaymentChargeRequest  $request  The charge.
     */
    #[\Override]
    public function chargeSavedMethod(PaymentChargeRequest $request): PaymentCharge|Refusal
    {
        $word = $this->context->cache->get('method:'.hash('sha256', $request->methodToken));
        $chosen = $word === null ? null : self::outcomeOf($word);
        if ($chosen === null) {
            return new Refusal(RefusalCode::NotFound, 'That method is not held by the sample company.', 'No method with that token was saved here in the last day.');
        }

        return $this->take($request->reference, $request->amount, $chosen[0], $chosen[1]);
    }

    /**
     * Give back all or part of a charge it took, once for each reference.
     *
     * @param  PaymentRefundRequest  $request  The refund.
     */
    #[\Override]
    public function refund(PaymentRefundRequest $request): PaymentRefund|Refusal
    {
        $kept = $this->context->cache->get('refund:'.$request->reference);
        if ($kept !== null) {
            return new PaymentRefund($request->reference, 'sample-re-'.$request->reference, PaymentOutcome::Succeeded, null, new Money((int) $kept, $request->amount->currency), $this->now()->toDateTimeImmutable());
        }
        $charge = $this->readCharge($request->chargeReference);
        if ($charge === null || $charge->outcome !== PaymentOutcome::Succeeded || $charge->providerReference !== $request->chargeProviderReference) {
            return new Refusal(RefusalCode::NotFound, 'That charge was not taken by the sample company.', 'No charge that succeeded is held under that reference and id.');
        }
        $this->context->cache->put('refund:'.$request->reference, (string) $request->amount->amount, self::KEEP_SECONDS);

        return new PaymentRefund($request->reference, 'sample-re-'.$request->reference, PaymentOutcome::Succeeded, null, $request->amount, $this->now()->toDateTimeImmutable());
    }

    /**
     * Forget a method. Its memory forgets nothing early, so the method is marked removed and is charged no
     * more.
     *
     * @param  string  $token  The token.
     */
    #[\Override]
    public function removeMethod(#[\SensitiveParameter] string $token): true
    {
        $this->context->cache->put('method:'.hash('sha256', $token), 'removed', self::KEEP_SECONDS);

        return true;
    }

    /**
     * A charge by the system's own reference; a pending one a minute old is read as succeeded.
     *
     * @param  string  $reference  The reference.
     */
    #[\Override]
    public function readCharge(string $reference): ?PaymentCharge
    {
        $kept = $this->context->cache->get('charge:'.$reference);
        $data = $kept === null ? null : json_decode($kept, true);
        if (! is_array($data) || ! is_string($data['outcome'] ?? null) || ! is_int($data['amount'] ?? null) || ! is_string($data['currency'] ?? null) || ! is_int($data['at'] ?? null)) {
            return null;
        }
        $outcome = PaymentOutcome::from($data['outcome']);
        $reason = is_string($data['reason'] ?? null) ? PaymentFailureReason::from($data['reason']) : null;
        $at = new \DateTimeImmutable('@'.$data['at']);
        if ($outcome === PaymentOutcome::Pending && $this->now()->getTimestamp() - $data['at'] >= self::PENDING_SECONDS) {
            [$outcome, $at] = [PaymentOutcome::Succeeded, $at->modify('+'.self::PENDING_SECONDS.' seconds')];
        }

        return new PaymentCharge($reference, $outcome === PaymentOutcome::Failed ? null : 'sample-ch-'.$reference, $outcome, $reason, new Money($data['amount'], $data['currency']), $at, true, $reason === null ? null : 'sample_'.$reason->value);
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
     * Take money once for a reference: a reference it holds is answered as it stands.
     *
     * @param  string  $reference  The system's own reference.
     * @param  Money  $amount  The amount.
     * @param  PaymentOutcome  $outcome  How it ends.
     * @param  ?PaymentFailureReason  $reason  Why, when it fails.
     */
    private function take(string $reference, Money $amount, PaymentOutcome $outcome, ?PaymentFailureReason $reason): PaymentCharge
    {
        $held = $this->readCharge($reference);
        if ($held !== null) {
            return $held;
        }
        $at = $this->now();
        $this->context->cache->put('charge:'.$reference, json_encode(['outcome' => $outcome->value, 'reason' => $reason?->value, 'amount' => $amount->amount, 'currency' => $amount->currency, 'at' => $at->getTimestamp()], JSON_THROW_ON_ERROR), self::KEEP_SECONDS);
        if ($outcome !== PaymentOutcome::Failed) {
            $this->context->cache->put('taken:'.$reference, (string) ($this->timesTaken($reference) + 1), self::KEEP_SECONDS);
        }

        return new PaymentCharge($reference, $outcome === PaymentOutcome::Failed ? null : 'sample-ch-'.$reference, $outcome, $reason, $amount, $at->toDateTimeImmutable(), true, $reason === null ? null : 'sample_'.$reason->value);
    }

    /**
     * Save a method whose later charges end as a word chooses.
     *
     * @param  string  $word  The word.
     * @param  string  $reference  The checkout's reference, which makes the token its own.
     */
    private function saveMethod(string $word, string $reference): PaymentSavedMethod
    {
        $token = self::TOKEN_PREFIX.hash('sha256', $reference);
        $this->context->cache->put('method:'.hash('sha256', $token), $word, self::KEEP_SECONDS);

        return new PaymentSavedMethod($token, PaymentMethodKind::Card, 'Sample', '0000', 12, (int) $this->now()->addYears(3)->format('Y'));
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
