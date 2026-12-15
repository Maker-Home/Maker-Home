<?php

declare(strict_types=1);

namespace App\Services\SignInPages;

use App\Contracts\SettingsReader;
use App\Contracts\SignInPages\GuessHolds;
use App\Services\RateLimits\SourceLimiter;
use App\Support\Api\AddressDetails;
use App\Support\SignInPages\SignInPagesSettings;
use Carbon\CarbonImmutable;
use Illuminate\Cache\RateLimiter;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Http\Request;
use Psr\Clock\ClockInterface;

/**
 * Wrong passwords for one address, counted before they are checked (docs/design.md SEC-7, SEC-20,
 * SEC-63, R97, R202, R240), in Laravel's limiter and the cache every server process shares. Nothing sleeps.
 *
 * A guess is counted for the address and the source together: the browser's own mark ({@see
 * KnownBrowsers}) where it has signed in with the address before, and otherwise the caller's address,
 * an IPv6 one by its /64. The first few guesses of one count in a window, a setting, cost nothing. Past
 * them each guess claims the wait that follows it, from two seconds, doubling with each further guess,
 * to a longest wait that is a setting, so the next guess of that count is held, refused unchecked with
 * the time left, until the wait ends. A source that has not itself guessed wrong for the address has its
 * password checked with no wait, so whoever guesses elsewhere never keeps the owner out. Guesses of one
 * count sent together each take their own place, by the limiter's atomic increment, and only the one
 * that claims the wait is checked; the others are held and their places given back. A guess found right
 * is taken back off the counts.
 *
 * So that many sources cannot guess without bound, the address has a ceiling of wrong guesses from
 * every source but its known browsers together in a day, a setting; past it a password for the address
 * is checked only from a browser that has signed in with it before, and an emailed link still works.
 * A guess found right also forgets the wait its own guess claimed, so a right password is never held
 * by the one before it.
 *
 * An address is counted by its keyed fingerprint ({@see AddressFingerprints}), whether or not anyone
 * signs in with it, so the brake does the same for an address on file and one that is not (SEC-16), and
 * no count or held guess names an address. Signing in by an emailed link checks no password and is
 * never held.
 *
 * A way of signing in that names no address before it is checked, a passkey alone (SEC-70), is counted
 * the same way by its source alone ({@see guessFromSource()}): the same free guesses in the same window,
 * the same doubling wait, held unchecked with the time left. It has no address, so no day's ceiling.
 *
 * A count must hold whatever its caller does next, so it is never written inside a transaction: the
 * cache is the database on the request's own connection, and a rollback would take the count along.
 * Counting throws while a transaction is open; a caller counts first and opens its transaction
 * afterwards.
 */
