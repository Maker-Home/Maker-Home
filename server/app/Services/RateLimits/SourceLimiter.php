<?php

declare(strict_types=1);

namespace App\Services\RateLimits;

use App\Contracts\RateLimits\MadeLimit;
use App\Contracts\RateLimits\RefusedCredentialLimit;
use App\Contracts\RateLimits\TargetLimit;
use App\Contracts\RateLimits\UnknownCodeLimit;
use App\Contracts\SettingsReader;
use App\Contracts\SignIn\SinglePurposeLinks;
use App\Enums\AddressVoucher;
use App\Enums\Catalogue\CountedBy;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\CredentialType;
use App\Enums\RateLimits\SecurityEventType;
use App\Support\Api\AddressFacts;
use App\Support\Api\Caller;
use App\Support\Api\RefusalResponse;
use App\Support\Api\StandardRefusals;
use App\Support\PublicId;
use App\Support\RateLimits\IpAddress;
use App\Support\RateLimits\RateLimitSettings;
use App\Support\RateLimits\RateLimitTarget;
use App\Support\Refusal;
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
 * and the call's target is known ({@see RateLimitTarget}). An operation's target is counted by
 * {@see limitTarget()}, in a step of its own once the caller is known to be allowed (SEC-10, SEC-63), so
 * the rate limit step counts an operation's source alone; a sign-in page keeps its target on the request
 * before its limit is counted, and both are counted together. The source is what the credential names, where
 * the class counts it, where the class counts tokens: the token itself for a personal token, and for a
 * single-purpose link's token the link it was exchanged from, so every session exchanged from one link is
 * one source (SEC-32), and one that names no person is not counted by its address alone (R56); otherwise
 * the person for any person's token where the class counts people, and
 * the key for a key alone in every
 * class, so a stolen key has a limit of its own and keys behind one address do not share one (D105),
 * but for a frontend's key stating the address of the person it calls for, which is counted by that
 * address where the class does not count keys (SEC-54).
 * Otherwise, and always for a call with no
 * credential, it is the caller's address as the one caller-address function worked it out, an IPv6
 * address by its /64. The numbers are settings, each calls in its class's window, a minute but for a
 * class that counts a day. Over a limit the call is answered
 * `overLimit` with `Retry-After`, the seconds to wait, and the refusal is counted as a security event.
 * Nothing here depends on a front: the limits are whole without one.
 *
 * A target over its limit is refused, as a source is: the limit by target is for brakes whose cost is a
 * wait, such as the links emailed to one address or the seats held at one event. It must not be given an
 * account's sign-in attempts, since anyone who knows the account's sign-in address could then keep it
 * refused for as long as they liked, the lockout SEC-63 rules out.
 *
 * A credential that was sent and refused is counted here too ({@see refusedCredential()}), against the
 * caller's address by a number of its own, so that guessing a token or a key is limited. So is a scanned
 * code that belongs to nobody, for a class that caps them ({@see countUnknownCode()}), against the caller
 * by the hour and by the day (ACC-25, EVT-9), and past either cap every scan of theirs is refused before
 * its code is looked at ({@see limitUnknownCode()}).
 *
 * A class that counts what its operation makes ({@see RateLimitClass::countsWhatIsMade()}) is asked here
 * and counted nothing by the rate limit step; its operation counts each thing made ({@see countMade()}),
 * once the transaction that made it commits, by the same key, so a call that makes nothing is not
 * counted. Two calls at once may both pass the step and both make, as two calls of any class may both
 * pass before either is counted.
 *
 * Every count, and every security event, is written outside any transaction ({@see AfterTransactions}):
 * at once when none is open, as for the layer's own limit step, or else once the outermost has ended, as
 * for the brake the token address puts on one sign-in session, so a refused call's rollback takes no
 * count with it and no store counts one twice.
 */
