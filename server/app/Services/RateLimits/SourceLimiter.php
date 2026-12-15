<?php

declare(strict_types=1);

namespace App\Services\RateLimits;

use App\Contracts\RateLimits\FailureLimit;
use App\Contracts\RateLimits\MadeLimit;
use App\Contracts\RateLimits\TargetLimit;
use App\Contracts\SettingsReader;
use App\Contracts\SignIn\SinglePurposeLinkRepository;
use App\Enums\AddressVoucher;
use App\Enums\Catalogue\CountedBy;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\CredentialType;
use App\Enums\RateLimits\SecurityEventType;
use App\Support\Api\AddressDetails;
use App\Support\Api\Caller;
use App\Support\Api\RefusalResponse;
use App\Support\Api\StandardRefusals;
use App\Support\PublicId;
use App\Support\RateLimits\IpAddress;
use App\Support\RateLimits\PendingFailure;
use App\Support\RateLimits\RateLimitSettings;
use App\Support\RateLimits\RateLimitTarget;
use Carbon\CarbonImmutable;
use Illuminate\Cache\RateLimiter;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Cache\RateLimiting\Unlimited;
use Illuminate\Http\Request;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * The named limiter of every rate limit class (docs/design.md SEC-7, SEC-55, SEC-63): what one call is
 * counted against, counted under the keys of Laravel's own limiter in the cache store the server is
 * configured with, so the limits hold across every server process, and on the database each count is
 * counted and checked in one statement ({@see RateLimitCounts}).
 *
 * A call is counted against its source, and against its target too when the class is counted by target
 * and the call's target is known ({@see RateLimitTarget}). An operation's target is counted by
 * {@see countTarget()}, in a step of its own once the caller is known to be allowed (SEC-10, SEC-63), so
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
 * address by its /64. The numbers are settings, each calls in its session's window, a minute but for a
 * class that counts a day. Over a limit the call is answered
 * `overLimit` with `Retry-After`, the seconds to wait, and the refusal is counted as a security event.
 * Nothing here depends on a front: the limits are whole without one.
 *
 * A target over its limit is refused, as a source is: the limit by target is for brakes whose cost is a
 * wait, such as the links emailed to one address or the seats held at one event. It must not be given an
 * account's sign-in attempts, since anyone who knows the account's sign-in address could then keep it
 * refused for as long as they liked, the lockout SEC-63 rules out.
 *
 * Every class also limits failures ({@see FailureLimit}): a call answered with a refusal of a type that
 * fails is counted against its source ({@see countFailure()}), under the class's failure name and never
 * by a target, by a much lower number of its own in a minute, whatever the session's window. {@see Limit()}
 * and {@see limitCounts()} ask it of each count not by target before they ask or count calls, so past
 * it every call of the class from that source is answered `overLimit` with the seconds to the minute's
 * end, before anything it sent is looked at, and is counted as neither a call nor a failure. A success
 * clears nothing. The failure that reaches the number is written as one security event. The class of the
 * webhook door is left to its operation ({@see RateLimitClass::countsFailuresInItsOperation()}), which
 * asks and counts it by the call's address with the same counts ({@see checkOverLimit()},
 * {@see countUnproven()}, {@see decrementUnproven()}).
 *
 * A credential that was sent and refused is counted here too ({@see countRefusedCredential()}), as a failure
 * of its class against the caller's address, by the step that identifies the caller, the token address
 * and the webhook door and its job, so that guessing a token or a key is limited.
 *
 * A class that counts what its operation makes ({@see RateLimitClass::countsWhatIsMade()}) is asked here
 * and counted nothing by the rate limit step; its operation counts each thing made ({@see countMade()}),
 * once the transaction that made it commits, by the same key, so a call that makes nothing is not
 * counted. Two calls at once may both pass the step and both make, since nothing is counted until it
 * is made; a call of any other session is counted as it is checked, so of two at the number one passes.
 *
 * Every count, and every security event, is written outside any transaction ({@see AfterTransactions}):
 * at once when none is open, as for the layer's own limit step, or else once the outermost has ended, as
 * for the brake the token address puts on one sign-in session, so a refused call's rollback takes no
 * count with it and no store counts one twice.
 */
