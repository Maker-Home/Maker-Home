<?php

declare(strict_types=1);

namespace App\Services\CheckoutGuard;

use App\Contracts\Payments\CheckoutAttempt;
use App\Contracts\Payments\CheckoutGuard;
use App\Contracts\System\Alerts;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\CheckoutGuard\CheckoutGuardSource;
use App\Enums\CheckoutGuard\CheckoutGuardState;
use App\Services\RateLimits\AfterTransactions;
use App\Services\RateLimits\SourceLimiter;
use App\Services\SignInPages\AddressFingerprints;
use App\Support\CheckoutGuard\CountedSource;
use App\Support\Refusal;
use App\Support\Secrets\KeyPurpose;
use App\Support\Secrets\Keyring;
use Carbon\CarbonImmutable;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * The checkout guard (docs/design.md SEC-12, SEC-15, SEC-29, SEC-63, W-69): the one answer to whether a
 * checkout may start, judged by how every checkout before it ended.
 *
 * Each outcome is counted across every public payment form together, by the caller's address (an IPv6
 * one by its /64), by the email address typed, by the payment method's fingerprint where its plugin gives
 * one, by the link it came through and by its event ({@see CheckoutAttemptCounts}). Once any one of
 * those sources has the first number of declines in the window, every checkout asks a challenge first,
 * through the challenge plugin ({@see CheckoutChallenges}), and the admins are alerted. Once one has the
 * second number since checkout was last resumed, public checkout pauses by itself and the admins are
 * alerted again; it stays paused until an admin resumes it. Both numbers and the window are settings, and
 * the second is always above the first, so a challenge comes before the pause ({@see CheckoutConditions}).
 *
 * What it costs an honest person (SEC-63): while a challenge is asked, one more step; while checkout is
 * paused, no public payment. A signed-in member paying their own invoice is not on a public form, and is
 * neither challenged nor paused, so the declines of others never keep them out; their outcomes are
 * counted as any other. Anyone else meets the guard failing closed: a challenge that cannot be shown or
 * judged, and counts or a pause that cannot be read, answer that checkout is paused.
 *
 * It may be asked inside a transaction. It reads the counts as they stand, and writes each count, any
 * pause it makes and its alerts once the outermost transaction has ended, committed or rolled back
 * ({@see AfterTransactions}), so a decline noted in a call that rolls back is still counted, once. The
 * alerts go to the admins' shared place and name no value: a kind of source and a number, never an
 * address, an email address or a card.
 */
