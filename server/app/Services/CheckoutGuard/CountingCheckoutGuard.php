<?php

declare(strict_types=1);

namespace App\Services\CheckoutGuard;

use App\Contracts\Payments\CheckoutAttempt;
use App\Contracts\Payments\CheckoutGuard;
use App\Contracts\System\Alerts;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\CheckoutGuard\CheckoutGuardClaimType;
use App\Enums\CheckoutGuard\CheckoutGuardPauseCause;
use App\Enums\CheckoutGuard\CheckoutGuardSource;
use App\Enums\CheckoutGuard\CheckoutGuardState;
use App\Services\RateLimits\AfterTransactions;
use App\Services\RateLimits\SecurityEvents;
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
 * checkout may start, judged by the starts and the outcomes counted before it.
 *
 * Two types of count, and each acts on its own people ({@see CheckoutAttemptCounts}). One source's own
 * count holds that source alone: a public attempt's address (an IPv6 one by its /64), the email address
 * typed and the link it came through, and a signed-in payer paying their own invoice. Once one of them
 * has the number of declines for one source in the window, or has started the number of checkouts for
 * one source, an attempt from it is refused `overLimit` until the window passes, and nobody else is
 * touched; it posts no alert, and is listed and logged as a warning. A payment method's fingerprint,
 * known only at the outcome, and an event are counted and listed and hold nobody. The count of every
 * public form together holds every public outcome once: at its challenge's number every public checkout
 * asks a challenge first, through the challenge plugin ({@see CheckoutChallenges}); at its pause's
 * number, counted since checkout was last resumed, public checkout pauses by itself. Where the challenge
 * is due and no challenge plugin can be had, public checkout is closed by itself as a pause of its own
 * cause, and the count toward the next closing starts at the resume, so an admin's one step opens it
 * ({@see CheckoutConditions}). Each change for everybody posts one alert, once in a window however many
 * declines see it together, through a claim inserted once; a pause or a closing whose alert cannot be
 * posted is logged at error.
 *
 * What it costs an honest person (SEC-63): while a challenge is asked, one more step; while public
 * checkout is paused or closed, no public payment; and while their own address, email address or link
 * shares a source with a tester's declines, no payment from that source until the window passes. A
 * signed-in member paying their own invoice is not on a public form: their outcomes are counted against
 * them alone and add nothing to the count of every public form, and they are refused only by their own
 * count, never challenged or paused. A caller who is somebody, a person signed in, a personal token or an
 * integration key calling for itself, is counted as a public attempt and paused with it, and never asked a
 * challenge, which is for a caller who is nobody. Anyone else meets the guard failing closed: a challenge that cannot
 * be shown or judged, and counts or a pause that cannot be read, answer that checkout is paused.
 *
 * The part that starts and completes a checkout asks {@see self::checkStart()} before each start and
 * {@see self::checkComplete()} before each completion, where a card is tried, and tells
 * {@see self::recordResult()} each outcome.
 *
 * It may be asked inside a transaction. It reads the counts as they stand, and writes each count, claim,
 * pause and alert once the outermost transaction has ended, committed or rolled back
 * ({@see AfterTransactions}), so a decline noted in a call that rolls back is still counted, and an
 * outcome noted again for the same attempt is counted once. The alerts go to the admins' destination and
 * name no value: a number and a window, never an address, an email address, a card or a person.
 */