final readonly class SourceLimiter implements FailureLimit, MadeLimit, TargetLimit
{
    /**
     * How long the window of the failures is, a minute of the clock, and of every class but one that counts
     * a day, in seconds.
     */
    public const int WINDOW_SECONDS = 60;

    /**
     * @param  RateLimiter  $limiter  Laravel's limiter, which asks a count that is not counted.
     * @param  RateLimitCounts  $counts  Counts a call, in one statement on the database.
     * @param  SettingsReader  $settings  The numbers.
     * @param  SecurityEvents  $events  Counts a call over a limit, and a refused credential.
     * @param  ClockInterface  $clock  The time now.
     * @param  AfterTransactions  $after  Writes each count outside any transaction.
     * @param  SinglePurposeLinkRepository  $links  The link a link's token was exchanged from.
     * @param  LoggerInterface  $log  Told of a security event about failures that could not be written.
     */
    public function __construct(
        private RateLimiter $limiter,
        private RateLimitCounts $counts,
        private SettingsReader $settings,
        private SecurityEvents $events,
        private ClockInterface $clock,
        private AfterTransactions $after,
        private SinglePurposeLinkRepository $links,
        private LoggerInterface $log,
    ) {}

    /**
     * Count one call of an operation against its class's limits, for the rate limit step. Its source's
     * failures come first: the call is counted as a failure at once, before anything else is asked, and
     * one past the class's failure number is taken back and refused, so calls sent side by side are held
     * at the number however many are in flight. A call that goes on carries that failure on the request
     * ({@see PendingFailure}) for the step to settle once it is answered ({@see settleFailure()}); a call
     * refused for any limit here has it taken back, and is counted as nothing.
     *
     * The failure is counted at once, not after a transaction, since the step comes before the layer opens one.
     *
     * @param  RateLimitClass  $class  The operation's class.
     * @param  Request  $request  The call.
     * @return RefusalResponse|Unlimited The refusal when the call is over a limit; otherwise Laravel's sign
     *                                   to go on, the call already counted.
     */
    public function limit(RateLimitClass $class, Request $request): RefusalResponse|Unlimited
    {
        $counts = $this->countsFor($class, $request);
        $pending = $this->holdFailure($class, $counts[0][0], $counts[0][1]);
        if ($pending instanceof RefusalResponse) {
            return $pending;
        }
        $refused = $class->countsWhatIsMade()
            ? $this->overAny($class, $counts, $class->value, null)
            : $this->countOrRefuse($class, $counts, $class->value, null);
        if ($refused !== null) {
            if ($pending !== null) {
                $this->takeBackFailure($pending->key);
            }

            return $refused;
        }
        $pending?->keepOn($request);

        return Limit::none();
    }

    /**
     * Count a call's failure before its operation runs, or refuse the call where that failure is past the
     * class's number, taking it back, with the seconds to the end of the minute, counted as a security
     * event over the class's limit. Nothing is counted for a class whose failures its operation counts.
     *
     * @param  RateLimitClass  $class  The class.
     * @param  CountedBy  $countedBy  What the source is counted by.
     * @param  string  $subject  The source.
     */
    private function holdFailure(RateLimitClass $class, CountedBy $countedBy, string $subject): PendingFailure|RefusalResponse|null
    {
        if ($class->countsFailuresInItsOperation()) {
            return null;
        }
        [$key, $endsAt] = $this->failureCount($class, $countedBy, $subject);
        $maximum = $this->settings->integer(RateLimitSettings::failuresPerMinute($class));
        $pending = new PendingFailure($class, $countedBy, $subject, $key, $endsAt, $this->addFailure($key), $maximum);
        if ($pending->count <= $maximum) {
            return $pending;
        }
        $this->takeBackFailure($pending->key);
        $this->after->run(function () use ($class, $countedBy, $subject, $endsAt): void {
            $this->events->countOverLimit($class, $countedBy, $subject, $endsAt);
        });

        return self::overLimitResponse($this->secondsTo($endsAt));
    }

    /**
     * Settle the failure counted for a call before it ran: kept for an answer that fails, and written as
     * one security event where it was the failure that reached the number; taken back for any other answer,
     * and for a call that ended with no answer. A security event that cannot be written is logged and
     * changes no answer.
     *
     * @param  PendingFailure  $pending  The failure counted for the call.
     * @param  bool  $failed  Whether the call's answer fails.
     */
    #[\Override]
    public function settleFailure(PendingFailure $pending, bool $failed): void
    {
        if (! $failed) {
            $this->takeBackFailure($pending->key);

            return;
        }
        if ($pending->count === $pending->maximum) {
            $this->writeReached($pending->class, $pending->countedBy, $pending->subject, $pending->endsAt);
        }
    }

    /**
     * Take back one failure from the minute it was counted in, in one step of the store, which moves no
     * minute's end, never below nothing ({@see RateLimitCounts::takeBack()}).
     *
     * @param  string  $key  The key of a source's failures in one minute.
     */
    private function takeBackFailure(string $key): void
    {
        $this->counts->takeBack($key);
    }

    /**
     * Count one failure in one step of the store, the minute's first making the count with nothing in it:
     * the store adds to a count in one locked step, and makes one only where there is none.
     *
     * @param  string  $key  The key of a source's failures in one minute.
     * @return int The failures counted in that minute, this one included.
     */
    private function addFailure(string $key): int
    {
        $table = $this->counts->table();
        if ($table !== null) {
            // One statement of the table: the minute's count made at one, or one more, in the row's own lock.
            $now = $this->clock->now()->getTimestamp();
            $counted = $table[0]->selectOne(
                'insert into '.$table[1].' ("key", "value", "expiration") values (?, ?, ?) on conflict ("key") do update set'
                .' "value" = case when '.$table[1].'."expiration" <= ? then excluded."value" else \'i:\' || ('.RateLimitCounts::storedCount($table[1]).' + 1) || \';\' end,'
                .' "expiration" = case when '.$table[1].'."expiration" <= ? then excluded."expiration" else '.$table[1].'."expiration" end returning "value"',
                [$table[2].$key, serialize(1), $now + 2 * self::WINDOW_SECONDS, $now, $now],
                false,
            );
            $value = is_object($counted) && isset($counted->value) && is_string($counted->value) ? unserialize($counted->value, ['allowed_classes' => false]) : null;

            return is_int($value) ? $value : throw new \LogicException('The limiter\'s store answered a count of failures that is not a whole number.');
        }
        $store = $this->counts->store();
        $count = $store->increment($key);
        if (! is_int($count)) {
            $store->add($key, 0, 2 * self::WINDOW_SECONDS);
            $count = $store->increment($key);
        }

        return (int) $count;
    }

    /**
     * The key a source's failures in a class are counted under in the minute of the clock now is in, and
     * when that minute ends. Each minute is a count of its own, so the end of a source's hold is the end of
     * that minute, the same for every call that asks it, and nothing counted or taken back moves it.
     *
     * @param  RateLimitClass  $class  The class.
     * @param  CountedBy  $countedBy  What the source is counted by.
     * @param  string  $subject  The source.
     * @return array{0: string, 1: CarbonImmutable}
     */
    private function failureCount(RateLimitClass $class, CountedBy $countedBy, string $subject): array
    {
        $minute = intdiv($this->clock->now()->getTimestamp(), self::WINDOW_SECONDS);

        return [$this->key(self::failures($class), $countedBy, $subject).':'.$minute, CarbonImmutable::createFromTimestampUTC(($minute + 1) * self::WINDOW_SECONDS)];
    }

    /**
     * The seconds from now to a moment, at least one.
     *
     * @param  CarbonImmutable  $moment  The moment.
     * @return int<1, max>
     */
    private function secondsTo(CarbonImmutable $moment): int
    {
        return max(1, $moment->getTimestamp() - $this->clock->now()->getTimestamp());
    }

    /**
     * Write that a source reached its class's failure limit; a failure to write it is logged as a warning
     * and changes nothing of the call's answer.
     *
     * @param  RateLimitClass  $class  The class.
     * @param  CountedBy  $countedBy  What the source is counted by.
     * @param  string  $subject  The source.
     * @param  CarbonImmutable  $endsAt  When the minute of its failures ends.
     */
    private function writeReached(RateLimitClass $class, CountedBy $countedBy, string $subject, CarbonImmutable $endsAt): void
    {
        try {
            $this->events->countFailureLimitReached($class, $countedBy, $subject, $endsAt);
        } catch (\Throwable $failure) {
            $this->log->warning('A failure limit reached could not be written as a security event', [
                'rateLimitClass' => $class->value,
                'countedBy' => $countedBy->value,
                'exception' => $failure,
            ]);
        }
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
            $this->counts->count($key, $window);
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
    public function checkMade(RateLimitClass $class, PublicId $personId): ?RefusalResponse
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
     * kept and refused as {@see Limit()} keeps and refuses its own, and each that is not by target first
     * asks the failures of its subject in the class, whatever name the count is kept under. A count kept under a name of its own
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
        $refused = $this->overFailures($class, $counts, $whenNotWritten) ?? $this->countOrRefuse($class, $counts, $limit, $whenNotWritten);

        return $refused ?? Limit::none();
    }

    /**
     * Count one failed call against its source in its class, by the source {@see source()} gives the call
     * and under the class's failure name, never by a target, outside any transaction. The failure whose
     * count reaches the class's number is written as one security event naming the class and the source,
     * once a minute, since a source at the number is refused before anything more of it is counted.
     *
     * @param  RateLimitClass  $class  The call's class.
     * @param  Request  $request  The call.
     */
    #[\Override]
    public function countFailure(RateLimitClass $class, Request $request): void
    {
        [$countedBy, $subject] = $this->source($class, $request);
        $this->hitFailure($class, $countedBy, $subject);
    }

    /**
     * Count one failure of a source in a class, outside any transaction, and write the security event of the
     * failure that reaches the number.
     *
     * @param  RateLimitClass  $class  The class.
     * @param  CountedBy  $countedBy  What the source is counted by.
     * @param  string  $subject  The source.
     */
    private function hitFailure(RateLimitClass $class, CountedBy $countedBy, string $subject): void
    {
        [$key, $endsAt] = $this->failureCount($class, $countedBy, $subject);
        $maximum = $this->settings->integer(RateLimitSettings::failuresPerMinute($class));
        $this->after->run(function () use ($class, $countedBy, $subject, $key, $endsAt, $maximum): void {
            if ($this->addFailure($key) === $maximum) {
                $this->writeReached($class, $countedBy, $subject, $endsAt);
            }
        });
    }

    /**
     * The refusal of the first count, not by target, whose subject is past the class's failure number,
     * with the seconds to the end of its failures' minute, counted as a security event over the class's
     * limit; null where none is, and for a class whose failures its operation counts. Nothing is counted.
     *
     * @param  RateLimitClass  $class  The class.
     * @param  list<array{0: CountedBy, 1: string, 2: int, 3?: string}>  $counts  The counts, as {@see limitCounts()} takes them.
     * @param  ?\Closure(\Throwable): void  $whenNotWritten  Told of a security event that could not be written; null to let it throw.
     */
    private function overFailures(RateLimitClass $class, array $counts, ?\Closure $whenNotWritten): ?RefusalResponse
    {
        if ($class->countsFailuresInItsOperation()) {
            return null;
        }
        foreach ($counts as [$countedBy, $subject]) {
            if ($countedBy === CountedBy::Target) {
                continue;
            }
            $refused = $this->pastFailures($class, $countedBy, $subject, $whenNotWritten);
            if ($refused !== null) {
                return $refused;
            }
        }

        return null;
    }

    /**
     * The refusal of a source past the class's failure number, counted as a security event over the
     * class's limit; null while it is not. Nothing is counted.
     *
     * @param  RateLimitClass  $class  The class.
     * @param  CountedBy  $countedBy  What the source is counted by.
     * @param  string  $subject  The source.
     * @param  ?\Closure(\Throwable): void  $whenNotWritten  Told of a security event that could not be written; null to let it throw.
     */
    private function pastFailures(RateLimitClass $class, CountedBy $countedBy, string $subject, ?\Closure $whenNotWritten): ?RefusalResponse
    {
        [$key, $endsAt] = $this->failureCount($class, $countedBy, $subject);
        $counted = $this->counts->store()->get($key);
        if (! is_numeric($counted) || (int) $counted < $this->settings->integer(RateLimitSettings::failuresPerMinute($class))) {
            return null;
        }
        $this->after->run(self::guarded(function () use ($class, $countedBy, $subject, $endsAt): void {
            $this->events->countOverLimit($class, $countedBy, $subject, $endsAt);
        }, $whenNotWritten));

        return self::overLimitResponse($this->secondsTo($endsAt));
    }

    /**
     * The name a class's failures are counted under, apart from its calls and from any count's own name.
     *
     * @param  RateLimitClass  $class  The class.
     */
    private static function failures(RateLimitClass $class): string
    {
        return $class->value.'Failures';
    }

    /**
     * Count one call against each of its counts, outside any transaction.
     *
     * @param  RateLimitClass  $class  The class, whose window the counts last.
     * @param  list<array{0: CountedBy, 1: string, 2: int, 3?: string}>  $counts  The counts, as {@see limitCounts()} takes them.
     * @param  string  $limit  The name the counts are kept under, where a count names none of its own.
     * @param  ?\Closure(\Throwable): void  $whenNotWritten  Told of a count that could not be written; null to let it throw.
     */
    private function countCalls(RateLimitClass $class, array $counts, string $limit, ?\Closure $whenNotWritten): void
    {
        $keys = array_map(fn (array $count): string => $this->key($count[3] ?? $limit, $count[0], $count[1]), $counts);
        $window = $class->windowSeconds();
        $this->after->run(self::guarded(function () use ($keys, $window): void {
            foreach ($keys as $key) {
                $this->counts->count($key, $window);
            }
        }, $whenNotWritten));
    }

    /**
     * Count one call against each of its counts, or refuse it at the first count already at its number,
     * counting nothing. Outside any transaction each count is counted and checked in one statement
     * ({@see RateLimitCounts::countUnder()}), and a refusal takes back the counts already made for the call;
     * inside one, the counts as they stand are asked now and the call is counted once the outermost
     * transaction ends ({@see AfterTransactions}), so a rollback takes no count with it.
     *
     * @param  RateLimitClass  $class  The class the limits belong to.
     * @param  list<array{0: CountedBy, 1: string, 2: int, 3?: string}>  $counts  The counts, as {@see limitCounts()} takes them.
     * @param  string  $limit  The name the counts are kept under, where a count names none of its own.
     * @param  ?\Closure(\Throwable): void  $whenNotWritten  Told of a count, or a security event, that could not be written; null to let it throw.
     */
    private function countOrRefuse(RateLimitClass $class, array $counts, string $limit, ?\Closure $whenNotWritten): ?RefusalResponse
    {
        if ($this->after->transactionOpen()) {
            $refused = $this->overAny($class, $counts, $limit, $whenNotWritten);
            if ($refused === null) {
                $this->countCalls($class, $counts, $limit, $whenNotWritten);
            }

            return $refused;
        }
        $counted = [];
        foreach ($counts as $count) {
            [$countedBy, $subject, $maximum] = $count;
            $key = $this->key($count[3] ?? $limit, $countedBy, $subject);
            try {
                $reached = $this->counts->countUnder($key, $maximum, $class->windowSeconds());
            } catch (\Throwable $failure) {
                if ($whenNotWritten === null) {
                    throw $failure;
                }
                $whenNotWritten($failure);

                continue;
            }
            if ($reached === null) {
                foreach ($counted as $made) {
                    $this->counts->takeBack($this->limiter->cleanRateLimiterKey($made));
                }

                return $this->refuseOver($class, $countedBy, $subject, $key, $whenNotWritten);
            }
            $counted[] = $key;
        }

        return null;
    }

    /**
     * The refusal of the first count over its limit, counted as a security event; null where none is.
     * Nothing is counted.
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
                return $this->refuseOver($class, $countedBy, $subject, $key, $whenNotWritten);
            }
        }

        return null;
    }

    /**
     * The refusal of a call whose count is at its number, with the seconds to the end of the count's
     * window, counted as a security event.
     *
     * @param  RateLimitClass  $class  The class the limits belong to.
     * @param  CountedBy  $countedBy  What the count is by.
     * @param  string  $subject  The count's subject.
     * @param  string  $key  The count's key.
     * @param  ?\Closure(\Throwable): void  $whenNotWritten  Told of a security event that could not be written; null to let it throw.
     */
    private function refuseOver(RateLimitClass $class, CountedBy $countedBy, string $subject, string $key, ?\Closure $whenNotWritten): RefusalResponse
    {
        [$endsAt, $wait] = $this->waitOf($key, $class->windowSeconds());
        $this->after->run(self::guarded(function () use ($class, $countedBy, $subject, $endsAt): void {
            $this->events->countOverLimit($class, $countedBy, $subject, $endsAt);
        }, $whenNotWritten));

        return self::overLimitResponse($wait);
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
     * Whether an address is past the class's failure number in the minute now is in, counting nothing and
     * writing no security event.
     *
     * @param  RateLimitClass  $class  The class.
     * @param  string  $callerAddress  The caller's address.
     */
    #[\Override]
    public function checkOverLimit(RateLimitClass $class, string $callerAddress): ?RefusalResponse
    {
        [$key, $endsAt] = $this->failureCount($class, CountedBy::Address, self::countedAs($callerAddress));
        $counted = $this->counts->store()->get($key);

        return is_numeric($counted) && (int) $counted >= $this->settings->integer(RateLimitSettings::failuresPerMinute($class))
            ? self::overLimitResponse($this->secondsTo($endsAt))
            : null;
    }

    /**
     * Write a refused credential as a security event against the caller's address, an IPv6 one by its /64,
     * and count it as a failure of the class against that address, the source of a call with no proven
     * caller: past the class's failure number the answer is `overLimit` with the seconds to the minute's
     * end, and below it one failure is counted.
     *
     * @param  RateLimitClass  $class  The class the route declares.
     * @param  string  $callerAddress  The caller's address.
     */
    #[\Override]
    public function countRefusedCredential(RateLimitClass $class, string $callerAddress): ?RefusalResponse
    {
        $subject = self::countedAs($callerAddress);
        $this->after->run(function () use ($subject): void {
            $this->events->countRefusal(SecurityEventType::BadCredential, $subject);
        });
        $refused = $this->pastFailures($class, CountedBy::Address, $subject, null);
        if ($refused !== null) {
            return $refused;
        }
        $this->hitFailure($class, CountedBy::Address, $subject);

        return null;
    }

    /**
     * Write a secret or a code an operation refused as a `badCredential` security event against the
     * caller's address, an IPv6 one by its /64, after any transaction, so it stands though the call rolls
     * back. It counts nothing: the rate limit step counts the operation's refusal as a failure of its class.
     *
     * @param  string  $callerAddress  The caller's address.
     */
    #[\Override]
    public function recordRefusedCredential(string $callerAddress): void
    {
        $subject = self::countedAs($callerAddress);
        $this->after->run(function () use ($subject): void {
            $this->events->countRefusal(SecurityEventType::BadCredential, $subject);
        });
    }

    /**
     * Count one failure of the class against the caller's address for a call nobody has proven yet, in the
     * minute now is in, after any transaction, writing no security event.
     *
     * @param  RateLimitClass  $class  The class.
     * @param  string  $callerAddress  The caller's address.
     */
    #[\Override]
    public function countUnproven(RateLimitClass $class, string $callerAddress): void
    {
        $key = $this->failureCount($class, CountedBy::Address, self::countedAs($callerAddress))[0];
        $this->after->run(function () use ($key): void {
            $this->addFailure($key);
        });
    }

    /**
     * Take back one failure of the class against the caller's address from the minute now is in, after any
     * transaction, never below nothing.
     *
     * @param  RateLimitClass  $class  The class.
     * @param  string  $callerAddress  The caller's address.
     */
    #[\Override]
    public function decrementUnproven(RateLimitClass $class, string $callerAddress): void
    {
        $key = $this->failureCount($class, CountedBy::Address, self::countedAs($callerAddress))[0];
        $this->after->run(function () use ($key): void {
            $this->takeBackFailure($key);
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
    public function countTarget(RateLimitClass $class, RateLimitTarget $target): ?RefusalResponse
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
            $link = $caller->credential === CredentialType::Link ? $this->links->findLinkId($caller->signInSessionId) : null;

            return [CountedBy::Token, ($link ?? $caller->signInSessionId)->value];
        }
        if ($caller->personId !== null && in_array(CountedBy::Person, $counted, true)) {
            return [CountedBy::Person, $caller->personId->value];
        }
        if ($caller->credential === CredentialType::IntegrationKey && $caller->integrationKeyId !== null
            && (in_array(CountedBy::Key, $counted, true) || AddressDetails::of($request)->vouchedBy !== AddressVoucher::FrontendKey)) {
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
        return self::countedAs(AddressDetails::of($request)->callerAddress());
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
        $timer = $this->counts->store()->get($this->limiter->cleanRateLimiterKey($key).':timer');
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
    private static function overLimitResponse(int $wait): RefusalResponse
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
     * @param  string  $limit  The class's value, a class's failure name, or the setting a count of its
     *                         own is kept under.
     * @param  CountedBy  $countedBy  What it counts.
     * @param  string  $subject  Its subject.
     */
    private function key(string $limit, CountedBy $countedBy, string $subject): string
    {
        return 'rateLimit:'.$limit.':'.$countedBy->value.':'.hash('sha256', $subject);
    }
}
