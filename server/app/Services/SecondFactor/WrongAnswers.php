<?php

declare(strict_types=1);

namespace App\Services\SecondFactor;

use App\Contracts\SettingsReader;
use App\Enums\Catalogue\CountedBy;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\RefusalCode;
use App\Models\People\Person;
use App\Models\SignIn\SignInSession;
use App\Services\RateLimits\SecurityEvents;
use App\Support\Refusal;
use App\Support\SecondFactor\Guess;
use App\Support\SecondFactor\SecondFactorSettings;
use Carbon\CarbonImmutable;
use Illuminate\Cache\RateLimiter;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Database\ConnectionResolverInterface;
use Psr\Clock\ClockInterface;

/**
 * Second-factor answers, counted before they are checked (docs/design.md SEC-2, SEC-20, SEC-63, R97,
 * R98), in Laravel's limiter and the cache every server process shares.
 *
 * Answers are counted for the person over a day. The first few, a setting, cost nothing; past them each
 * answer claims the wait that follows it, from a minute, doubling, to an hour at most, so the next answer
 * for that person is refused unchecked until it ends, with the time left, and the refusal is written as a
 * security event. Answers sent together each take their own place in the count, by the limiter's atomic
 * increment, and only the one that claims the wait is checked; the others are refused and their places
 * given back. A right answer clears the count and the wait. The wait is told both in words, in the
 * refusal, and in seconds ({@see WrongAnswers::secondsLeft()}), which an operation answers as
 * `Retry-After`. A sign-in session in which the second factor
 * was already proven has a count of its own, so whoever is guessing at the sign-in step never keeps the
 * owner's signed-in browser from proving again. Nothing sleeps.
 *
 * A count must hold whatever its caller does next, so it is never written inside a transaction: the
 * cache is the database on the request's own connection, and a rollback would take the count along.
 * {@see WrongAnswers::guess()} and {@see WrongAnswers::right()} throw when one is open.
 */
