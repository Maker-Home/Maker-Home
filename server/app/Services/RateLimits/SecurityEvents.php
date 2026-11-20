<?php

declare(strict_types=1);

namespace App\Services\RateLimits;

use App\Contracts\RateLimits\RefusedPermissions;
use App\Enums\Catalogue\CountedBy;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\RateLimits\SecurityEventType;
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
 * One row counts one subject's refusals of one type in one window, so a flood of refusals is one row
 * that grows and not a row each. For a limit, the window is the wait the limiter gave, and a row whose
 * window has not ended is a source or target that is over its limit now; for any other type it is the
 * hour. Each row has a random id of its own, made when the row is, which the queue names its item by.
 * Rows are purged by age. While the table's migration, or that of its id, is pending nothing is counted
 * or read, so a refusal still leaves as it should. The security events queue reads the rows whose count reached its type's
 * number ({@see SecurityAlerts}).
 */
final readonly class SecurityEvents implements RefusedPermissions
{
    /** PostgreSQL's codes for a table, and a column, that does not exist: a migration still pending. */
    private const array PENDING = ['42P01', '42703'];

    /** The types whose subject is a key's id and an address, which are an item about the key. */
    private const array KEY_TYPES = [SecurityEventType::KeyNewAddress->value, SecurityEventType::KeyUnusualVolume->value];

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
        $this->count(SecurityEventType::OverLimit, $subject, $class, $countedBy, $this->now(), CarbonImmutable::instance($windowEndsAt)->utc());
    }

    /**
     * Count a source reaching its class's failure limit: the class, what the source is counted by and its
     * subject, in the row's own columns, as a limit's row.
     *
     * @param  RateLimitClass  $class  The class whose failure limit it is.
     * @param  CountedBy  $countedBy  What the source is counted by.
     * @param  string  $subject  The source: an address, or an id.
     * @param  \DateTimeInterface  $windowEndsAt  When the minute of its failures ends.
     */
    public function countFailureLimitReached(RateLimitClass $class, CountedBy $countedBy, string $subject, \DateTimeInterface $windowEndsAt): void
    {
        $this->count(SecurityEventType::FailureLimitReached, $subject, $class, $countedBy, $this->now(), CarbonImmutable::instance($windowEndsAt)->utc());
    }

    /**
     * Write that a public checkout was refused because its challenge could not be checked: at most once a
     * minute, in the row of the minute it falls in, against the challenge's form; a second refusal in the
     * same minute writes nothing.
     *
     * @param  string  $form  The form the challenge was asked on.
     */
    public function challengeNotChecked(string $form): void
    {
        $now = $this->now();
        $endsAt = $now->startOfMinute()->addMinute();
        try {
            $this->store->statement(
                WorkingTable::SecurityEvents,
                'INSERT INTO security_events (public_id, type, rate_limit_class, counted_by, subject, count, first_at, last_at, window_ends_at) '
                .'VALUES (?, ?, NULL, NULL, ?, 1, ?, ?, ?) '
                .'ON CONFLICT (type, rate_limit_class, counted_by, subject, window_ends_at) DO NOTHING',
                [$this->ids->next()->value, SecurityEventType::ChallengeNotChecked->value, $form, self::stamp($now), self::stamp($now), self::stamp($endsAt)],
            );
        } catch (QueryException $exception) {
            if (! in_array($exception->getCode(), self::PENDING, true)) {
                throw $exception;
            }
        }
    }

    /**
     * Count a refusal that is not a limit: a bad credential or a blocked address, within the hour.
     *
     * @param  SecurityEventType  $type  The refusal.
     * @param  string  $subject  Where it came from: the caller's address, as a limit counts it.
     *
     * @throws \InvalidArgumentException For a limit, which is counted with its class.
     */
    public function countRefusal(SecurityEventType $type, string $subject): void
    {
        if ($type === SecurityEventType::OverLimit || $type === SecurityEventType::FailureLimitReached || $type === SecurityEventType::ChallengeNotChecked) {
            throw new \InvalidArgumentException('A limit is counted with its class, by countOverLimit() or countFailureLimitReached(), and a challenge not checked by challengeNotChecked().');
        }
        $now = $this->now();
        $this->count($type, $subject, null, null, $now, $now->startOfHour()->addHour());
    }

    /**
     * Forget what was counted of one type against one subject, in every window: what a fact that is no
     * longer true was counted as, so that it is counted again when it is next true.
     *
     * @param  SecurityEventType  $type  The type, never a limit's.
     * @param  string  $subject  What it was counted against.
     *
     * @throws \InvalidArgumentException For a limit, whose counts are its own.
     */
    public function forget(SecurityEventType $type, string $subject): void
    {
        if ($type === SecurityEventType::OverLimit) {
            throw new \InvalidArgumentException('A limit\'s counts are never forgotten before their age.');
        }
        $this->store->write(WorkingTable::SecurityEvents, static fn (Builder $table): int => $table->where('type', $type->value)
            ->whereNull('rate_limit_class')->whereNull('counted_by')->where('subject', $subject)->delete());
    }

    /**
     * Count a caller refused an operation by the permission function, within the hour.
     *
     * @param  string  $caller  The caller as the log names it.
     */
    #[\Override]
    public function refusedPermission(string $caller): void
    {
        $this->countRefusal(SecurityEventType::PermissionRefused, $caller);
    }

    /**
     * The folds of the counts that reached their type's number, worked out in the database so a read is one
     * row a subject however many windows its counts fill (SEC-28): the counts of one type, class, what is
     * counted and subject, read back from the start of the step of `$span` seconds before the one their
     * newest count is in, and of those the spell since the last quiet gap longer than `$span`. A fold is
     * named by the stored id of that spell's first count and held since its first moment; its count is
     * the spell's counts added up. Because the reach is taken from a fold's own newest count, a fold that
     * stopped counting keeps its id and its first moment as the reach steps on; one still counting is
     * read from a new start once a step, and so is a new fold then.
     *
     * @param  array<string, int>  $countAtLeast  The least count, by type; the types about a key are left out.
     * @param  int  $span  The seconds of a step and of a quiet gap, from 1.
     * @param  \DateTimeInterface  $readFrom  The earliest a count may have been last counted to be read.
     * @param  ?string  $publicId  Only the fold of the counts of the one count this id names; null for every fold.
     * @return list<\stdClass> Each fold with `public_id`, `type`, `rate_limit_class`, `counted_by`, `subject`,
     *                         `total`, `since` and `last_at`, in the order of their first count.
     *
     * @throws \InvalidArgumentException When the span is under a second.
     */
    public function folds(array $countAtLeast, int $span, \DateTimeInterface $readFrom, ?string $publicId = null): array
    {
        if ($span < 1) {
            throw new \InvalidArgumentException('A step is a second at least.');
        }
        $types = array_filter($countAtLeast, static fn (string $type): bool => ! in_array($type, self::KEY_TYPES, true), ARRAY_FILTER_USE_KEY);
        if ($types === []) {
            return [];
        }
        $reached = implode(' OR ', array_fill(0, count($types), '(type = ? AND count >= ?)'));
        $bindings = [self::stamp(CarbonImmutable::instance($readFrom)->utc())];
        foreach ($types as $type => $least) {
            array_push($bindings, $type, $least);
        }
        $one = '';
        if ($publicId !== null) {
            $one = ' AND EXISTS (SELECT 1 FROM security_events one WHERE one.public_id = ? AND one.type = security_events.type'
                .' AND one.rate_limit_class IS NOT DISTINCT FROM security_events.rate_limit_class'
                .' AND one.counted_by IS NOT DISTINCT FROM security_events.counted_by AND one.subject = security_events.subject)';
            $bindings[] = $publicId;
        }
        array_push($bindings, $span, $span, $span, $span);
        $group = 'type, rate_limit_class, counted_by, subject';
        $sql = 'WITH counted AS ('
            ."SELECT id, public_id, type, rate_limit_class, counted_by, subject, count, first_at, last_at, MAX(last_at) OVER (PARTITION BY {$group}) AS group_last "
            ."FROM security_events WHERE last_at > ? AND ({$reached}){$one}"
            .'), reached AS ('
            ."SELECT *, MAX(last_at) OVER (PARTITION BY {$group} ORDER BY id ROWS BETWEEN UNBOUNDED PRECEDING AND 1 PRECEDING) AS before_last FROM counted "
            .'WHERE last_at > to_timestamp(floor(extract(epoch FROM group_last) / ?) * ? - ?)'
            .'), spells AS ('
            ."SELECT *, SUM(CASE WHEN before_last IS NULL OR extract(epoch FROM first_at - before_last) > ? THEN 1 ELSE 0 END) OVER (PARTITION BY {$group} ORDER BY id) AS spell FROM reached"
            .'), folded AS ('
            ."SELECT DISTINCT ON ({$group}) {$group}, "
            .'FIRST_VALUE(id) OVER whole AS first_id, FIRST_VALUE(public_id) OVER whole AS public_id, FIRST_VALUE(first_at) OVER whole AS since, '
            .'MAX(last_at) OVER whole AS last_at, SUM(count) OVER whole AS total FROM spells '
            ."WINDOW whole AS (PARTITION BY {$group}, spell ORDER BY id ROWS BETWEEN UNBOUNDED PRECEDING AND UNBOUNDED FOLLOWING) "
            ."ORDER BY {$group}, spell DESC"
            .') SELECT public_id, type, rate_limit_class, counted_by, subject, total, since, last_at FROM folded ORDER BY first_id';

        return $this->select($sql, $bindings);
    }

    /**
     * The keys of the counts about a key that reached their type's number and were last counted since a
     * moment, each once, with the first moment of its newest such count (SEC-28).
     *
     * @param  array<string, int>  $countAtLeast  The least count, by type; only the types about a key are read.
     * @param  \DateTimeInterface  $since  The earliest a count may have been last counted.
     * @param  ?string  $keyId  Only this key's; null for every key.
     * @return list<\stdClass> Each with `key_id` and `since`, in the order of the key's id.
     */
    public function keyCounts(array $countAtLeast, \DateTimeInterface $since, ?string $keyId = null): array
    {
        $types = array_filter($countAtLeast, static fn (string $type): bool => in_array($type, self::KEY_TYPES, true), ARRAY_FILTER_USE_KEY);
        if ($types === []) {
            return [];
        }
        $bindings = [self::stamp(CarbonImmutable::instance($since)->utc())];
        foreach ($types as $type => $least) {
            array_push($bindings, $type, $least);
        }
        $one = '';
        if ($keyId !== null) {
            $one = " AND split_part(subject, ' ', 1) = ?";
            $bindings[] = $keyId;
        }

        return $this->select(
            "SELECT split_part(subject, ' ', 1) AS key_id, MAX(first_at) AS since FROM security_events "
            .'WHERE last_at > ? AND ('.implode(' OR ', array_fill(0, count($types), '(type = ? AND count >= ?)'))."){$one} "
            ."GROUP BY split_part(subject, ' ', 1) ORDER BY 1",
            $bindings,
        );
    }

    /**
     * The newest rows about some integration keys: those of the types given whose subject is a key's
     * public id, a space and what was counted, at most some for each key, the newest first. Each key is
     * read by itself, through the index on the first part of the subject and the row's id, newest first,
     * and the read stops at its most, so a key counted from many addresses costs no more than its most
     * rows of those types, however many it has. Until the index is built each key's rows are read more
     * slowly, and the answer is the same.
     *
     * @param  list<SecurityEventType>  $types  The types, each counted about a key.
     * @param  list<string>  $keyIds  The keys' public ids.
     * @param  int  $most  The most rows given for one key, from 1.
     * @return list<\stdClass> Each row with `type`, `subject` and `first_at`.
     *
     * @throws \InvalidArgumentException When the most is under one.
     */
    public function aboutKeys(array $types, array $keyIds, int $most): array
    {
        if ($most < 1) {
            throw new \InvalidArgumentException('At least one row is given for a key.');
        }
        if ($types === [] || $keyIds === []) {
            return [];
        }
        $typeValues = array_map(static fn (SecurityEventType $type): string => $type->value, $types);
        $keyIds = array_values(array_unique($keyIds));
        $sql = 'SELECT newest.type, newest.subject, newest.first_at FROM (VALUES '.implode(', ', array_fill(0, count($keyIds), '(?::text)')).') AS keys (key_id) '
            .'CROSS JOIN LATERAL (SELECT id, type, subject, first_at FROM security_events '
            ."WHERE split_part(subject, ' ', 1) = keys.key_id AND type IN (".implode(', ', array_fill(0, count($typeValues), '?')).') '
            .'ORDER BY id DESC LIMIT ?) AS newest ORDER BY newest.id DESC';

        return $this->select($sql, [...$keyIds, ...$typeValues, $most]);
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
            ->where('type', SecurityEventType::OverLimit->value)
            ->where('window_ends_at', '>', self::stamp($this->now()))
            ->when($rateLimitClass !== null, static fn (Builder $query): Builder => $query->where('rate_limit_class', $rateLimitClass))
            ->orderByDesc('id');

        /** @var Page<\stdClass>|Refusal */
        return $this->pager->page($query, $page);
    }

    /**
     * What was counted in a span, for each type and rate limit class: the refusals of the rows whose last
     * count fell in it, added up, and how many rows those are. A row is one subject's window, so the rows
     * are the sources; no subject is read. The most refusals first. While the table's migration is
     * pending, none.
     *
     * @param  \DateTimeInterface  $from  From this moment.
     * @param  \DateTimeInterface  $to  To this one, itself counted.
     * @param  int  $most  The most rows given.
     * @return list<\stdClass> Each with `type`, `rate_limit_class` (null for a type that is not a limit's),
     *                         `refusals` and `sources`.
     */
    public function countedBetween(\DateTimeInterface $from, \DateTimeInterface $to, int $most): array
    {
        return $this->select(
            'SELECT type, rate_limit_class, sum(count) AS refusals, count(*) AS sources FROM security_events '
            .'WHERE last_at >= ? AND last_at <= ? GROUP BY type, rate_limit_class '
            .'ORDER BY refusals DESC, type, rate_limit_class NULLS FIRST LIMIT ?',
            [self::stamp(CarbonImmutable::instance($from)->utc()), self::stamp(CarbonImmutable::instance($to)->utc()), $most],
        );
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
     * @param  SecurityEventType  $type  The refusal.
     * @param  string  $subject  What it is counted against.
     * @param  ?RateLimitClass  $class  The limit's class, for a limit.
     * @param  ?CountedBy  $countedBy  What the limit counts, for a limit.
     * @param  CarbonImmutable  $now  The time of the refusal.
     * @param  CarbonImmutable  $windowEndsAt  When the window ends.
     *
     * @throws QueryException When the write fails for any reason but a pending migration.
     */
    private function count(SecurityEventType $type, string $subject, ?RateLimitClass $class, ?CountedBy $countedBy, CarbonImmutable $now, CarbonImmutable $windowEndsAt): void
    {
        try {
            $this->store->statement(
                WorkingTable::SecurityEvents,
                'INSERT INTO security_events (public_id, type, rate_limit_class, counted_by, subject, count, first_at, last_at, window_ends_at) '
                .'VALUES (?, ?, ?, ?, ?, 1, ?, ?, ?) '
                .'ON CONFLICT (type, rate_limit_class, counted_by, subject, window_ends_at) '
                .'DO UPDATE SET count = security_events.count + 1, last_at = EXCLUDED.last_at',
                [$this->ids->next()->value, $type->value, $class?->value, $countedBy?->value, $subject, self::stamp($now), self::stamp($now), self::stamp($windowEndsAt)],
            );
        } catch (QueryException $exception) {
            if (! in_array($exception->getCode(), self::PENDING, true)) {
                throw $exception;
            }
        }
    }

    /**
     * Read rows of the table; while its migration is pending, none.
     *
     * @param  string  $sql  The statement, with its values bound.
     * @param  list<string|int>  $bindings  The values.
     * @return list<\stdClass>
     *
     * @throws QueryException When the read fails for any reason but a pending migration.
     */
    private function select(string $sql, array $bindings): array
    {
        try {
            /** @var list<\stdClass> */
            return array_values($this->store->table(WorkingTable::SecurityEvents)->getConnection()->select($sql, $bindings));
        } catch (QueryException $exception) {
            if (! in_array($exception->getCode(), self::PENDING, true)) {
                throw $exception;
            }

            return [];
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