final readonly class SourceLimiter implements MadeLimit, RefusedCredentialLimit, TargetLimit, UnknownCodeLimit
{
    /**
     * How long the window of the refused credentials is, and of every class but one that counts a day, in
     * seconds: a count lasts no longer from the moment it was made.
     */
    public const int WINDOW_SECONDS = 60;

    /** The name the refused credentials are counted under, beside the classes' names. */
    private const string BAD_CREDENTIAL = 'badCredential';

    /**
     * @param  RateLimiter  $limiter  Laravel's limiter.
     * @param  SettingsReader  $settings  The numbers.
     * @param  SecurityEvents  $events  Counts a call over a limit, and a refused credential.
     * @param  CacheFactory  $caches  The cache stores, to read the moment a wait ends.
     * @param  Config  $config  Names the store the limiter counts in.
     * @param  ClockInterface  $clock  The time now.
     * @param  AfterTransactions  $after  Writes each count outside any transaction.
     * @param  SinglePurposeLinks  $links  The link a link's token was exchanged from.
     */
    public function __construct(
        private RateLimiter $limiter,
        private SettingsReader $settings,
        private SecurityEvents $events,
        private CacheFactory $caches,
        private Config $config,
        private ClockInterface $clock,
        private AfterTransactions $after,
        private SinglePurposeLinks $links,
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
        $counts = $this->countsFor($class, $request);
        if (! $class->countsWhatIsMade()) {
            return $this->limitCounts($class, $counts);
        }
        $refused = $this->overAny($class, $counts, $class->value, null);

        return $refused ?? Limit::none();
    }

    /**
     * Count one thing made by a person against its class, by the key the class's source count has, once
     * the transaction that made it commits.
     *
     * @param  RateLimitClass  $class  The class, which counts what is made by the person.
     * @param  PublicId  $personId  The person who made it.
     *
     * @throws \LogicException When the class counts every call, or does not count people.
     */
    #[\Override]
    public function countMade(RateLimitClass $class, PublicId $personId): void
    {
        if (! $class->countsWhatIsMade() || ! in_array(CountedBy::Person, $class->countedBy(), true)) {
            throw new \LogicException("The class {$class->value} counts every call, or counts no person: it is counted by the rate limit step.");
        }
        $key = $this->key($class->value, CountedBy::Person, $personId->value);
        $window = $class->windowSeconds();
        $this->after->runOnceCommitted(function () use ($key, $window): void {
            $this->limiter->hit($key, $window);
        });
    }

    /**
     * Whether a person is past their number of things made in the class, asked by the key {@see countMade()}
     * counts under and against the class's number, counting nothing.
     *
     * @param  RateLimitClass  $class  The class, which counts what is made by the person.
     * @param  PublicId  $personId  The person.
     *
     * @throws \LogicException When the class counts every call, or does not count people.
     */
    #[\Override]
    public function limitMade(RateLimitClass $class, PublicId $personId): ?RefusalResponse
    {
        if (! $class->countsWhatIsMade() || ! in_array(CountedBy::Person, $class->countedBy(), true)) {
            throw new \LogicException("The class {$class->value} counts every call, or counts no person: it is limited by the rate limit step.");
        }

        return $this->overAny($class, [[CountedBy::Person, $personId->value, $this->settings->integer(RateLimitSettings::perSource($class))]], $class->value, null);
    }

    /**
     * Count one call against limits its caller worked out, for a call that is not an operation: the token
     * address counts the browser's address a frontend's key states, or the connection's, and the sign-in
     * session of a code or a renewal value as one person's brake. Each count is
     * kept and refused as {@see Limit()} keeps and refuses its own. A count kept under a name of its own
     * is apart from the class's: the token address counts a browser's address apart from the sign-in
     * pages, so what is spent at one does not stop the other.
     *
     * @param  RateLimitClass  $class  The class the limits belong to, whose refusals are counted.
     * @param  list<array{0: CountedBy, 1: string, 2: int, 3?: string}>  $counts  What each count is by, its subject, the most calls a
     *                                                                            minute, and the name it is kept under where it has
     *                                                                            one of its own, shared by every class.
     * @param  ?string  $under  The name the counts are kept under; null for the class's own. A count that names its own is kept under that.
     * @param  ?\Closure(\Throwable): void  $whenNotWritten  Told of a count, or a security event, that could not
     *                                                       be written, which then throws nothing; null to let it throw
     *                                                       where it is written. For a caller whose transaction may
     *                                                       already have committed what must reach its client.
     * @return RefusalResponse|Unlimited The refusal when the call is over a limit; otherwise Laravel's sign
     *                                   to go on, the call already counted.
     */
    public function limitCounts(RateLimitClass $class, array $counts, ?string $under = null, ?\Closure $whenNotWritten = null): RefusalResponse|Unlimited
    {
        $limit = $under ?? $class->value;
        $refused = $this->overAny($class, $counts, $limit, $whenNotWritten);
        if ($refused !== null) {
            return $refused;
        }
        $keys = array_map(fn (array $count): string => $this->key($count[3] ?? $limit, $count[0], $count[1]), $counts);
        $window = $class->windowSeconds();
        $this->after->run(self::guarded(function () use ($keys, $window): void {
            foreach ($keys as $key) {
                $this->limiter->hit($key, $window);
            }
        }, $whenNotWritten));

        return Limit::none();
    }

    /**
     * The refusal of the first count over its limit, counted as a security event; null where none is.
     *
     * @param  RateLimitClass  $class  The class the limits belong to.
     * @param  list<array{0: CountedBy, 1: string, 2: int, 3?: string}>  $counts  The counts, as {@see limitCounts()} takes them.
     * @param  string  $limit  The name the counts are kept under, where a count names none of its own.
     * @param  ?\Closure(\Throwable): void  $whenNotWritten  Told of a security event that could not be written; null to let it throw.
     */
    private function overAny(RateLimitClass $class, array $counts, string $limit, ?\Closure $whenNotWritten): ?RefusalResponse
    {
        foreach ($counts as $count) {
            [$countedBy, $subject, $maximum] = $count;
            $key = $this->key($count[3] ?? $limit, $countedBy, $subject);
            if ($this->limiter->tooManyAttempts($key, $maximum)) {
                [$endsAt, $wait] = $this->waitOf($key, $class->windowSeconds());
                $this->after->run(self::guarded(function () use ($class, $countedBy, $subject, $endsAt): void {
                    $this->events->countOverLimit($class, $countedBy, $subject, $endsAt);
                }, $whenNotWritten));

                return self::overLimitAnswer($wait);
            }
        }

        return null;
    }

    /**
     * A write that tells of its own failure and throws nothing, where it is given someone to tell.
     *
     * @param  \Closure(): void  $write  The write.
     * @param  ?\Closure(\Throwable): void  $whenNotWritten  Told of a failure; null to let it throw.
     * @return \Closure(): void
     */
    private static function guarded(\Closure $write, ?\Closure $whenNotWritten): \Closure
    {
        if ($whenNotWritten === null) {
            return $write;
        }

        return static function () use ($write, $whenNotWritten): void {
            try {
                $write();
            } catch (\Throwable $failure) {
                $whenNotWritten($failure);
            }
        };
    }

    /**
     * Whether the caller who scans, their person or else their key, is past the cap on codes that belong
     * to nobody by the hour or by the day, each by its setting, asked before a code is looked at. Past
     * either, the scan is refused with the time to wait until that count's window ends, and the refusal is
     * counted as a security event of the class, as any count over its limit is. Nothing is counted here.
     *
     * @param  RateLimitClass  $class  The class, which caps codes that belong to nobody.
     * @param  Caller  $caller  Who scans.
     * @param  string  $message  The words of the refusal.
     *
     * @throws \LogicException When the class caps no codes, or the caller is neither a person nor a key.
     */
    #[\Override]
    public function limitUnknownCode(RateLimitClass $class, Caller $caller, string $message): ?RefusalResponse
    {
        [$countedBy, $subject] = self::unknownCodeSource($class, $caller);
        foreach (self::unknownCodeCounts($class) as [$setting, $window]) {
            $key = $this->key($setting, $countedBy, $subject);
            if ($this->limiter->tooManyAttempts($key, $this->settings->integer($setting))) {
                [$endsAt, $wait] = $this->waitOf($key, $window);
                $this->after->run(function () use ($class, $countedBy, $subject, $endsAt): void {
                    $this->events->countOverLimit($class, $countedBy, $subject, $endsAt);
                });

                return new RefusalResponse(new Refusal(RefusalCode::OverLimit, $message, 'The caller is past a cap on scanned codes that belong to nobody. Retry-After gives the seconds to wait.'), ['Retry-After' => (string) $wait]);
            }
        }

        return null;
    }

    /**
     * Count one scanned code that belongs to nobody against the caller who scanned it, their person or
     * else their key, by the hour and by the day, outside any transaction. The code that reaches a cap is
     * written as one security event of its own type, naming the caller and the cap, which alerts the
     * admins at once: the count reaches its cap once a window, since a caller at the cap is refused before
     * a code is counted.
     *
     * @param  RateLimitClass  $class  The class, which caps codes that belong to nobody.
     * @param  Caller  $caller  Who scanned it.
     *
     * @throws \LogicException When the class caps no codes, or the caller is neither a person nor a key.
     */
    #[\Override]
    public function countUnknownCode(RateLimitClass $class, Caller $caller): void
    {
        [$countedBy, $subject] = self::unknownCodeSource($class, $caller);
        $keys = array_map(fn (array $count): array => [$this->key($count[0], $countedBy, $subject), $count[1], $this->settings->integer($count[0]), $count[2]], self::unknownCodeCounts($class));
        $this->after->run(function () use ($keys, $countedBy, $subject): void {
            foreach ($keys as [$key, $window, $cap, $per]) {
                if ($this->limiter->hit($key, $window) === $cap) {
                    $this->events->countRefusal(SecurityEventType::UnknownCodesCapReached, "{$countedBy->value} {$subject} per {$per}");
                }
            }
        });
    }

    /**
     * Whom codes that belong to nobody are counted against: the caller's person, or else their key.
     *
     * @param  RateLimitClass  $class  The class, which caps codes that belong to nobody.
     * @param  Caller  $caller  Who scans.
     * @return array{0: CountedBy, 1: string}
     *
     * @throws \LogicException When the class caps no codes, or the caller is neither a person nor a key.
     */
    private static function unknownCodeSource(RateLimitClass $class, Caller $caller): array
    {
        if (! $class->capsUnknownCodes()) {
            throw new \LogicException("The class {$class->value} caps no codes that belong to nobody.");
        }

        return match (true) {
            $caller->personId !== null => [CountedBy::Person, $caller->personId->value],
            $caller->integrationKeyId !== null => [CountedBy::Key, $caller->integrationKeyId->value],
            default => throw new \LogicException('Codes that belong to nobody are counted against a person or a key.'),
        };
    }

    /**
     * The two caps on codes that belong to nobody: each setting's name, which its count is kept under, its
     * window in seconds, and the word its security event names it by.
     *
     * @param  RateLimitClass  $class  The class, which caps codes that belong to nobody.
     * @return list<array{0: string, 1: int, 2: string}>
     */
    private static function unknownCodeCounts(RateLimitClass $class): array
    {
        return [[RateLimitSettings::unknownCodesPerHour($class), 3_600, 'hour'], [RateLimitSettings::unknownCodesPerDay($class), 86_400, 'day']];
    }

    /**
     * Whether an address is past the number of refused credentials, counting nothing.
     *
     * @param  string  $callerAddress  The caller's address.
     */
    #[\Override]
    public function overLimit(string $callerAddress): ?RefusalResponse
    {
        $key = $this->key(self::BAD_CREDENTIAL, CountedBy::Address, self::countedAs($callerAddress));

        return $this->limiter->tooManyAttempts($key, $this->settings->integer(RateLimitSettings::BAD_CREDENTIAL_PER_MINUTE))
            ? self::overLimitAnswer($this->waitOf($key, self::WINDOW_SECONDS)[1])
            : null;
    }

    /**
     * Count a refused credential against the caller's address, an IPv6 one by its /64, and write it as a
     * security event. The number is the setting {@see RateLimitSettings::BAD_CREDENTIAL_PER_MINUTE}.
     *
     * @param  string  $callerAddress  The caller's address.
     * @return ?RefusalResponse The refusal `overLimit` with `Retry-After` once the address is over the
     *                          number; null while it is under, the refusal counted.
     */
    #[\Override]
    public function refusedCredential(string $callerAddress): ?RefusalResponse
    {
        $subject = self::countedAs($callerAddress);
        $this->after->run(function () use ($subject): void {
            $this->events->countRefusal(SecurityEventType::BadCredential, $subject);
        });
        $key = $this->key(self::BAD_CREDENTIAL, CountedBy::Address, $subject);
        if ($this->limiter->tooManyAttempts($key, $this->settings->integer(RateLimitSettings::BAD_CREDENTIAL_PER_MINUTE))) {
            return self::overLimitAnswer($this->waitOf($key, self::WINDOW_SECONDS)[1]);
        }
        $this->after->run(function () use ($key): void {
            $this->limiter->hit($key, self::WINDOW_SECONDS);
        });

        return null;
    }

    /**
     * Count a call nobody has proven yet against the caller's address, by the number of refused
     * credentials, after any transaction, writing no security event.
     *
     * @param  string  $callerAddress  The caller's address.
     */
    #[\Override]
    public function countUnproven(string $callerAddress): void
    {
        $key = $this->key(self::BAD_CREDENTIAL, CountedBy::Address, self::countedAs($callerAddress));
        $this->after->run(function () use ($key): void {
            $this->limiter->hit($key, self::WINDOW_SECONDS);
        });
    }

    /**
     * Take back one count of a call proven since, after any transaction, while the count stands.
     *
     * @param  string  $callerAddress  The caller's address.
     */
    #[\Override]
    public function takeBack(string $callerAddress): void
    {
        $key = $this->key(self::BAD_CREDENTIAL, CountedBy::Address, self::countedAs($callerAddress));
        $this->after->run(function () use ($key): void {
            if ($this->limiter->attempts($key) > 0) {
                $this->limiter->decrement($key, self::WINDOW_SECONDS);
            }
        });
    }

    /**
     * What a call is counted against: its source, and its target where the call names one. A target that
     * names a setting of its own is counted by that number and kept under that setting's name, so every
     * class aimed at it adds to one count; any other by its class's number, apart for each class.
     *
     * @param  RateLimitClass  $class  The class.
     * @param  Request  $request  The call.
     * @return list<array{0: CountedBy, 1: string, 2: int, 3?: string}> What each count is by, its subject, the most calls a minute, and
     *                                                                  the name it is kept under where it has one of its own.
     *
     * @throws \LogicException When the call names a target and its class counts none: a target an
     *                         operation declares is never passed over in silence (SEC-7, R181).
     */
    public function countsFor(RateLimitClass $class, Request $request): array
    {
        [$countedBy, $subject] = $this->source($class, $request);
        $counts = [[$countedBy, $subject, $this->settings->integer(RateLimitSettings::perSource($class))]];
        $target = RateLimitTarget::of($request);
        if ($target === null) {
            return $counts;
        }
        if (! in_array(CountedBy::Target, $class->countedBy(), true)) {
            throw new \LogicException("A call of the class {$class->value} names a target, and the class counts none: it would be passed over in silence (SEC-7).");
        }
        $counts[] = $this->targetCount($class, $target);

        return $counts;
    }

    /**
     * Count one call of an operation against its target, apart from its source, which the rate limit
     * step has counted already.
     *
     * @param  RateLimitClass  $class  The operation's class.
     * @param  RateLimitTarget  $target  What the call is aimed at.
     *
     * @throws \LogicException When the class counts no target: a target an operation declares is never
     *                         passed over in silence (SEC-7, R181).
     */
    #[\Override]
    public function limitTarget(RateLimitClass $class, RateLimitTarget $target): ?RefusalResponse
    {
        if (! in_array(CountedBy::Target, $class->countedBy(), true)) {
            throw new \LogicException("A call of the class {$class->value} names a target, and the class counts none: it would be passed over in silence (SEC-7).");
        }
        $counted = $this->limitCounts($class, [$this->targetCount($class, $target)]);

        return $counted instanceof RefusalResponse ? $counted : null;
    }

    /**
     * The count of a target: by its class's number, apart for each class, or where the target names a
     * setting of its own, by that number and under that setting's name, so every class aimed at it adds
     * to one count.
     *
     * @param  RateLimitClass  $class  The class.
     * @param  RateLimitTarget  $target  The target.
     * @return array{0: CountedBy, 1: string, 2: int, 3?: string}
     */
    private function targetCount(RateLimitClass $class, RateLimitTarget $target): array
    {
        $setting = $target->setting();

        return $setting === null
            ? [CountedBy::Target, $target->subject, $this->settings->integer(RateLimitSettings::perTarget($class))]
            : [CountedBy::Target, $target->subject, $this->settings->integer($setting), $setting];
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
        $ownSource = $caller->credential === CredentialType::PersonalToken || $caller->credential === CredentialType::Link;
        if ($ownSource && $caller->signInSessionId !== null && in_array(CountedBy::Token, $counted, true)) {
            $link = $caller->credential === CredentialType::Link ? $this->links->linkIdOf($caller->signInSessionId) : null;

            return [CountedBy::Token, ($link ?? $caller->signInSessionId)->value];
        }
        if ($caller->personId !== null && in_array(CountedBy::Person, $counted, true)) {
            return [CountedBy::Person, $caller->personId->value];
        }
        if ($caller->credential === CredentialType::IntegrationKey && $caller->integrationKeyId !== null
            && (in_array(CountedBy::Key, $counted, true) || AddressFacts::of($request)->vouchedBy !== AddressVoucher::FrontendKey)) {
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
        return self::countedAs(AddressFacts::of($request)->callerAddress());
    }

    /**
     * An address as a limit counts it: canonical, an IPv6 address by its /64; anything that is not an
     * address as it is.
     *
     * @param  string  $address  The address.
     */
    public static function countedAs(string $address): string
    {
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
     * @param  int  $window  The count's window, in seconds, for a count whose end is not kept.
     * @return array{0: CarbonImmutable, 1: int<1, max>}
     */
    private function waitOf(string $key, int $window): array
    {
        $now = CarbonImmutable::instance($this->clock->now())->utc();
        $store = $this->config->get('cache.limiter');
        $timer = $this->caches->store(is_string($store) ? $store : null)->get($this->limiter->cleanRateLimiterKey($key).':timer');
        $endsAt = is_numeric($timer)
            ? CarbonImmutable::createFromTimestampUTC((int) $timer)
            : $now->setMicrosecond(0)->addSeconds($window);

        return [$endsAt, max(1, $endsAt->getTimestamp() - $now->getTimestamp())];
    }

    /**
     * The answer to a caller over a limit.
     *
     * @param  int  $wait  The seconds to wait.
     */
    private static function overLimitAnswer(int $wait): RefusalResponse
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
     * @param  string  $limit  The class's value, the name of the refused credentials' limit, or the
     *                         setting a count of its own is kept under.
     * @param  CountedBy  $countedBy  What it counts.
     * @param  string  $subject  Its subject.
     */
    private function key(string $limit, CountedBy $countedBy, string $subject): string
    {
        return 'rateLimit:'.$limit.':'.$countedBy->value.':'.hash('sha256', $subject);
    }
}
