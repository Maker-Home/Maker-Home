<?php

declare(strict_types=1);

namespace App\Services\SignInPages;

use App\Contracts\SettingsReader;
use App\Enums\Catalogue\CountedBy;
use App\Enums\Catalogue\RateLimitClass;
use App\Services\RateLimits\SecurityEvents;
use App\Support\SignInPages\SignInPagesSettings;
use Carbon\CarbonImmutable;
use Illuminate\Cache\RateLimiter;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Http\Request;
use Psr\Clock\ClockInterface;

/**
 * Wrong passwords for one address, counted before they are checked (docs/design.md SEC-7, SEC-20,
 * SEC-63, R97, R202), in Laravel's limiter and the cache every server process shares. Nothing sleeps.
 *
 * The first few guesses in a window, a setting, cost nothing. Past them each guess claims the wait that
 * follows it, from two seconds, doubling with each further guess, to a longest wait that is a setting,
 * so the next guess for that address is held, refused unchecked with the time left, until the wait
 * ends: nobody is ever kept out for longer than the longest wait. Guesses sent together each take their
 * own place in the count, by the limiter's atomic increment, and only the one that claims the wait is
 * checked; the others are held and their places given back. A guess found right is taken back off the
 * count.
 *
 * An address is counted by the fingerprint of its lower-case form, whether or not anyone signs in with
 * it, so the brake does the same for an address on file and one that is not (SEC-16). A browser that has
 * signed in with the address before ({@see KnownBrowsers}) is not held to that count: its guesses are
 * counted for that browser's own session, so whoever is guessing elsewhere never keeps the owner's
 * browser waiting. Signing in by an emailed link checks no password and is never held.
 *
 * A count must hold whatever its caller does next, so it is never written inside a transaction: the
 * cache is the database on the request's own connection, and a rollback would take the count along.
 * Counting throws while a transaction is open; a caller counts first and opens its transaction
 * afterwards.
 */
final readonly class WrongPasswords
{
    /** How long the window of counted guesses is, in seconds. */
    private const int WINDOW_SECONDS = 900;

    /** The first wait, in seconds, which doubles with each guess past the free ones. */
    public const int FIRST_WAIT_SECONDS = 2;

    /**
     * @param  RateLimiter  $limiter  Laravel's limiter, which counts.
     * @param  Repository  $cache  The cache every server process shares, which keeps each wait.
     * @param  SettingsReader  $settings  How many guesses cost nothing, and the longest wait.
     * @param  KnownBrowsers  $known  Whether the browser has signed in with the address before.
     * @param  SecurityEvents  $events  Writes a guess held.
     * @param  ClockInterface  $clock  The time now.
     * @param  ConnectionInterface  $database  Whether a transaction is open.
     */
    public function __construct(
        private RateLimiter $limiter,
        private Repository $cache,
        private SettingsReader $settings,
        private KnownBrowsers $known,
        private SecurityEvents $events,
        private ClockInterface $clock,
        private ConnectionInterface $database,
    ) {}

    /**
     * Count a guess at an address's password before it is checked.
     *
     * @param  Request  $request  The page's request, with the browser's session.
     * @param  string  $address  The address typed, or the person's sign-in address.
     * @return bool True when the guess may be checked; false when it is held, unchecked, while a wait
     *              runs ({@see secondsLeft()}).
     *
     * @throws \LogicException When a transaction is open, which could take the count back.
     */
    public function guess(Request $request, string $address): bool
    {
        $this->outsideTransaction();
        $subject = $this->subject($request, $address);
        $now = $this->now()->getTimestamp();
        $waiting = $this->waitEnds($subject);
        if ($waiting !== null && $waiting > $now) {
            return $this->held($subject, $waiting);
        }
        $number = $this->limiter->hit(self::countKey($subject), self::WINDOW_SECONDS);
        $past = $number - $this->settings->integer(SignInPagesSettings::WRONG_PASSWORDS_BEFORE_SLOWING);
        if ($past > 0) {
            $wait = $this->waitAfter($past);
            if (! $this->cache->add(self::waitKey($subject), $now + $wait, $wait)) {
                $this->limiter->decrement(self::countKey($subject), self::WINDOW_SECONDS);

                return $this->held($subject, $this->waitEnds($subject) ?? $now + 1);
            }
        }

        return true;
    }

    /**
     * Take back the count of a guess found right.
     *
     * @param  Request  $request  The page's request, with the browser's session.
     * @param  string  $address  The address the guess was counted against.
     *
     * @throws \LogicException When a transaction is open.
     */
    public function wasRight(Request $request, string $address): void
    {
        $this->outsideTransaction();
        $key = self::countKey($this->subject($request, $address));
        if ((int) $this->limiter->attempts($key) > 0) {
            $this->limiter->decrement($key, self::WINDOW_SECONDS);
        }
    }

    /**
     * How many seconds are left of the wait a held guess waits out; at least one.
     *
     * @param  Request  $request  The page's request, with the browser's session.
     * @param  string  $address  The address the guess was counted against.
     */
    public function secondsLeft(Request $request, string $address): int
    {
        $ends = $this->waitEnds($this->subject($request, $address));

        return max(1, ($ends ?? 0) - $this->now()->getTimestamp());
    }

    /**
     * The wait, in seconds, that a guess some way past the free ones claims.
     *
     * @param  int  $past  How far past the free ones it is, from 1.
     */
    public function waitAfter(int $past): int
    {
        $longest = $this->settings->integer(SignInPagesSettings::WRONG_PASSWORD_LONGEST_WAIT_SECONDS);

        return min($longest, self::FIRST_WAIT_SECONDS * 2 ** min(16, max(0, $past - 1)));
    }

    /**
     * Hold a guess while a wait runs, written as a security event.
     *
     * @param  string  $subject  What the count is kept for.
     * @param  int  $endsAt  When the wait ends, as a Unix time.
     */
    private function held(string $subject, int $endsAt): bool
    {
        $this->events->countOverLimit(RateLimitClass::SignIn, CountedBy::Target, 'wrongPasswords:'.hash('sha256', $subject), CarbonImmutable::createFromTimestampUTC($endsAt));

        return false;
    }

    /**
     * What a guess is counted for: the browser's own session, where it has signed in with the address
     * before, and otherwise the address.
     *
     * @param  Request  $request  The page's request.
     * @param  string  $address  The address.
     */
    private function subject(Request $request, string $address): string
    {
        $address = mb_strtolower(trim($address));

        return $this->known->hasSignedInAs($request, $address)
            ? 'browser:'.hash('sha256', $request->session()->getId()).':'.$address
            : 'address:'.$address;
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
     * Refuse to count inside a transaction.
     *
     * @throws \LogicException When one is open.
     */
    private function outsideTransaction(): void
    {
        if ($this->database->transactionLevel() > 0) {
            throw new \LogicException('A guess is counted outside any transaction, so no rollback takes the count back.');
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
     * The limiter's key for a count.
     *
     * @param  string  $subject  What the count is kept for.
     */
    private static function countKey(string $subject): string
    {
        return 'signInPages:wrongPasswords:'.hash('sha256', $subject);
    }

    /**
     * The cache's key for a count's wait.
     *
     * @param  string  $subject  What the count is kept for.
     */
    private static function waitKey(string $subject): string
    {
        return 'signInPages:wrongPasswordWait:'.hash('sha256', $subject);
    }
}
