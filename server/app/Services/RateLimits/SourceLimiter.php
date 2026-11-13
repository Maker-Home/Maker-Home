<?php

declare(strict_types=1);

namespace App\Services\RateLimits;

use App\Contracts\RateLimits\RefusedCredentialLimit;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\CountedBy;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\CredentialKind;
use App\Enums\RateLimits\SecurityEventKind;
use App\Support\Api\AddressFacts;
use App\Support\Api\Caller;
use App\Support\Api\RefusalResponse;
use App\Support\Api\StandardRefusals;
use App\Support\RateLimits\IpAddress;
use App\Support\RateLimits\RateLimitSettings;
use App\Support\RateLimits\RateLimitTarget;
use Carbon\CarbonImmutable;
use Illuminate\Cache\RateLimiter;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Cache\RateLimiting\Unlimited;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Http\Request;
use Psr\Clock\ClockInterface;

/**
 * The named limiter of every rate limit class (docs/design.md SEC-7, SEC-55, SEC-63): what one call is
 * counted against, counted by Laravel's own limiter in the cache store the server is configured with, so
 * the limits hold across every server process.
 *
 * A call is counted against its source, and against its target too when the class is counted by target
 * and the call's target is known ({@see RateLimitTarget}). The source is what the credential names, where
 * the class counts it: the token itself for a personal token where the class counts tokens, otherwise the
 * person for any person's token, and the key for a key alone. Otherwise, and always for a call with no
 * credential, it is the caller's address as the one caller-address function worked it out, an IPv6
 * address by its /64. The numbers are settings, each calls a minute. Over a limit the call is answered
 * `overLimit` with `Retry-After`, the seconds to wait, and the refusal is counted as a security event.
 * Nothing here depends on a front: the limits are whole without one.
 *
 * A target over its limit is refused, as a source is: the limit by target is for brakes whose cost is a
 * wait, such as the links emailed to one address or the seats held at one event. It must not be given an
 * account's sign-in attempts, since anyone who knows the account's sign-in address could then keep it
 * refused for as long as they liked, the lockout SEC-63 rules out.
 *
 * A credential that was sent and refused is counted here too ({@see refusedCredential()}), against the
 * caller's address by a number of its own, so that guessing a token or a key is limited.
 */