final readonly class CountingCheckoutGuard implements CheckoutGuard
{
    /** The purpose of the key a payment method's fingerprint is counted under. */
    public const string METHOD_PURPOSE_NAME = 'checkoutMethodFingerprints';

    /**
     * @param  CheckoutConditions  $conditions  How checkout stands, and the numbers.
     * @param  CheckoutAttemptCounts  $counts  The counts.
     * @param  CheckoutPauses  $pauses  The pauses.
     * @param  CheckoutChallenges  $challenges  The challenge plugin.
     * @param  AfterTransactions  $after  Writes once the outermost transaction has ended.
     * @param  Alerts  $alerts  The admins' shared place.
     * @param  AddressFingerprints  $emails  The one form an email address is counted by.
     * @param  Keyring  $keyring  The key a method's fingerprint is counted under.
     * @param  ClockInterface  $clock  The time now.
     * @param  LoggerInterface  $log  The log.
     */
    public function __construct(
        private CheckoutConditions $conditions,
        private CheckoutAttemptCounts $counts,
        private CheckoutPauses $pauses,
        private CheckoutChallenges $challenges,
        private AfterTransactions $after,
        private Alerts $alerts,
        private AddressFingerprints $emails,
        private Keyring $keyring,
        private ClockInterface $clock,
        private LoggerInterface $log,
    ) {}

    /**
     * Whether a checkout may start: a signed-in member paying their own invoice always may; any other is
     * refused while public checkout is paused, and asked a challenge while one is asked.
     *
     * @param  CheckoutAttempt  $attempt  Who starts it.
     * @param  ?string  $challengeAnswer  The answer to the challenge, as sent: the challenge's id as it was
     *                                    given, a full stop, and the response; null for none.
     */
    #[\Override]
    public function mayStart(CheckoutAttempt $attempt, ?string $challengeAnswer): true|Refusal
    {
        if ($attempt->payerPersonId !== null) {
            return true;
        }
        $condition = $this->conditions->now();
        if ($condition->state === CheckoutGuardState::Open) {
            return true;
        }
        if ($condition->state === CheckoutGuardState::Paused) {
            return self::paused($condition->pause === null
                ? 'The checkout guard cannot read its counts or its pauses, so it refuses.'
                : 'Public checkout is paused until an admin resumes it (SEC-12).');
        }
        if ($challengeAnswer === null) {
            if (! $this->challenges->canAsk()) {
                return self::paused('A challenge is asked before every checkout, and no challenge plugin can be had to show one.');
            }

            return self::challengeNeeded('A challenge is asked before every checkout: read checkoutState for it, and send its answer.');
        }
        $passed = $this->challenges->passes($challengeAnswer, $attempt->address);
        if ($passed instanceof Refusal) {
            $this->log->warning('A checkout\'s challenge could not be judged', ['code' => $passed->code->value]);

            return self::paused('A challenge is asked before every checkout, and the challenge plugin cannot judge an answer now.');
        }

        return $passed ? true : self::challengeNeeded('The answer to the challenge did not pass: read checkoutState for a new challenge, and send its answer.');
    }

    /**
     * Count how a checkout ended, once the outermost transaction has ended, and alert or pause where the
     * count reaches a number.
     *
     * @param  CheckoutAttempt  $attempt  Who started it.
     * @param  ?string  $methodFingerprint  The plugin's fingerprint of the payment method; null for none.
     * @param  bool  $paid  Whether it was paid; false for a decline.
     */
    #[\Override]
    public function noteOutcome(CheckoutAttempt $attempt, ?string $methodFingerprint, bool $paid): void
    {
        $sources = $this->sources($attempt, $methodFingerprint);
        $at = CarbonImmutable::instance($this->clock->now())->utc();
        $this->after->run(function () use ($sources, $paid, $at): void {
            $this->counts->note($sources, $paid, $at);
            if (! $paid) {
                $this->judge($sources, $at);
            }
        });
    }

    /**
     * The sources an attempt's outcome is counted by.
     *
     * @param  CheckoutAttempt  $attempt  The attempt.
     * @param  ?string  $methodFingerprint  The method's fingerprint, if its plugin gave one.
     * @return list<CountedSource>
     */
    public function sources(CheckoutAttempt $attempt, ?string $methodFingerprint): array
    {
        $sources = [new CountedSource(CheckoutGuardSource::Address, SourceLimiter::countedAs(trim($attempt->address)))];
        if ($attempt->email !== null && trim($attempt->email) !== '') {
            $sources[] = new CountedSource(CheckoutGuardSource::EmailAddress, $this->emails->of($attempt->email));
        }
        if ($methodFingerprint !== null && $methodFingerprint !== '') {
            $key = $this->keyring->derivedKey(new KeyPurpose(self::METHOD_PURPOSE_NAME, 1));
            $sources[] = new CountedSource(CheckoutGuardSource::PaymentMethod, hash_hmac('sha256', $methodFingerprint, $key));
        }
        if ($attempt->linkId !== null && $attempt->linkId !== '') {
            $sources[] = new CountedSource(CheckoutGuardSource::Link, $attempt->linkId);
        }
        if ($attempt->eventId !== null && $attempt->eventId !== '') {
            $sources[] = new CountedSource(CheckoutGuardSource::Event, $attempt->eventId);
        }

        return $sources;
    }

    /**
     * After a decline is counted: alert for each source that has just reached the first number, and pause
     * public checkout when one has reached the second since it was last resumed.
     *
     * @param  list<CountedSource>  $sources  The decline's sources.
     * @param  CarbonImmutable  $at  When it ended.
     */
    private function judge(array $sources, CarbonImmutable $at): void
    {
        $windowStart = $this->conditions->windowStart($at);
        $inWindow = $this->counts->declinesOf($sources, $windowStart);
        if ($inWindow === null) {
            return;
        }
        $challengeAt = $this->conditions->challengeDeclines();
        $minutes = $this->conditions->windowMinutes();
        foreach ($sources as $index => $source) {
            if ($inWindow[$index] === $challengeAt) {
                $this->alert(
                    "Checkout now asks a challenge before every payment: {$challengeAt} declines in {$minutes} minutes from {$source->kind->words()}. See the checkout alerts.",
                    'checkoutGuard.challenge.'.$source->kind->value.'.'.hash('sha256', $source->key).'.'.$at->startOfMinute()->getTimestamp(),
                );
            }
        }

        $resumed = $this->pauses->lastResumedAt();
        $countFrom = $resumed === null ? $windowStart : $resumed->startOfMinute()->addMinute();
        $sinceResumed = $countFrom->greaterThan($windowStart) ? $this->counts->declinesOf($sources, $countFrom) : $inWindow;
        if ($sinceResumed === null) {
            return;
        }
        $pauseAt = $this->conditions->pauseDeclines();
        foreach ($sources as $index => $source) {
            if ($sinceResumed[$index] < $pauseAt) {
                continue;
            }
            $reason = "{$sinceResumed[$index]} declines in {$minutes} minutes from {$source->kind->words()}.";
            $pause = $this->pauses->pauseForDeclines($reason);
            if ($pause !== null) {
                $this->log->warning('Public checkout paused itself', ['checkoutPauseId' => $pause->public_id, 'source' => $source->kind->value]);
                $this->alert("Public checkout has paused itself: {$reason} Nothing is paid through a public form until an admin resumes it.", 'checkoutGuard.pause.'.$pause->public_id);
            }

            return;
        }
    }

    /**
     * Post an alert to the admins' shared place; one that cannot be posted is logged.
     *
     * @param  string  $text  The alert, which names no value.
     * @param  string  $idempotencyKey  What the transport is given, so a retry posts once.
     */
    private function alert(string $text, string $idempotencyKey): void
    {
        $posted = $this->alerts->post($text, $idempotencyKey);
        if ($posted instanceof Refusal) {
            $this->log->warning('A checkout guard alert could not be posted', ['code' => $posted->code->value]);
        }
    }

    /**
     * The refusal of a checkout while checkout is paused.
     *
     * @param  string  $why  Why, for the developer.
     */
    private static function paused(string $why): Refusal
    {
        return new Refusal(RefusalCode::CheckoutPaused, 'Payments cannot be taken here just now. Please try again later.', $why);
    }

    /**
     * The refusal of a checkout that must answer a challenge first.
     *
     * @param  string  $why  Why, for the developer.
     */
    private static function challengeNeeded(string $why): Refusal
    {
        return new Refusal(
            RefusalCode::ChallengeNeeded,
            'Please complete the check that you are a person, then try again.',
            $why,
            ['challengeAnswer' => 'Answer the challenge first.'],
        );
    }
}
