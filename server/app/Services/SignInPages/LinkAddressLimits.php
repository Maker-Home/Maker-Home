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
 * SEC-63): beside the sign-in class's count a minute, links asked by strangers for one address are held
 * to a number an hour and a number a day, both settings, kept for the address whatever source asks, so
 * nobody can flood one inbox all day from many sources. A browser that has signed in with the address
 * before is held to none of those: it has a day's number of its own, larger, kept under its own mark
 * ({@see KnownBrowsers}), which only it can spend, so a stranger who spends the address's numbers never
 * keeps the owner from getting a link.
 *
 * Asked before anything is counted ({@see over()}) and counted once the call goes on ({@see count()}),
 * each written outside any transaction; over a number the call is answered `overLimit` with the seconds
 * to wait, the same for an address on file and one that is not, and the refusal is a security event.
 */
final readonly class LinkAddressLimits
{
    /** An hour, in seconds. */
    private const int HOUR = 3_600;

    /** A day, in seconds. */
    private const int DAY = 86_400;

    /**
     * @param  RateLimiter  $limiter  Laravel's limiter, which counts.
     * @param  SettingsReader  $settings  The numbers.
     * @param  KnownBrowsers  $known  Whether the browser has signed in with the address, and its mark.
     * @param  SecurityEvents  $events  Counts a call over a number.
     * @param  AfterTransactions  $after  Writes each count outside any transaction.
     * @param  ClockInterface  $clock  The time now.
     */
    public function __construct(
        private RateLimiter $limiter,
        private SettingsReader $settings,
        private KnownBrowsers $known,
        private SecurityEvents $events,
        private AfterTransactions $after,
        private ClockInterface $clock,
    ) {}

    /**
     * The answer to a call over one of the numbers for the address; null while it is under them all.
     * Nothing is counted.
     *
     * @param  Request  $request  The page's request, with the browser's session.
     * @param  string  $address  The address the link would go to.
     */
    public function over(Request $request, string $address): ?RefusalResponse
    {
        foreach ($this->counts($request, $address) as [$key, , $most]) {
            if ($this->limiter->tooManyAttempts($key, $most)) {
                $wait = max(1, $this->limiter->availableIn($key));
                $endsAt = CarbonImmutable::instance($this->clock->now())->utc()->setMicrosecond(0)->addSeconds($wait);
                $subject = 'signInLinkAddress:'.hash('sha256', self::normal($address));
                $this->after->run(function () use ($subject, $endsAt): void {
                    $this->events->countOverLimit(RateLimitClass::SignIn, CountedBy::Target, $subject, $endsAt);
                });

                return new RefusalResponse(StandardRefusals::overLimit(), ['Retry-After' => (string) $wait]);
            }
        }

        return null;
    }

    /**
     * Count one link asked for the address.
     *
     * @param  Request  $request  The page's request, with the browser's session.
     * @param  string  $address  The address the link would go to.
     */
    public function count(Request $request, string $address): void
    {
        $counts = $this->counts($request, $address);
        $this->after->run(function () use ($counts): void {
            foreach ($counts as [$key, $window]) {
                $this->limiter->hit($key, $window);
            }
        });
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
        $address = self::normal($address);
        if ($this->known->hasSignedInAs($request, $address)) {
            return [[self::key('knownBrowser:'.$this->known->markOf($request->session()).':'.$address, self::DAY), self::DAY, $this->settings->integer(SignInPagesSettings::LINKS_FROM_KNOWN_BROWSER_PER_DAY)]];
        }

        return [
            [self::key('address:'.$address, self::HOUR), self::HOUR, $this->settings->integer(SignInPagesSettings::LINKS_TO_ADDRESS_PER_HOUR)],
            [self::key('address:'.$address, self::DAY), self::DAY, $this->settings->integer(SignInPagesSettings::LINKS_TO_ADDRESS_PER_DAY)],
        ];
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

    /**
     * An address as it is counted: trimmed, in lower case.
     *
     * @param  string  $address  The address.
     */
    private static function normal(string $address): string
    {
        return mb_strtolower(trim($address));
    }
}
