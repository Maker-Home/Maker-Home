<?php

declare(strict_types=1);

namespace App\Services\RateLimits;

use App\Contracts\RateLimits\RefusedPermissions;
use App\Enums\Catalogue\CountedBy;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\RateLimits\SecurityEventKind;
use App\Enums\WorkingTable;
use App\Services\Audit\WorkingStore;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\PublicIdGenerator;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Psr\Clock\ClockInterface;

/**
 * The security events (docs/design.md SEC-28): refusals counted as they happen, in the working table
 * `security_events`, and the one reader of what is being limited now (SEC-7).
 *
 * One row counts one subject's refusals of one kind in one window, so a flood of refusals is one row
 * that grows and not a row each. For a limit, the window is the wait the limiter gave, and a row whose
 * window has not ended is a source or target that is over its limit now; for any other kind it is the
 * hour. Each row has a random id of its own, made when the row is, which the queue names its item by.
 * Rows are purged by age. While the table's migration, or that of its id, is pending nothing is counted
 * or read, so a refusal still leaves as it should. The security events queue reads the rows whose count reached its kind's
 * number ({@see SecurityAlerts}).
 */
final readonly class SecurityEvents implements RefusedPermissions
{
    /** PostgreSQL's codes for a table, and a column, that does not exist: a migration still pending. */
    private const array PENDING = ['42P01', '42703'];

    /**
     * @param  WorkingStore  $store  Writes the working table.
     * @param  ClockInterface  $clock  The time now.
     * @param  CursorPager  $pager  Pages the list of hits.
     * @param  PublicIdGenerator  $ids  The id of a new row.
     */
    public function __construct(
        private WorkingStore $store,
        private ClockInterface $clock,
        private CursorPager $pager,
        private PublicIdGenerator $ids,
    ) {}

    /**
     * Count a caller over a limit.
     *
     * @param  RateLimitClass  $class  The class whose limit it is.
     * @param  CountedBy  $countedBy  What the limit counts.
     * @param  string  $subject  What is limited: an address, an id, or the words naming a target.
     * @param  \DateTimeInterface  $windowEndsAt  When the wait the limiter gave ends, stored as it is: every
     *                                            refusal in one wait names the same end, and so one row.
     */
    public function countOverLimit(RateLimitClass $class, CountedBy $countedBy, string $subject, \DateTimeInterface $windowEndsAt): void
    {
        $this->count(SecurityEventKind::OverLimit, $subject, $class, $countedBy, $this->now(), CarbonImmutable::instance($windowEndsAt)->utc());
    }

    /**
     * Count a refusal that is not a limit: a bad credential or a blocked address, within the hour.
     *
     * @param  SecurityEventKind  $kind  The refusal.
     * @param  string  $subject  Where it came from: the caller's address, as a limit counts it.
     *
     * @throws \InvalidArgumentException For a limit, which is counted with its class.
     */
    public function countRefusal(SecurityEventKind $kind, string $subject): void
    {
        if ($kind === SecurityEventKind::OverLimit) {
            throw new \InvalidArgumentException('A limit is counted with its class, by countOverLimit().');
        }
        $now = $this->now();
        $this->count($kind, $subject, null, null, $now, $now->startOfHour()->addHour());
    }

    /**
     * Count a caller refused an operation by the permission function, within the hour.
     *
     * @param  string  $caller  The caller as the log names it.
     */
    #[\Override]
    public function refusedPermission(string $caller): void
    {
        $this->countRefusal(SecurityEventKind::PermissionRefused, $caller);
    }

    /**
     * The rows of the kinds given last counted since a moment, that reached a count, in the order they
     * were made.
     *
     * @param  array<string, int>  $countAtLeast  The least count, by kind.
     * @param  \DateTimeInterface  $since  The earliest a row may have been last counted.
     * @return list<\stdClass> Each row with `id`, `public_id`, `kind`, `rate_limit_class`, `counted_by`, `subject`,
     *                         `count`, `first_at` and `last_at`.
     */
    public function pastCounts(array $countAtLeast, \DateTimeInterface $since): array
    {
        if ($countAtLeast === []) {
            return [];
        }
        try {
            $rows = $this->store->table(WorkingTable::SecurityEvents)
                ->select(['id', 'public_id', 'kind', 'rate_limit_class', 'counted_by', 'subject', 'count', 'first_at', 'last_at'])
                ->where('last_at', '>', self::stamp(CarbonImmutable::instance($since)->utc()))
                ->where(static function (Builder $query) use ($countAtLeast): void {
                    foreach ($countAtLeast as $kind => $least) {
                        $query->orWhere(static fn (Builder $one): Builder => $one->where('kind', $kind)->where('count', '>=', $least));
                    }
                })
                ->orderBy('id')->get();
        } catch (QueryException $exception) {
            if (! in_array($exception->getCode(), self::PENDING, true)) {
                throw $exception;
            }

            return [];
        }

        /** @var list<\stdClass> */
        return array_values($rows->all());
    }

    /**
     * The rows about some integration keys: those of the kinds given whose subject is a key's public id,
     * a space and what was counted, the newest first.
     *
     * @param  list<SecurityEventKind>  $kinds  The kinds, each counted about a key.
     * @param  list<string>  $keyIds  The keys' public ids.
     * @return list<\stdClass> Each row with `kind`, `subject` and `first_at`.
     */
    public function aboutKeys(array $kinds, array $keyIds): array
    {
        if ($kinds === [] || $keyIds === []) {
            return [];
        }
        try {
            $rows = $this->store->table(WorkingTable::SecurityEvents)
                ->select(['kind', 'subject', 'first_at'])
                ->whereIn('kind', array_map(static fn (SecurityEventKind $kind): string => $kind->value, $kinds))
                ->where(static function (Builder $query) use ($keyIds): void {
                    foreach ($keyIds as $keyId) {
                        $query->orWhere('subject', 'like', $keyId.' %');
                    }
                })
                ->orderByDesc('id')->get();
        } catch (QueryException $exception) {
            if (! in_array($exception->getCode(), self::PENDING, true)) {
                throw $exception;
            }

            return [];
        }

        /** @var list<\stdClass> */
        return array_values($rows->all());
    }

    /**
     * The sources and targets over a limit now, the most recently limited first.
     *
     * @param  ?string  $rateLimitClass  Only this class's, when given; a name that is no class matches none.
     * @param  PageRequest  $page  The page asked for.
     * @return Page<\stdClass>|Refusal Each row with `rate_limit_class`, `counted_by`, `subject`, `first_at`
     *                                 and `window_ends_at`; a refusal with code `malformed` for a cursor this list did not give.
     */
    public function hits(?string $rateLimitClass, PageRequest $page): Page|Refusal
    {
        $query = $this->store->table(WorkingTable::SecurityEvents)
            ->select(['id', 'rate_limit_class', 'counted_by', 'subject', 'first_at', 'window_ends_at'])
            ->where('kind', SecurityEventKind::OverLimit->value)
            ->where('window_ends_at', '>', self::stamp($this->now()))
            ->when($rateLimitClass !== null, static fn (Builder $query): Builder => $query->where('rate_limit_class', $rateLimitClass))
            ->orderByDesc('id');

        /** @var Page<\stdClass>|Refusal */
        return $this->pager->page($query, $page);
    }

    /**
     * Remove the rows last counted before a number of days ago.
     *
     * @param  int  $keepDays  How many days a row is kept after it was last counted.
     * @return int How many rows went.
     *
     * @throws \InvalidArgumentException When the days are fewer than one.
     */
    public function purge(int $keepDays): int
    {
        if ($keepDays < 1) {
            throw new \InvalidArgumentException('Security events are kept for a day at least.');
        }
        $before = self::stamp($this->now()->subDays($keepDays));

        return $this->store->write(WorkingTable::SecurityEvents, static fn (Builder $table): int => $table->where('last_at', '<', $before)->delete());
    }

    /**
     * Add one to the row of a window, making it when it is the window's first.
     *
     * @param  SecurityEventKind  $kind  The refusal.
     * @param  string  $subject  What it is counted against.
     * @param  ?RateLimitClass  $class  The limit's class, for a limit.
     * @param  ?CountedBy  $countedBy  What the limit counts, for a limit.
     * @param  CarbonImmutable  $now  The time of the refusal.
     * @param  CarbonImmutable  $windowEndsAt  When the window ends.
     *
     * @throws QueryException When the write fails for any reason but a pending migration.
     */
    private function count(SecurityEventKind $kind, string $subject, ?RateLimitClass $class, ?CountedBy $countedBy, CarbonImmutable $now, CarbonImmutable $windowEndsAt): void
    {
        try {
            $this->store->statement(
                WorkingTable::SecurityEvents,
                'INSERT INTO security_events (public_id, kind, rate_limit_class, counted_by, subject, count, first_at, last_at, window_ends_at) '
                .'VALUES (?, ?, ?, ?, ?, 1, ?, ?, ?) '
                .'ON CONFLICT (kind, rate_limit_class, counted_by, subject, window_ends_at) '
                .'DO UPDATE SET count = security_events.count + 1, last_at = EXCLUDED.last_at',
                [$this->ids->next()->value, $kind->value, $class?->value, $countedBy?->value, $subject, self::stamp($now), self::stamp($now), self::stamp($windowEndsAt)],
            );
        } catch (QueryException $exception) {
            if (! in_array($exception->getCode(), self::PENDING, true)) {
                throw $exception;
            }
        }
    }

    /**
     * A moment as the database is given it: with its microseconds and its offset, so the session's own
     * time zone cannot change it.
     *
     * @param  CarbonImmutable  $moment  The moment.
     */
    private static function stamp(CarbonImmutable $moment): string
    {
        return $moment->format('Y-m-d H:i:s.uP');
    }

    /**
     * The time now.
     */
    private function now(): CarbonImmutable
    {
        return CarbonImmutable::instance($this->clock->now())->utc();
    }
}