final readonly class SourceLimiter implements RefusedCredentialLimit
{
    /** How long a limit's window is, in seconds. */
    private const int WINDOW_SECONDS = 60;

    /** The name the refused credentials are counted under, beside the classes' names. */
    private const string BAD_CREDENTIAL = 'badCredential';

    /**
     * @param  RateLimiter  $limiter  Laravel's limiter.
     * @param  SettingsReader  $settings  The numbers.
     * @param  SecurityEvents  $events  Counts a call over a limit, and a refused credential.
     * @param  CacheFactory  $caches  The cache stores, to read the moment a wait ends.
     * @param  Config  $config  Names the store the limiter counts in.
     * @param  ClockInterface  $clock  The time now.
     */
    public function __construct(
        private RateLimiter $limiter,
        private SettingsReader $settings,
        private SecurityEvents $events,
        private CacheFactory $caches,
        private Config $config,
        private ClockInterface $clock,
    ) {}

    /**
     * Count one call against its class's limits.
     *
     * @param  RateLimitClass  $class  The operation's class.
     * @param  Request  $request  The call.
     * @return RefusalResponse|Unlimited The refusal when the call is over a limit; otherwise Laravel's sign
     *                                   to go on, the call already counted.
     */
    public function limit(RateLimitClass $class, Request $request): RefusalResponse|Unlimited
    {
        return $this->limitCounts($class, $this->countsFor($class, $request));
    }

    /**
     * Count one call against limits its caller worked out, for a call that is not an operation and whose
     * source is what it presents: the token address counts a registered client at the address it calls
     * from, and the sign-in session of a code or a renewal value as one person's brake. Each count is
     * kept and refused as {@see Limit()} keeps and refuses its own.
     *
     * @param  RateLimitClass  $class  The class the limits belong to.
     * @param  list<array{0: CountedBy, 1: string, 2: int}>  $counts  What each count is by, its subject, and the most calls a minute.
     * @return RefusalResponse|Unlimited The refusal when the call is over a limit; otherwise Laravel's sign
     *                                   to go on, the call already counted.
     */
    public function limitCounts(RateLimitClass $class, array $counts): RefusalResponse|Unlimited
    {
        foreach ($counts as [$countedBy, $subject, $maximum]) {
            $key = $this->key($class->value, $countedBy, $subject);
            if ($this->limiter->tooManyAttempts($key, $maximum)) {
                [$endsAt, $wait] = $this->waitOf($key);
                $this->events->countOverLimit($class, $countedBy, $subject, $endsAt);

                return self::overLimit($wait);
            }
        }
        foreach ($counts as [$countedBy, $subject]) {
            $this->limiter->hit($this->key($class->value, $countedBy, $subject), self::WINDOW_SECONDS);
        }

        return Limit::none();
    }

    /**
     * Count a refused credential against the caller's address, an IPv6 one by its /64, and write it as a
     * security event. The number is the setting {@see RateLimitSettings::BAD_CREDENTIAL_PER_MINUTE}.
     *
     * @param  Request  $request  A request whose connection the API layer has read.
     * @return ?RefusalResponse The refusal `overLimit` with `Retry-After` once the address is over the
     *                          number; null while it is under, the refusal already counted.
     */
    #[\Override]
    public function refusedCredential(Request $request): ?RefusalResponse
    {
        $subject = $this->addressOf($request);
        $this->events->countRefusal(SecurityEventKind::BadCredential, $subject);
        $key = $this->key(self::BAD_CREDENTIAL, CountedBy::Address, $subject);
        if ($this->limiter->tooManyAttempts($key, $this->settings->integer(RateLimitSettings::BAD_CREDENTIAL_PER_MINUTE))) {
            return self::overLimit($this->waitOf($key)[1]);
        }
        $this->limiter->hit($key, self::WINDOW_SECONDS);

        return null;
    }

    /**
     * What a call is counted against: its source, and its target where the class counts one and the call
     * names one.
     *
     * @param  RateLimitClass  $class  The class.
     * @param  Request  $request  The call.
     * @return list<array{0: CountedBy, 1: string, 2: int}> What each count is by, its subject, and the most calls a minute.
     */
    public function countsFor(RateLimitClass $class, Request $request): array
    {
        [$countedBy, $subject] = $this->source($class, $request);
        $counts = [[$countedBy, $subject, $this->settings->integer(RateLimitSettings::perSource($class))]];
        $target = RateLimitTarget::of($request);
        if ($target !== null && in_array(CountedBy::Target, $class->countedBy(), true)) {
            $counts[] = [CountedBy::Target, $target->subject, $this->settings->integer(RateLimitSettings::perTarget($class))];
        }

        return $counts;
    }

    /**
     * The source of a call, as the class counts it.
     *
     * @param  RateLimitClass  $class  The class.
     * @param  Request  $request  The call.
     * @return array{0: CountedBy, 1: string}
     */
    private function source(RateLimitClass $class, Request $request): array
    {
        $caller = $this->callerOf($request);
        $counted = $class->countedBy();
        if ($caller->credential === CredentialKind::PersonalToken && $caller->signInSessionId !== null && in_array(CountedBy::Token, $counted, true)) {
            return [CountedBy::Token, $caller->signInSessionId->value];
        }
        if ($caller->personId !== null && in_array(CountedBy::Person, $counted, true)) {
            return [CountedBy::Person, $caller->personId->value];
        }
        if ($caller->credential === CredentialKind::IntegrationKey && $caller->integrationKeyId !== null && in_array(CountedBy::Key, $counted, true)) {
            return [CountedBy::Key, $caller->integrationKeyId->value];
        }

        return [CountedBy::Address, $this->addressOf($request)];
    }

    /**
     * The caller's address as a limit counts it: canonical, an IPv6 address by its /64.
     *
     * @param  Request  $request  A request whose connection the API layer has read.
     */
    private function addressOf(Request $request): string
    {
        $address = AddressFacts::of($request)->callerAddress();

        return IpAddress::parse($address)?->countedAs() ?? $address;
    }

    /**
     * When the wait of a count over its limit ends, and the seconds to it, from one reading of the clock.
     *
     * The end is the moment Laravel's limiter keeps beside the count (its `:timer` entry, in the store the
     * limiter counts in), read as it is, so every refusal in one wait names the same end and is counted on
     * the same row. The seconds are at least one: in the last second of a wait the count may outlive its
     * end by a moment.
     *
     * @param  string  $key  The count's key.
     * @return array{0: CarbonImmutable, 1: int<1, max>}
     */
    private function waitOf(string $key): array
    {
        $now = CarbonImmutable::instance($this->clock->now())->utc();
        $store = $this->config->get('cache.limiter');
        $timer = $this->caches->store(is_string($store) ? $store : null)->get($this->limiter->cleanRateLimiterKey($key).':timer');
        $endsAt = is_numeric($timer)
            ? CarbonImmutable::createFromTimestampUTC((int) $timer)
            : $now->setMicrosecond(0)->addSeconds(self::WINDOW_SECONDS);

        return [$endsAt, max(1, $endsAt->getTimestamp() - $now->getTimestamp())];
    }

    /**
     * The answer to a caller over a limit.
     *
     * @param  int  $wait  The seconds to wait.
     */
    private static function overLimit(int $wait): RefusalResponse
    {
        return new RefusalResponse(StandardRefusals::overLimit(), ['Retry-After' => (string) $wait]);
    }

    /**
     * The caller, or nobody for a call that is not an operation: a sign-in page is limited by the same
     * classes, and no caller is identified for it.
     *
     * @param  Request  $request  The call.
     */
    private function callerOf(Request $request): Caller
    {
        try {
            return Caller::of($request);
        } catch (\LogicException) {
            return Caller::nobody();
        }
    }

    /**
     * The limiter's key of one count.
     *
     * @param  string  $limit  The class's value, or the name of the refused credentials' limit.
     * @param  CountedBy  $countedBy  What it counts.
     * @param  string  $subject  Its subject.
     */
    private function key(string $limit, CountedBy $countedBy, string $subject): string
    {
        return 'rateLimit:'.$limit.':'.$countedBy->value.':'.hash('sha256', $subject);
    }
}