final readonly class WrongPasswords
{
    /** How long the window of one source's counted guesses is, in seconds. */
    private const int WINDOW_SECONDS = 900;

    /** How long the window of the address's ceiling is, in seconds. */
    private const int DAY_SECONDS = 86_400;

    /** The first wait, in seconds, which doubles with each guess past the free ones. */
    public const int FIRST_WAIT_SECONDS = 2;

    /**
     * @param  RateLimiter  $limiter  Laravel's limiter, which counts.
     * @param  Repository  $cache  The cache every server process shares, which keeps each wait.
     * @param  SettingsReader  $settings  How many guesses cost nothing, the longest wait and the day's ceiling.
     * @param  KnownBrowsers  $known  Whether the browser has signed in with the address before, and its mark.
     * @param  GuessHolds  $heldGuesses  Writes a guess held.
     * @param  ClockInterface  $clock  The time now.
     * @param  ConnectionResolverInterface  $connections  Whether a transaction is open. Its default connection is asked at each call.
     * @param  AddressFingerprints  $fingerprints  The one form an address is counted by.
     */
    public function __construct(
        private RateLimiter $limiter,
        private Repository $cache,
        private SettingsReader $settings,
        private KnownBrowsers $known,
        private GuessHolds $heldGuesses,
        private ClockInterface $clock,
        private ConnectionResolverInterface $connections,
        private AddressFingerprints $fingerprints,
    ) {}

    /**
     * Count a guess at an address's password before it is checked.
     *
     * @param  Request  $request  The page's request, with the browser's session and its caller's address.
     * @param  string  $address  The address typed, or the person's sign-in address.
     * @return bool True when the guess may be checked; false when it is held, unchecked, while a wait
     *              runs or past the day's ceiling ({@see secondsLeft()}, {@see pastCeiling()}).
     *
     * @throws \LogicException When a transaction is open, which could take the count back.
     */
    public function guess(Request $request, string $address): bool
    {
        $this->outsideTransaction();
        $known = $this->known->hasSignedInAs($request, $address);
        $subject = $this->subject($request, $address, $known);
        $address = $this->fingerprints->of($address);
        $now = $this->now()->getTimestamp();
        $waiting = $this->waitEnds($subject);
        if ($waiting !== null && $waiting > $now) {
            return $this->held($subject, $waiting);
        }
        if (! $known) {
            $ofDay = $this->limiter->hit(self::ceilingKey($address), self::DAY_SECONDS);
            if ($ofDay > $this->ceiling()) {
                $this->limiter->decrement(self::ceilingKey($address), self::DAY_SECONDS);

                return $this->held('ceiling:'.$address, $now + $this->limiter->availableIn(self::ceilingKey($address)));
            }
        }
        $number = $this->limiter->hit(self::countKey($subject), self::WINDOW_SECONDS);
        $past = $number - $this->settings->integer(SignInPagesSettings::WRONG_PASSWORDS_BEFORE_SLOWING);
        if ($past > 0) {
            $wait = $this->waitAfter($past);
            if (! $this->cache->add(self::waitKey($subject), $now + $wait, $wait)) {
                $this->limiter->decrement(self::countKey($subject), self::WINDOW_SECONDS);
                if (! $known) {
                    $this->limiter->decrement(self::ceilingKey($address), self::DAY_SECONDS);
                }

                return $this->held($subject, $this->waitEnds($subject) ?? $now + 1);
            }
        }

        return true;
    }

    /**
     * Take back the counts of a guess found right.
     *
     * @param  Request  $request  The page's request, with the browser's session.
     * @param  string  $address  The address the guess was counted against.
     *
     * @throws \LogicException When a transaction is open.
     */
    public function wasRight(Request $request, string $address): void
    {
        $this->outsideTransaction();
        $known = $this->known->hasSignedInAs($request, $address);
        $subject = $this->subject($request, $address, $known);
        $this->takeBack(self::countKey($subject), self::WINDOW_SECONDS);
        $this->cache->forget(self::waitKey($subject));
        if (! $known) {
            $this->takeBack(self::ceilingKey($this->fingerprints->of($address)), self::DAY_SECONDS);
        }
    }

    /**
     * Count a guess of a way that names no address, by its source alone, before it is checked: the
     * caller's address as a limit counts it, with the way's name.
     *
     * @param  Request  $request  The request, with its caller's address.
     * @param  string  $way  The way's name, such as `passkey`.
     * @return bool True when the guess may be checked; false when it is held, unchecked, while a wait
     *              runs ({@see secondsLeftFromSource()}).
     *
     * @throws \LogicException When a transaction is open, which could take the count back.
     */
    public function guessFromSource(Request $request, string $way): bool
    {
        $this->outsideTransaction();
        $subject = self::sourceSubject($request, $way);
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
     * Take back the count of a guess of a way that names no address, found right.
     *
     * @param  Request  $request  The request, with its caller's address.
     * @param  string  $way  The way's name.
     *
     * @throws \LogicException When a transaction is open.
     */
    public function wasRightFromSource(Request $request, string $way): void
    {
        $this->outsideTransaction();
        $subject = self::sourceSubject($request, $way);
        $this->takeBack(self::countKey($subject), self::WINDOW_SECONDS);
        $this->cache->forget(self::waitKey($subject));
    }

    /**
     * How many seconds are left of the wait a held guess of a way that names no address waits out; at
     * least one.
     *
     * @param  Request  $request  The request, with its caller's address.
     * @param  string  $way  The way's name.
     */
    public function secondsLeftFromSource(Request $request, string $way): int
    {
        return max(1, ($this->waitEnds(self::sourceSubject($request, $way)) ?? 0) - $this->now()->getTimestamp());
    }

    /**
     * How many seconds are left of the wait a held guess waits out; at least one.
     *
     * @param  Request  $request  The page's request, with the browser's session.
     * @param  string  $address  The address the guess was counted against.
     */
    public function secondsLeft(Request $request, string $address): int
    {
        $ends = $this->waitEnds($this->subject($request, $address, $this->known->hasSignedInAs($request, $address)));

        return max(1, ($ends ?? 0) - $this->now()->getTimestamp());
    }

    /**
     * Whether the address is past the day's ceiling of wrong guesses for this browser, which has not
     * signed in with it before: its passwords there are not checked until the day's count runs down.
     *
     * @param  Request  $request  The page's request, with the browser's session.
     * @param  string  $address  The address the guess was counted against.
     */
    public function pastCeiling(Request $request, string $address): bool
    {
        return ! $this->known->hasSignedInAs($request, $address)
            && $this->limiter->attempts(self::ceilingKey($this->fingerprints->of($address))) >= $this->ceiling();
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
     * Hold a guess, written as a security event.
     *
     * @param  string  $subject  What the count is kept for.
     * @param  int  $endsAt  When the wait ends, as a Unix time.
     */
    private function held(string $subject, int $endsAt): bool
    {
        $this->heldGuesses->hold('wrongPasswords:'.hash('sha256', $subject), CarbonImmutable::createFromTimestampUTC($endsAt));

        return false;
    }

    /**
     * What a guess is counted for: the address with the browser's own mark, where it has signed in with
     * the address before, and otherwise with the source, the caller's address as a limit counts it.
     *
     * @param  Request  $request  The page's request.
     * @param  string  $address  The address.
     * @param  bool  $known  Whether the browser has signed in with it before.
     */
    private function subject(Request $request, string $address, bool $known): string
    {
        $fingerprint = $this->fingerprints->of($address);
        if ($known) {
            return 'browser:'.$this->known->markOf($request->session()).':'.$fingerprint;
        }

        return 'source:'.SourceLimiter::countedAs(AddressDetails::of($request)->callerAddress()).':'.$fingerprint;
    }

    /**
     * What a guess of a way that names no address is counted for: the source, with the way's name.
     *
     * @param  Request  $request  The request.
     * @param  string  $way  The way's name.
     */
    private static function sourceSubject(Request $request, string $way): string
    {
        return 'way:'.$way.':source:'.SourceLimiter::countedAs(AddressDetails::of($request)->callerAddress());
    }

    /**
     * Take one back off a count, where there is one.
     *
     * @param  string  $key  The limiter's key.
     * @param  int  $window  The count's window, in seconds.
     */
    private function takeBack(string $key, int $window): void
    {
        if ($this->limiter->attempts($key) > 0) {
            $this->limiter->decrement($key, $window);
        }
    }

    /**
     * The day's ceiling for one address.
     */
    private function ceiling(): int
    {
        return $this->settings->integer(SignInPagesSettings::WRONG_PASSWORDS_PER_ADDRESS_PER_DAY);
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
        if ($this->connections->connection()->transactionLevel() > 0) {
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
     * The limiter's key for an address's day of wrong guesses from strangers.
     *
     * @param  string  $fingerprint  The address's fingerprint.
     */
    private static function ceilingKey(string $fingerprint): string
    {
        return 'signInPages:wrongPasswordsForAddress:'.$fingerprint;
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