final readonly class WrongAnswers
{
    /** How long answers are counted for, in seconds: a day. */
    public const int WINDOW_SECONDS = 86_400;

    /** The first wait, in seconds. */
    public const int FIRST_WAIT_SECONDS = 60;

    /** The longest wait, in seconds. */
    public const int LONGEST_WAIT_SECONDS = 3_600;

    /**
     * @param  RateLimiter  $limiter  Laravel's limiter, which counts.
     * @param  Repository  $cache  The cache every server process shares, which keeps each wait.
     * @param  SettingsReader  $settings  How many answers cost nothing.
     * @param  SecurityEvents  $events  Writes a refusal.
     * @param  ClockInterface  $clock  The time now.
     * @param  ConnectionResolverInterface  $connections  Whose transaction a count must not be in. Its default connection is asked at each call.
     */
    public function __construct(
        private RateLimiter $limiter,
        private Repository $cache,
        private SettingsReader $settings,
        private SecurityEvents $events,
        private ClockInterface $clock,
        private ConnectionResolverInterface $connections,
    ) {}

    /**
     * Count an answer before it is checked.
     *
     * @param  Person  $person  The person the answer is meant for.
     * @param  ?SignInSession  $session  The browser's sign-in session it comes in, where there is one.
     * @return Guess|Refusal The answer's place, to clear when it is right; a refusal with code `overLimit`
     *                       and the time left while a wait runs, the answer unchecked.
     *
     * @throws \LogicException When a transaction is open.
     */
    public function guess(Person $person, ?SignInSession $session = null): Guess|Refusal
    {
        $this->outsideTransaction();
        $subject = self::subject($person, $session);
        $now = $this->now()->getTimestamp();
        $waiting = $this->waitEnds($subject);
        if ($waiting !== null && $waiting > $now) {
            return $this->refused($subject, $waiting);
        }
        $number = $this->limiter->hit(self::countKey($subject), self::WINDOW_SECONDS);
        $free = $this->settings->integer(SecondFactorSettings::WRONG_ANSWERS_BEFORE_WAITING);
        if ($number > $free) {
            $wait = self::waitAfter($number - $free);
            if (! $this->cache->add(self::waitKey($subject), $now + $wait, $wait)) {
                // The place is given back. Where a right answer cleared the count, or the day ran out,
                // between the hit and this, the count was made again at nought and is now below it: it is
                // put back at nought, so no answer is ever checked for free.
                if ($this->limiter->decrement(self::countKey($subject), self::WINDOW_SECONDS) < 0) {
                    $this->limiter->hit(self::countKey($subject), self::WINDOW_SECONDS);
                }

                return $this->refused($subject, $this->waitEnds($subject) ?? $now + 1);
            }
        }

        return new Guess($subject);
    }

    /**
     * Clear the count an answer that was right was counted in, and its wait.
     *
     * @param  Guess  $guess  The answer's place.
     *
     * @throws \LogicException When a transaction is open.
     */
    public function right(Guess $guess): void
    {
        $this->outsideTransaction();
        $this->limiter->clear(self::countKey($guess->subject));
        $this->cache->forget(self::waitKey($guess->subject));
    }

    /**
     * How long the wait that holds the person's answers still runs, in seconds: what a refusal of
     * {@see WrongAnswers::guess()} with code `overLimit` waits for, read for the same person and session, so an operation
     * can answer it as `Retry-After`. Nought where no wait runs, its end passed included.
     *
     * @param  Person  $person  The person the answers are meant for.
     * @param  ?SignInSession  $session  The browser's sign-in session they come in, where there is one.
     */
    public function secondsLeft(Person $person, ?SignInSession $session = null): int
    {
        $ends = $this->waitEnds(self::subject($person, $session));

        return $ends === null ? 0 : max(0, $ends - $this->now()->getTimestamp());
    }

    /**
     * How long the caller of a refused answer is to wait, in seconds, as `Retry-After` says it: for a
     * refusal with code `overLimit` the wait still running, at least one second, since the refusal says to
     * wait; nought for any other refusal, which no wait holds.
     *
     * @param  Refusal  $refusal  The refusal of an answer counted by {@see WrongAnswers::guess()}, or of its check.
     * @param  Person  $person  The person the answer was meant for.
     * @param  ?SignInSession  $session  The browser's sign-in session it came in, as {@see WrongAnswers::guess()} was given it.
     */
    public function waitOf(Refusal $refusal, Person $person, ?SignInSession $session = null): int
    {
        return $refusal->code === RefusalCode::OverLimit ? max(1, $this->secondsLeft($person, $session)) : 0;
    }

    /**
     * The wait the answer past the free ones at a place claims, in seconds.
     *
     * @param  int  $past  How far past the free ones it is, from 1.
     */
    public static function waitAfter(int $past): int
    {
        return min(self::LONGEST_WAIT_SECONDS, self::FIRST_WAIT_SECONDS * 2 ** min(16, max(0, $past - 1)));
    }

    /**
     * The refusal of an answer while a wait runs, written as a security event.
     *
     * @param  string  $subject  What the count is kept for.
     * @param  int  $endsAt  When the wait ends, as a Unix time.
     */
    private function refused(string $subject, int $endsAt): Refusal
    {
        $ends = CarbonImmutable::createFromTimestampUTC($endsAt);
        $this->events->countOverLimit(RateLimitClass::SignIn, CountedBy::Target, $subject, $ends);
        $minutes = max(1, (int) ceil(($endsAt - $this->now()->getTimestamp()) / 60));

        return new Refusal(
            RefusalCode::OverLimit,
            'Too many failed attempts. Wait '.($minutes === 1 ? 'a minute' : $minutes.' minutes').', then try again.',
            'Too many wrong second-factor answers for this person; the next is checked once the wait ends.',
        );
    }

    /**
     * When the wait running for a count ends, as a Unix time; null when none was claimed.
     *
     * @param  string  $subject  What the count is kept for.
     */
    private function waitEnds(string $subject): ?int
    {
        $ends = $this->cache->get(self::waitKey($subject));

        return is_int($ends) ? $ends : null;
    }

    /**
     * Throw when a transaction is open, since its rollback would take the count along.
     *
     * @throws \LogicException When one is.
     */
    private function outsideTransaction(): void
    {
        if ($this->connections->connection()->transactionLevel() > 0) {
            throw new \LogicException('A second-factor answer is counted outside any transaction (R97): check first, then open the transaction.');
        }
    }

    /**
     * The time now.
     */
    private function now(): CarbonImmutable
    {
        return CarbonImmutable::instance($this->clock->now())->utc();
    }

    /**
     * What a count is kept for: the sign-in session, where the second factor was proven in it already,
     * and otherwise the person.
     *
     * @param  Person  $person  The person.
     * @param  ?SignInSession  $session  The browser's sign-in session, where there is one.
     */
    private static function subject(Person $person, ?SignInSession $session): string
    {
        return $session !== null && $session->secondFactorProvenAt() !== null
            ? 'secondFactor:session:'.$session->public_id
            : 'secondFactor:'.$person->public_id;
    }

    /**
     * The limiter's key for a count.
     *
     * @param  string  $subject  What the count is kept for.
     */
    private static function countKey(string $subject): string
    {
        return 'secondFactor.answers.'.hash('sha256', $subject);
    }

    /**
     * The cache's key for a count's wait.
     *
     * @param  string  $subject  What the count is kept for.
     */
    private static function waitKey(string $subject): string
    {
        return 'secondFactor.wait.'.hash('sha256', $subject);
    }
}