final readonly class CountingCheckoutGuard implements CheckoutGuard
{
    /** The purpose of the key a payment method's fingerprint is counted under. */
    public const string METHOD_PURPOSE_NAME = 'checkoutMethodFingerprints';

    /**
     * @param  CheckoutConditions  $conditions  How checkout stands, and the numbers.
     * @param  CheckoutAttemptCounts  $counts  The counts and the claims.
     * @param  CheckoutPauses  $pauses  The pauses.
     * @param  CheckoutChallenges  $challenges  The challenge plugin.
     * @param  AfterTransactions  $after  Writes once the outermost transaction has ended.
     * @param  Alerts  $alerts  The admins' destination.
     * @param  AddressFingerprints  $emails  The one form an email address is counted by.
     * @param  Keyring  $keyring  The key a method's fingerprint is counted under.
     * @param  ClockInterface  $clock  The time now.
     * @param  LoggerInterface  $log  The log.
     * @param  SecurityEvents  $events  Where a challenge that could not be judged is written.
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
        private SecurityEvents $events,
    ) {}

    /**
     * Whether a checkout may start: refused while one of its own sources is at its number; then a
     * signed-in member paying their own invoice may; any other is refused while public checkout is
     * paused, and, while a challenge is asked, a caller who is somebody may and one who is nobody is
     * asked it. A challenge that cannot be checked refuses, and is written as a security event of its own type. One that may start is counted as started.
     *
     * @param  CheckoutAttempt  $attempt  Who starts it.
     * @param  ?string  $challengeAnswer  The answer to the challenge, as sent: the challenge's id as it was
     *                                    given, a full stop, and the response; null for none.
     */
    #[\Override]
    public function checkStart(CheckoutAttempt $attempt, ?string $challengeAnswer): true|Refusal
    {
        $at = $this->moment();
        $own = $this->ownSources($attempt);
        $totals = $this->counts->totalsOf($own, $this->conditions->windowStart($at));
        if ($totals === null) {
            return $attempt->payerPersonId === null
                ? self::paused('The checkout guard cannot read its counts, so it refuses.')
                : new Refusal(RefusalCode::Unavailable, 'Payments cannot be accepted just now. Please try again later.', 'The checkout guard cannot read its counts, so it refuses.');
        }
        $declines = $this->conditions->sourceDeclines();
        $starts = $this->conditions->sourceStarts();
        foreach ($totals as $total) {
            if ($total->declines >= $declines || $total->starts >= $starts) {
                return self::overLimit();
            }
        }
        if ($attempt->payerPersonId !== null) {
            return $this->started($own, $at);
        }

        $condition = $this->conditions->now();
        if ($condition->state === CheckoutGuardState::Challenged && $attempt->callerIsSomebody) {
            return $this->started($own, $at);
        }
        if ($condition->state === CheckoutGuardState::Open) {
            return $this->started($own, $at);
        }
        if ($condition->state === CheckoutGuardState::Paused) {
            if ($condition->closingDeclines !== null) {
                $closing = $condition->closingDeclines;
                $this->after->run(function () use ($closing): void {
                    $this->pauseByItself(CheckoutGuardPauseCause::NoChallenge, $closing);
                });

                return self::paused('A challenge is asked before every public checkout and no challenge plugin can be had, so public checkout is closed until an admin resumes it (SEC-12).');
            }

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
            $this->after->run(function (): void {
                $this->notChecked();
            });

            return self::paused('A challenge is asked before every checkout, and the challenge plugin cannot judge an answer now.');
        }

        return $passed ? $this->started($own, $at) : self::challengeNeeded('The answer to the challenge did not pass: read checkoutState for a new challenge, and send its answer.');
    }

    /**
     * Write that a public checkout was refused because no answer to its challenge could be checked, as the
     * security event of its own type, at most once a minute, so the security events list alerts on it at
     * once. A failure to write it is logged as a warning and changes nothing of the refusal.
     */
    private function notChecked(): void
    {
        try {
            $this->events->challengeNotChecked(CheckoutChallenges::FORM);
        } catch (\Throwable $failure) {
            $this->log->warning('A challenge that could not be checked could not be written as a security event', ['exception' => $failure]);
        }
    }

    /**
     * Whether a checkout begun may be completed: refused while one of its own sources is at the number of
     * declines for one source. Its start was counted already, so only the declines are asked.
     *
     * @param  CheckoutAttempt  $attempt  Who started it.
     */
    #[\Override]
    public function checkComplete(CheckoutAttempt $attempt): true|Refusal
    {
        $at = $this->moment();
        $totals = $this->counts->totalsOf($this->ownSources($attempt), $this->conditions->windowStart($at));
        if ($totals === null) {
            return $attempt->payerPersonId === null
                ? self::paused('The checkout guard cannot read its counts, so it refuses.')
                : new Refusal(RefusalCode::Unavailable, 'Payments cannot be accepted just now. Please try again later.', 'The checkout guard cannot read its counts, so it refuses.');
        }
        $declines = $this->conditions->sourceDeclines();
        foreach ($totals as $total) {
            if ($total->declines >= $declines) {
                return self::overLimit();
            }
        }

        return true;
    }

    /**
     * Count how a checkout ended, once for the attempt and once the outermost transaction has ended, and
     * hold, alert or pause where a count reaches a number.
     *
     * @param  string  $attemptId  The public id that names the attempt once.
     * @param  CheckoutAttempt  $attempt  Who started it.
     * @param  ?string  $methodFingerprint  The plugin's fingerprint of the payment method; null for none.
     * @param  bool  $paid  Whether it was paid; false for a decline.
     *
     * @throws \InvalidArgumentException When the attempt's id is empty.
     */
    #[\Override]
    public function recordResult(string $attemptId, CheckoutAttempt $attempt, ?string $methodFingerprint, bool $paid): void
    {
        if (trim($attemptId) === '') {
            throw new \InvalidArgumentException('An outcome is noted under the id that names its attempt once.');
        }
        $sources = $this->sources($attempt, $methodFingerprint);
        $at = $this->moment();
        $this->after->run(function () use ($attemptId, $sources, $paid, $at): void {
            if ($this->counts->noteOutcome($attemptId, $sources, $paid, $at) === true && ! $paid) {
                $this->judge($sources, $at);
            }
        });
    }

    /**
     * The sources an attempt's outcome is counted by: a public attempt's address, email, method, link
     * and event, and every public form together; a signed-in payer's own count and the method.
     *
     * @param  CheckoutAttempt  $attempt  The attempt.
     * @param  ?string  $methodFingerprint  The method's fingerprint, if its plugin gave one.
     * @return list<CountedSource>
     */
    public function sources(CheckoutAttempt $attempt, ?string $methodFingerprint): array
    {
        $method = null;
        if ($methodFingerprint !== null && $methodFingerprint !== '') {
            $key = $this->keyring->derivedKey(new KeyPurpose(self::METHOD_PURPOSE_NAME, 1));
            $method = new CountedSource(CheckoutGuardSource::PaymentMethod, hash_hmac('sha256', $methodFingerprint, $key));
        }
        if ($attempt->payerPersonId !== null) {
            return $method === null ? $this->ownSources($attempt) : [...$this->ownSources($attempt), $method];
        }
        $sources = $this->ownSources($attempt);
        if ($method !== null) {
            $sources[] = $method;
        }
        if ($attempt->sessionId !== null && $attempt->sessionId !== '') {
            $sources[] = new CountedSource(CheckoutGuardSource::Event, $attempt->sessionId);
        }
        $sources[] = CheckoutConditions::allTogether();

        return $sources;
    }

    /**
     * The sources that hold an attempt by their own count, which a start is counted against: a public
     * attempt's address, the email typed and its link; a signed-in payer alone.
     *
     * @param  CheckoutAttempt  $attempt  The attempt.
     * @return list<CountedSource>
     */
    private function ownSources(CheckoutAttempt $attempt): array
    {
        if ($attempt->payerPersonId !== null && $attempt->payerPersonId !== '') {
            return [new CountedSource(CheckoutGuardSource::Payer, $attempt->payerPersonId)];
        }
        $sources = [new CountedSource(CheckoutGuardSource::Address, SourceLimiter::countedAs(trim($attempt->address)))];
        if ($attempt->email !== null && trim($attempt->email) !== '') {
            $sources[] = new CountedSource(CheckoutGuardSource::EmailAddress, $this->emails->of($attempt->email));
        }
        if ($attempt->linkId !== null && $attempt->linkId !== '') {
            $sources[] = new CountedSource(CheckoutGuardSource::Link, $attempt->linkId);
        }

        return $sources;
    }

    /**
     * Let a checkout start, counting the start against its own sources once the outermost transaction
     * has ended.
     *
     * @param  list<CountedSource>  $own  Its own sources.
     * @param  CarbonImmutable  $at  When it starts.
     */
    private function started(array $own, CarbonImmutable $at): true
    {
        $this->after->run(function () use ($own, $at): void {
            $this->counts->noteStart($own, $at);
        });

        return true;
    }

    /**
     * After a decline is counted: log each source that holds its own and is at its number, once in a
     * window; and, for a public one, judge every public form together.
     *
     * @param  list<CountedSource>  $sources  The decline's sources.
     * @param  CarbonImmutable  $at  When it ended.
     */
    private function judge(array $sources, CarbonImmutable $at): void
    {
        $totals = $this->counts->totalsOf($sources, $this->conditions->windowStart($at));
        if ($totals === null) {
            return;
        }
        $sourceDeclines = $this->conditions->sourceDeclines();
        $all = null;
        foreach ($sources as $index => $source) {
            if ($source->type === CheckoutGuardSource::AllTogether) {
                $all = $totals[$index]->declines;
            } elseif ($totals[$index]->declines >= $sourceDeclines && $this->counts->claim(CheckoutGuardClaimType::SourceHeld, $source->type->value.'.'.hash('sha256', $source->key).'.'.$this->window($at), $at) === true) {
                $this->log->warning('A checkout source reached its own number of declines', ['source' => $source->type->value, 'holdsItsOwn' => $source->type->holdsItsOwn()]);
            }
        }
        if ($all !== null) {
            $this->judgeAll($all, $at);
        }
    }

    /**
     * Judge every public form together after a public decline: alert once in a window when a challenge
     * is now asked of everybody; pause past the pause's number since the last resume; and, where no
     * challenge can be had, close public checkout at the challenge's number since the last resume.
     *
     * @param  int  $inWindow  The declines of every public form together in the window.
     * @param  CarbonImmutable  $at  When the decline ended.
     */
    private function judgeAll(int $inWindow, CarbonImmutable $at): void
    {
        $challengeAt = $this->conditions->challengeDeclines();
        if ($inWindow < $challengeAt) {
            return;
        }
        $sinceResumed = $this->conditions->allDeclines($this->conditions->countFrom($at));
        if (! $this->challenges->canAsk()) {
            if ($sinceResumed !== null && $sinceResumed >= $challengeAt) {
                $this->pauseByItself(CheckoutGuardPauseCause::NoChallenge, $sinceResumed);
            }

            return;
        }
        $window = $this->window($at);
        if ($this->counts->claim(CheckoutGuardClaimType::ChallengeAlert, (string) $window, $at) === true) {
            $minutes = $this->conditions->windowMinutes();
            $this->alert(
                "Checkout now asks a challenge before every public payment: {$inWindow} declines in {$minutes} minutes across every public form. See the checkout alerts.",
                'checkoutGuard.challenge.'.$window,
                false,
            );
        }
        if ($sinceResumed !== null && $sinceResumed >= $this->conditions->pauseDeclines()) {
            $this->pauseByItself(CheckoutGuardPauseCause::Declines, $sinceResumed);
        }
    }

    /**
     * Pause or close public checkout by the guard itself, and alert once for the pause it made; where one
     * already holds, nothing more.
     *
     * @param  CheckoutGuardPauseCause  $cause  Its declines, or no challenge to be had.
     * @param  int  $declines  The declines of every public form together since the last resume.
     */
    private function pauseByItself(CheckoutGuardPauseCause $cause, int $declines): void
    {
        $minutes = $this->conditions->windowMinutes();
        $counted = "{$declines} declines in {$minutes} minutes across every public form";
        $reason = $cause === CheckoutGuardPauseCause::NoChallenge
            ? "{$counted} reached the number at which a challenge is asked, and no challenge plugin can be had to show one."
            : "{$counted}.";
        $pause = $this->pauses->pauseByItself($cause, $reason);
        if ($pause === null) {
            return;
        }
        $this->log->warning($cause === CheckoutGuardPauseCause::NoChallenge ? 'Public checkout closed itself' : 'Public checkout paused itself', [
            'checkoutPauseId' => $pause->public_id,
            'cause' => $cause->value,
        ]);
        $this->alert(
            ($cause === CheckoutGuardPauseCause::NoChallenge ? 'Public checkout has closed itself: ' : 'Public checkout has paused itself: ')
            .$reason.' Nothing is paid through a public form until an admin resumes it.',
            'checkoutGuard.pause.'.$pause->public_id,
            true,
        );
    }

    /**
     * Post an alert to the admins' destination; one that cannot be posted is logged, at error where it
     * says that public checkout closed, so it reaches the system faults list and the log's own alert.
     *
     * @param  string  $text  The alert, which names no value.
     * @param  string  $idempotencyKey  What the transport is given, so a retry posts once.
     * @param  bool  $closes  Whether it says that public checkout paused or closed.
     */
    private function alert(string $text, string $idempotencyKey, bool $closes): void
    {
        $posted = $this->alerts->post($text, $idempotencyKey);
        if (! $posted instanceof Refusal) {
            return;
        }
        if ($closes) {
            $this->log->error('Public checkout closed itself and its alert could not be posted', ['code' => $posted->code->value]);
        } else {
            $this->log->warning('A checkout guard alert could not be posted', ['code' => $posted->code->value]);
        }
    }

    /**
     * The number of the window a moment falls in, counted in whole windows from the epoch, which a claim
     * of one change is taken for.
     *
     * @param  CarbonImmutable  $at  The moment.
     */
    private function window(CarbonImmutable $at): int
    {
        return intdiv($at->getTimestamp(), $this->conditions->windowMinutes() * 60);
    }

    /**
     * The time now, in UTC.
     */
    private function moment(): CarbonImmutable
    {
        return CarbonImmutable::instance($this->clock->now())->utc();
    }

    /**
     * The refusal of a checkout while checkout is paused.
     *
     * @param  string  $why  Why, for the developer.
     */
    private static function paused(string $why): Refusal
    {
        return new Refusal(RefusalCode::CheckoutPaused, 'Payments cannot be accepted here just now. Please try again later.', $why);
    }

    /**
     * The refusal of a checkout one of whose own sources is at its number.
     */
    private static function overLimit(): Refusal
    {
        return new Refusal(
            RefusalCode::OverLimit,
            'Too many payments have been tried from here just now. Please try again later.',
            'One of this checkout\'s own sources, its address, the email typed, its link or the signed-in payer, has reached the checkout guard\'s number for one source in its window (SEC-12).',
        );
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
