<?php

declare(strict_types=1);

namespace App\Services\CheckoutGuard;

use App\Enums\CheckoutGuard\CheckoutGuardClaimType;
use App\Enums\CheckoutGuard\CheckoutGuardSource;
use App\Enums\WorkingTable;
use App\Services\Audit\WorkingStore;
use App\Services\RateLimits\AfterTransactions;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\CheckoutGuard\CountedSource;
use App\Support\CheckoutGuard\SourceTotals;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;

/**
 * The counts and the claims the checkout guard judges by (docs/design.md SEC-12), in two working tables.
 *
 * `checkout_attempt_counts` holds, for each source and each minute, how many checkouts the guard let
 * start, how many outcomes were noted and how many of them were declines. `checkout_guard_claims` holds
 * claims, each inserted once: that an attempt's outcome was counted, so an outcome noted again for the
 * same attempt is counted once, and that a change was alerted or logged in a window, so it is told once
 * however many calls see it together. An outcome's claim and its counts are written in one transaction of
 * their own, so neither stands without the other.
 *
 * A count or a claim is a fact of a call that was made, so it is written outside any transaction of the
 * caller's, and the write throws inside one (codingStandards, Answers, failures and guards): the guard
 * hands its writes to {@see AfterTransactions}. Reads are of the counts as they stand. While a table's
 * migration is pending nothing is written and a read answers that it cannot tell, which the guard takes
 * as refused.
 */
