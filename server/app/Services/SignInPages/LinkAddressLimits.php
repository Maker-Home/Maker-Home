<?php

declare(strict_types=1);

namespace App\Services\SignInPages;

use App\Contracts\SettingsReader;
use App\Enums\Catalogue\CountedBy;
use App\Enums\Catalogue\RateLimitClass;
use App\Services\RateLimits\AfterTransactions;
use App\Services\RateLimits\SecurityEvents;
use App\Support\Api\RefusalResponse;
use App\Support\Api\StandardRefusals;
use App\Support\SignInPages\SignInPagesSettings;
use Carbon\CarbonImmutable;
use Illuminate\Cache\RateLimiter;
use Illuminate\Http\Request;
use Psr\Clock\ClockInterface;

/**
 * The longer brakes on links emailed to one address at a page's asking (docs/design.md SEC-14, NTF-7,
 * SEC-63, R240): beside the sign-in class's count a minute, links asked by strangers for one address are
 * held to a number an hour and a number a day, both settings, kept for the address whatever source asks,
 * so nobody can flood one inbox all day from many sources. A browser that has signed in with the address
 * before is held to none of those: it has a day's number of its own, larger, kept under its own mark
 * ({@see KnownBrowsers}), which only it can spend.
 *
 * The last way in is never refused. Past the address's hour's or day's number, one link in each interval
 * (a setting) still goes to the address, whoever asks: it lands in the owner's mailbox, so a stranger who
 * spends the address's numbers, and its wrong-password ceiling, never leaves the owner in a new browser
 * with no way to sign in. That link is counted by its source alone, never by the address. The same one
 * link an interval goes past a frontend's key's own number ({@see takeLastWay()}).
 *
 * A link a signed-in browser asks for its person's own sign-in address (a reauthentication's, a security
 * reauthentication's) is held to a day's number of its own, a setting, kept under the browser's mark and that
 * address, so one signed-in browser cannot mail its address all day, and nobody outside can spend it.
 *
 * Asked before anything is counted ({@see over()}, {@see overOwn()}) and counted once the call goes on
 * ({@see count()}, {@see countOwn()}), outside any transaction; over a number the call is answered
 * `overLimit` with the seconds to wait, the same for an address on file and one that is not, and the
 * refusal is a security event whose subject is the address's keyed fingerprint ({@see
 * AddressFingerprints}), never the address.
 */
