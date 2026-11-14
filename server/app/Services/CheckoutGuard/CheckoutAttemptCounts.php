<?php

declare(strict_types=1);

namespace App\Services\CheckoutGuard;

use App\Enums\WorkingTable;
use App\Services\Audit\WorkingStore;
use App\Services\RateLimits\AfterTransactions;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\CheckoutGuard\CountedSource;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;

/**
 * The counts of checkout outcomes the guard judges by (docs/design.md SEC-12), in the working table
 * `checkout_attempt_counts`: for each source and each minute, how many checkouts ended and how many of
 * them were declined.
 *
 * A count is a fact of a call that was made, so it is written outside any transaction, and the write
 * throws inside one (codingStandards, Answers, failures and guards): the guard hands its writes to
 * {@see AfterTransactions}. Reads are of the counts as they stand. While the
 * table's migration is pending nothing is written and a read answers that it cannot tell, which the
 * guard takes as paused.
 */
final readonly class CheckoutAttemptCounts
{
    /** PostgreSQL's codes for a table, and a column, that does not exist: a migration still pending. */
    private const array PENDING = ['42P01', '42703'];

    /** How a moment is given to the database: with its microseconds and its offset. */
    private const string MOMENT_FORMAT = 'Y-m-d H:i:s.uP';

    /**
     * @param  WorkingStore  $store  Writes the working table.
     * @param  ConnectionInterface  $database  Whose transaction a write refuses.
     * @param  CursorPager  $pager  Pages the sources over a number.
     */
    public function __construct(
        private WorkingStore $store,
        private ConnectionInterface $database,
        private CursorPager $pager,
    ) {}

    /**
     * Count one checkout's outcome against each of its sources, in the minute it ended.
     *
     * @param  list<CountedSource>  $sources  What it is counted by.
     * @param  bool  $paid  Whether it was paid; false counts a decline as well.
     * @param  CarbonImmutable  $at  When it ended.
     *
     * @throws \LogicException When a transaction is open, where the count would roll back with it.
     * @throws QueryException When the write fails for any reason but a pending migration.
     */
    public function note(array $sources, bool $paid, CarbonImmutable $at): void
    {
        if ($this->database->transactionLevel() > 0) {
            throw new \LogicException('A checkout outcome is counted outside any transaction, so the count stands whatever becomes of the call.');
        }
        $minute = self::stamp($at->utc()->startOfMinute());
        $moment = self::stamp($at->utc());
        $declined = $paid ? 0 : 1;
        foreach ($sources as $source) {
            $this->read(fn (): int => $this->store->statement(
                WorkingTable::CheckoutAttemptCounts,
                'INSERT INTO checkout_attempt_counts (source_kind, source_key, minute_start, attempts, declines, first_at, last_at) '
                .'VALUES (?, ?, ?, 1, ?, ?, ?) '
                .'ON CONFLICT (source_kind, source_key, minute_start) '
                .'DO UPDATE SET attempts = checkout_attempt_counts.attempts + 1, declines = checkout_attempt_counts.declines + EXCLUDED.declines, '
                .'last_at = GREATEST(checkout_attempt_counts.last_at, EXCLUDED.last_at)',
                [$source->kind->value, $source->key, $minute, $declined, $moment, $moment],
            ));
        }
    }

    /**
     * The declines of each of some sources counted in the minutes from one on.
     *
     * @param  list<CountedSource>  $sources  The sources.
     * @param  CarbonImmutable  $since  The first minute counted.
     * @return list<int>|null Each source's declines, in the order given; null while the table cannot be read.
     *
     * @throws QueryException When the read fails for any reason but a pending migration.
     */
    public function declinesOf(array $sources, CarbonImmutable $since): ?array
    {
        if ($sources === []) {
            return [];
        }
        $totals = $this->read(function () use ($sources, $since): array {
            $query = $this->counted($since)->select(['source_kind', 'source_key'])->selectRaw('SUM(declines) AS declines')
                ->where(static function (Builder $query) use ($sources): void {
                    foreach ($sources as $source) {
                        $query->orWhere(static fn (Builder $one): Builder => $one->where('source_kind', $source->kind->value)->where('source_key', $source->key));
                    }
                })
                ->groupBy(['source_kind', 'source_key']);
            $totals = [];
            foreach ($query->get() as $row) {
                $totals[$row->source_kind."\n".$row->source_key] = (int) $row->declines;
            }

            return $totals;
        });
        if ($totals === null) {
            return null;
        }

        return array_map(static fn (CountedSource $source): int => $totals[$source->kind->value."\n".$source->key] ?? 0, $sources);
    }

    /**
     * Whether any one source has at least some declines counted in the minutes from one on.
     *
     * @param  int  $declines  The number.
     * @param  CarbonImmutable  $since  The first minute counted.
     * @return ?bool Null while the table cannot be read.
     *
     * @throws QueryException When the read fails for any reason but a pending migration.
     */
    public function anyReached(int $declines, CarbonImmutable $since): ?bool
    {
        return $this->read(fn (): bool => $this->counted($since)->select('source_kind')
            ->groupBy(['source_kind', 'source_key'])->havingRaw('SUM(declines) >= ?', [$declines])->exists());
    }

    /**
     * One page of the sources with at least some declines counted in the minutes from one on, the one
     * declined last first.
     *
     * @param  int  $declines  The number.
     * @param  CarbonImmutable  $since  The first minute counted.
     * @param  PageRequest  $page  The page asked for.
     * @return Page<\stdClass>|Refusal Each row with `source_kind`, `source_key`, `attempts`, `declines`,
     *                                 `first_at` and `last_at`. A refusal with code `malformed` for a
     *                                 cursor this list did not give. While the table cannot be read, no rows.
     *
     * @throws QueryException When the read fails for any reason but a pending migration.
     */
    public function reached(int $declines, CarbonImmutable $since, PageRequest $page): Page|Refusal
    {
        $grouped = $this->counted($since)->select(['source_kind', 'source_key'])
            ->selectRaw('SUM(attempts) AS attempts, SUM(declines) AS declines, MIN(first_at) AS first_at, MAX(last_at) AS last_at')
            ->groupBy(['source_kind', 'source_key'])->havingRaw('SUM(declines) >= ?', [$declines]);
        $query = $this->store->table(WorkingTable::CheckoutAttemptCounts)->newQuery()->fromSub($grouped, 'sources')
            ->orderByDesc('last_at')->orderByDesc('source_kind')->orderByDesc('source_key');

        /** @var Page<\stdClass>|Refusal|null $answer */
        $answer = $this->read(fn (): Page|Refusal => $this->pager->page($query, $page));

        return $answer ?? new Page([], null);
    }

    /**
     * Remove the minutes before a moment.
     *
     * @param  CarbonImmutable  $before  The first moment kept.
     * @return int How many rows went.
     */
    public function purge(CarbonImmutable $before): int
    {
        $stamp = self::stamp($before->utc());

        return $this->read(fn (): int => $this->store->write(WorkingTable::CheckoutAttemptCounts, static fn (Builder $table): int => $table->where('minute_start', '<', $stamp)->delete())) ?? 0;
    }

    /**
     * The rows of the minutes from one on.
     *
     * @param  CarbonImmutable  $since  The first minute counted.
     */
    private function counted(CarbonImmutable $since): Builder
    {
        return $this->store->table(WorkingTable::CheckoutAttemptCounts)->where('minute_start', '>=', self::stamp($since->utc()->startOfMinute()));
    }

    /**
     * Run a read or a write; while the table's migration is pending, nothing.
     *
     * @template TResult
     *
     * @param  \Closure(): TResult  $read  The read.
     * @return TResult|null Null while the table cannot be read.
     *
     * @throws QueryException When the read fails for any reason but a pending migration.
     */
    private function read(\Closure $read): mixed
    {
        try {
            return $read();
        } catch (QueryException $exception) {
            if (! in_array($exception->getCode(), self::PENDING, true)) {
                throw $exception;
            }

            return null;
        }
    }

    /**
     * A moment as the database is given it.
     *
     * @param  CarbonImmutable  $moment  The moment.
     */
    private static function stamp(CarbonImmutable $moment): string
    {
        return $moment->format(self::MOMENT_FORMAT);
    }
}