final readonly class CheckoutAttemptCounts
{
    /** PostgreSQL's codes for a table, and a column, that does not exist: a migration still pending. */
    private const array PENDING = ['42P01', '42703'];

    /** How a moment is given to the database: with its microseconds and its offset. */
    private const string MOMENT_FORMAT = 'Y-m-d H:i:s.uP';

    /**
     * @param  WorkingStore  $store  Writes the working tables.
     * @param  ConnectionResolverInterface  $connections  Whose transaction a write refuses, and the transaction of an outcome. Its default connection is asked at each call.
     * @param  CursorPager  $pager  Pages the sources over a number.
     */
    public function __construct(
        private WorkingStore $store,
        private ConnectionResolverInterface $connections,
        private CursorPager $pager,
    ) {}

    /**
     * Count one checkout the guard let start against each of its sources, in the minute it started.
     *
     * @param  list<CountedSource>  $sources  What it is counted by.
     * @param  CarbonImmutable  $at  When it started.
     *
     * @throws \LogicException When a transaction is open, where the count would roll back with it.
     * @throws QueryException When the write fails for any reason but a pending migration.
     */
    public function noteStart(array $sources, CarbonImmutable $at): void
    {
        $this->outsideTransactions();
        $minute = self::stamp($at->utc()->startOfMinute());
        $moment = self::stamp($at->utc());
        foreach ($sources as $source) {
            $this->read(fn (): int => $this->store->statement(
                WorkingTable::CheckoutAttemptCounts,
                'INSERT INTO checkout_attempt_counts (source_type, source_key, minute_start, starts, attempts, declines, first_at, last_at) '
                .'VALUES (?, ?, ?, 1, 0, 0, ?, ?) '
                .'ON CONFLICT (source_type, source_key, minute_start) '
                .'DO UPDATE SET starts = checkout_attempt_counts.starts + 1, '
                .'last_at = GREATEST(checkout_attempt_counts.last_at, EXCLUDED.last_at)',
                [$source->type->value, $source->key, $minute, $moment, $moment],
            ));
        }
    }

    /**
     * Count one checkout's outcome against each of its sources, in the minute it ended, once for the
     * attempt: the claim of the attempt's id and the counts are written together, in a transaction of
     * their own, and an outcome whose claim was already taken counts nothing.
     *
     * @param  string  $attemptId  The public id that names the attempt once: its charge's, or the
     *                             checkout's own where nothing is charged.
     * @param  list<CountedSource>  $sources  What it is counted by.
     * @param  bool  $paid  Whether it was paid; false counts a decline as well.
     * @param  CarbonImmutable  $at  When it ended.
     * @return ?bool True when it was counted now; false when the attempt's outcome was counted before;
     *               null while a table's migration is pending, when nothing is counted.
     *
     * @throws \LogicException When a transaction is open, where the count would roll back with it.
     * @throws QueryException When the write fails for any reason but a pending migration.
     */
    public function noteOutcome(string $attemptId, array $sources, bool $paid, CarbonImmutable $at): ?bool
    {
        $this->outsideTransactions();
        $minute = self::stamp($at->utc()->startOfMinute());
        $moment = self::stamp($at->utc());
        $declined = $paid ? 0 : 1;

        return $this->read(fn (): bool => $this->connections->connection()->transaction(function () use ($attemptId, $sources, $minute, $moment, $declined): bool {
            if (! $this->take(CheckoutGuardClaimType::Outcome, $attemptId, $moment)) {
                return false;
            }
            foreach ($sources as $source) {
                $this->store->statement(
                    WorkingTable::CheckoutAttemptCounts,
                    'INSERT INTO checkout_attempt_counts (source_type, source_key, minute_start, attempts, declines, first_at, last_at) '
                    .'VALUES (?, ?, ?, 1, ?, ?, ?) '
                    .'ON CONFLICT (source_type, source_key, minute_start) '
                    .'DO UPDATE SET attempts = checkout_attempt_counts.attempts + 1, declines = checkout_attempt_counts.declines + EXCLUDED.declines, '
                    .'last_at = GREATEST(checkout_attempt_counts.last_at, EXCLUDED.last_at)',
                    [$source->type->value, $source->key, $minute, $declined, $moment, $moment],
                );
            }

            return true;
        }));
    }

    /**
     * Take a claim once: the first call for a type and key takes it, and every later one is told it was
     * taken.
     *
     * @param  CheckoutGuardClaimType  $type  What it is for.
     * @param  string  $key  What it is for, within its type.
     * @param  CarbonImmutable  $at  When.
     * @return ?bool True when this call took it; false when it was taken before; null while the table's
     *               migration is pending.
     *
     * @throws \LogicException When a transaction is open, where the claim would roll back with it.
     * @throws QueryException When the write fails for any reason but a pending migration.
     */
    public function claim(CheckoutGuardClaimType $type, string $key, CarbonImmutable $at): ?bool
    {
        $this->outsideTransactions();

        return $this->read(fn (): bool => $this->take($type, $key, self::stamp($at->utc())));
    }

    /**
     * What each of some sources counted in the minutes from one on.
     *
     * @param  list<CountedSource>  $sources  The sources.
     * @param  CarbonImmutable  $since  The first minute counted.
     * @return list<SourceTotals>|null Each source's totals, in the order given; null while the table cannot be read.
     *
     * @throws QueryException When the read fails for any reason but a pending migration.
     */
    public function totalsOf(array $sources, CarbonImmutable $since): ?array
    {
        if ($sources === []) {
            return [];
        }
        $totals = $this->read(function () use ($sources, $since): array {
            $query = $this->counted($since)->select(['source_type', 'source_key'])->selectRaw('SUM(starts) AS starts, SUM(declines) AS declines')
                ->where(static function (Builder $query) use ($sources): void {
                    foreach ($sources as $source) {
                        $query->orWhere(static fn (Builder $one): Builder => $one->where('source_type', $source->type->value)->where('source_key', $source->key));
                    }
                })
                ->groupBy(['source_type', 'source_key']);
            $totals = [];
            foreach ($query->get() as $row) {
                $totals[$row->source_type."\n".$row->source_key] = new SourceTotals((int) $row->starts, (int) $row->declines);
            }

            return $totals;
        });
        if ($totals === null) {
            return null;
        }

        return array_map(static fn (CountedSource $source): SourceTotals => $totals[$source->type->value."\n".$source->key] ?? new SourceTotals(0, 0), $sources);
    }

    /**
     * One page of the counts at a number in the minutes from one on, the one counted last first: every
     * public form together once its declines reach the challenge's number, and each other source once
     * its declines or its starts reach the number for one source.
     *
     * @param  int  $sourceDeclines  The declines for one source.
     * @param  int  $sourceStarts  The starts for one source.
     * @param  int  $challengeDeclines  The declines of every public form together at which a challenge is asked.
     * @param  CarbonImmutable  $since  The first minute counted.
     * @param  PageRequest  $page  The page asked for.
     * @return Page<\stdClass>|Refusal Each row with `source_type`, `source_key`, `starts`, `attempts`,
     *                                 `declines`, `first_at` and `last_at`. A refusal with code `invalidArgument`
     *                                 for a cursor this list did not give. While the table cannot be read,
     *                                 no rows.
     *
     * @throws QueryException When the read fails for any reason but a pending migration.
     */
    public function reached(int $sourceDeclines, int $sourceStarts, int $challengeDeclines, CarbonImmutable $since, PageRequest $page): Page|Refusal
    {
        $all = CheckoutGuardSource::AllTogether->value;
        $grouped = $this->counted($since)->select(['source_type', 'source_key'])
            ->selectRaw('SUM(starts) AS starts, SUM(attempts) AS attempts, SUM(declines) AS declines, MIN(first_at) AS first_at, MAX(last_at) AS last_at')
            ->groupBy(['source_type', 'source_key'])
            ->havingRaw(
                '(source_type = ? AND SUM(declines) >= ?) OR (source_type <> ? AND (SUM(declines) >= ? OR SUM(starts) >= ?))',
                [$all, $challengeDeclines, $all, $sourceDeclines, $sourceStarts],
            );
        $query = $this->store->table(WorkingTable::CheckoutAttemptCounts)->newQuery()->fromSub($grouped, 'sources')
            ->orderByDesc('last_at')->orderByDesc('source_type')->orderByDesc('source_key');

        /** @var Page<\stdClass>|Refusal|null $answer */
        $answer = $this->read(fn (): Page|Refusal => $this->pager->page($query, $page));

        return $answer ?? Page::empty($page);
    }

    /**
     * Remove the minutes, and the claims, before a moment.
     *
     * @param  CarbonImmutable  $before  The first moment kept.
     * @return int How many rows went.
     */
    public function purge(CarbonImmutable $before): int
    {
        $stamp = self::stamp($before->utc());
        $counts = $this->read(fn (): int => $this->store->write(WorkingTable::CheckoutAttemptCounts, static fn (Builder $table): int => $table->where('minute_start', '<', $stamp)->delete())) ?? 0;
        $claims = $this->read(fn (): int => $this->store->write(WorkingTable::CheckoutGuardClaims, static fn (Builder $table): int => $table->where('claimed_at', '<', $stamp)->delete())) ?? 0;

        return $counts + $claims;
    }

    /**
     * Insert a claim once.
     *
     * @param  CheckoutGuardClaimType  $type  What it is for.
     * @param  string  $key  What it is for, within its type.
     * @param  string  $moment  When, as the database is given it.
     * @return bool Whether this insert took it.
     */
    private function take(CheckoutGuardClaimType $type, string $key, string $moment): bool
    {
        return $this->store->statement(
            WorkingTable::CheckoutGuardClaims,
            'INSERT INTO checkout_guard_claims (claim_type, claim_key, claimed_at) VALUES (?, ?, ?) ON CONFLICT (claim_type, claim_key) DO NOTHING',
            [$type->value, $key, $moment],
        ) === 1;
    }

    /**
     * Refuse to write inside a transaction of the caller's.
     *
     * @throws \LogicException When one is open.
     */
    private function outsideTransactions(): void
    {
        if ($this->connections->connection()->transactionLevel() > 0) {
            throw new \LogicException('A checkout count or claim is written outside any transaction, so it stands whatever becomes of the call.');
        }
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
     * Run a read or a write; while a table's migration is pending, nothing.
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