final readonly class LinkAddressLimits
{
    /** An hour, in seconds. */
    private const int HOUR = 3_600;

    /** A day, in seconds. */
    private const int DAY = 86_400;

    /** The front of the subject a refusal for an address is counted against, before its fingerprint. */
    public const string EVENT_SUBJECT = 'signInLinkAddress:';

    /**
     * @param  RateLimiter  $limiter  Laravel's limiter, which counts.
     * @param  SettingsReader  $settings  The numbers.
     * @param  KnownBrowsers  $known  Whether the browser has signed in with the address, and its mark.
     * @param  SecurityEvents  $events  Counts a call over a number.
     * @param  AfterTransactions  $after  Writes each count outside any transaction.
     * @param  ClockInterface  $clock  The time now.
     * @param  AddressFingerprints  $fingerprints  The one form an address is counted by.
     */
    public function __construct(
        private RateLimiter $limiter,
        private SettingsReader $settings,
        private KnownBrowsers $known,
        private SecurityEvents $events,
        private AfterTransactions $after,
        private ClockInterface $clock,
        private AddressFingerprints $fingerprints,
    ) {}

    /**
     * The answer to a call over one of the numbers for an address typed; null while it is under them all,
     * or while the last way in is open. Nothing is counted.
     *
     * @param  Request  $request  The page's request, with the browser's session.
     * @param  string  $address  The address the link would go to.
     */
    public function over(Request $request, string $address): ?RefusalResponse
    {
        $over = $this->overCounts($this->counts($request, $address));
        if ($over === [] || $this->byLastWay($request, $address)) {
            return null;
        }

        return $this->refuse($address, min([...$over, ...($this->known->hasSignedInAs($request, $address) ? [] : [$this->limiter->availableIn($this->lastWayKey($address))])]));
    }

    /**
     * Whether a link asked for an address typed goes by the last way in: the browser has not signed in
     * with the address, the address is past its hour's or day's number, and this interval's one link has
     * not gone yet. Such a link is counted by its source alone.
     *
     * @param  Request  $request  The page's request, with the browser's session.
     * @param  string  $address  The address the link would go to.
     */
    public function byLastWay(Request $request, string $address): bool
    {
        return ! $this->known->hasSignedInAs($request, $address)
            && $this->overCounts($this->counts($request, $address)) !== []
            && $this->limiter->attempts($this->lastWayKey($address)) === 0;
    }

    /**
     * Count one link asked for an address typed. A link that goes by the last way in takes the interval's
     * one place first, by the limiter's atomic increment, and is answered over the limit where another
     * call took it meanwhile. Called by the pages' layer, where no transaction is open.
     *
     * @param  Request  $request  The page's request, with the browser's session.
     * @param  string  $address  The address the link would go to.
     * @return ?RefusalResponse Null once counted.
     */
    public function count(Request $request, string $address): ?RefusalResponse
    {
        $counts = $this->counts($request, $address);
        if ($this->byLastWay($request, $address)) {
            $key = $this->lastWayKey($address);
            if ($this->limiter->hit($key, $this->settings->integer(SignInPagesSettings::LINK_LAST_WAY_INTERVAL_SECONDS)) > 1) {
                return $this->refuse($address, $this->limiter->availableIn($key));
            }
        }
        $this->hit($counts);

        return null;
    }

    /**
     * Take an address's last way in for a link asked through a frontend's key past the key's own number,
     * from a connection address new to the key ({@see KeyAttemptLimits}): one link in each interval still
     * goes to the address whatever the key's count says, whether or not the address is past its own
     * numbers, by the same one place {@see count()} takes. Such a link is counted by its source alone.
     *
     * @param  string  $address  The address the link would go to.
     * @return ?RefusalResponse Null once the interval's place is taken; `overLimit` with the seconds to wait
     *                          where this interval's link has gone.
     */
    public function takeLastWay(string $address): ?RefusalResponse
    {
        $key = $this->lastWayKey($address);
        if ($this->limiter->attempts($key) > 0 || $this->limiter->hit($key, $this->settings->integer(SignInPagesSettings::LINK_LAST_WAY_INTERVAL_SECONDS)) > 1) {
            return $this->refuse($address, $this->limiter->availableIn($key));
        }

        return null;
    }

    /**
     * The answer to a call over the day's number of links a signed-in browser has asked for its person's
     * own sign-in address; null while it is under it. Nothing is counted.
     *
     * @param  Request  $request  The page's request, with the browser's session.
     * @param  string  $address  The person's sign-in address.
     */
    public function overOwn(Request $request, string $address): ?RefusalResponse
    {
        $over = $this->overCounts($this->ownCounts($request, $address));

        return $over === [] ? null : $this->refuse($address, min($over));
    }

    /**
     * Count one link a signed-in browser asked for its person's own sign-in address.
     *
     * @param  Request  $request  The page's request, with the browser's session.
     * @param  string  $address  The person's sign-in address.
     */
    public function countOwn(Request $request, string $address): void
    {
        $this->hit($this->ownCounts($request, $address));
    }

    /**
     * What a link asked for the address is counted against: the browser's own day where it has signed in
     * with the address, and otherwise the address's hour and day.
     *
     * @param  Request  $request  The page's request.
     * @param  string  $address  The address.
     * @return list<array{0: string, 1: int, 2: int}> Each count's key, its window in seconds and its number.
     */
    private function counts(Request $request, string $address): array
    {
        $fingerprint = $this->fingerprints->of($address);
        if ($this->known->hasSignedInAs($request, $address)) {
            return [[self::key('knownBrowser:'.$this->known->markOf($request->session()).':'.$fingerprint, self::DAY), self::DAY, $this->settings->integer(SignInPagesSettings::LINKS_FROM_KNOWN_BROWSER_PER_DAY)]];
        }

        return [
            [self::key('address:'.$fingerprint, self::HOUR), self::HOUR, $this->settings->integer(SignInPagesSettings::LINKS_TO_ADDRESS_PER_HOUR)],
            [self::key('address:'.$fingerprint, self::DAY), self::DAY, $this->settings->integer(SignInPagesSettings::LINKS_TO_ADDRESS_PER_DAY)],
        ];
    }

    /**
     * What a link a signed-in browser asks for its person's own address is counted against: the browser's
     * own day for that address.
     *
     * @param  Request  $request  The page's request.
     * @param  string  $address  The person's sign-in address.
     * @return list<array{0: string, 1: int, 2: int}> Each count's key, its window in seconds and its number.
     */
    private function ownCounts(Request $request, string $address): array
    {
        return [[self::key('ownAddress:'.$this->known->markOf($request->session()).':'.$this->fingerprints->of($address), self::DAY), self::DAY, $this->settings->integer(SignInPagesSettings::LINKS_TO_OWN_ADDRESS_PER_DAY)]];
    }

    /**
     * The seconds to wait of each count that is at its number.
     *
     * @param  list<array{0: string, 1: int, 2: int}>  $counts  The counts.
     * @return list<int>
     */
    private function overCounts(array $counts): array
    {
        $waits = [];
        foreach ($counts as [$key, , $most]) {
            if ($this->limiter->tooManyAttempts($key, $most)) {
                $waits[] = $this->limiter->availableIn($key);
            }
        }

        return $waits;
    }

    /**
     * Hit each count, outside any transaction.
     *
     * @param  list<array{0: string, 1: int, 2: int}>  $counts  The counts.
     */
    private function hit(array $counts): void
    {
        $this->after->run(function () use ($counts): void {
            foreach ($counts as [$key, $window]) {
                $this->limiter->hit($key, $window);
            }
        });
    }

    /**
     * The answer over a number, counted as a security event against the address's fingerprint.
     *
     * @param  string  $address  The address.
     * @param  int  $seconds  The seconds to wait.
     */
    private function refuse(string $address, int $seconds): RefusalResponse
    {
        $wait = max(1, $seconds);
        $endsAt = CarbonImmutable::instance($this->clock->now())->utc()->setMicrosecond(0)->addSeconds($wait);
        $subject = self::EVENT_SUBJECT.$this->fingerprints->of($address);
        $this->after->run(function () use ($subject, $endsAt): void {
            $this->events->countOverLimit(RateLimitClass::SignIn, CountedBy::Target, $subject, $endsAt);
        });

        return new RefusalResponse(StandardRefusals::overLimit(), ['Retry-After' => (string) $wait]);
    }

    /**
     * The limiter's key of an address's last way in.
     *
     * @param  string  $address  The address.
     */
    private function lastWayKey(string $address): string
    {
        return 'signInPages:linksLastWay:'.$this->fingerprints->of($address);
    }

    /**
     * The limiter's key of one count.
     *
     * @param  string  $subject  What it counts.
     * @param  int  $window  Its window, in seconds.
     */
    private static function key(string $subject, int $window): string
    {
        return 'signInPages:linksToAddress:'.$window.':'.hash('sha256', $subject);
    }
}
