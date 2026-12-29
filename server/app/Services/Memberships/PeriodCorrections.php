<?php

declare(strict_types=1);

namespace App\Services\Memberships;

use App\Enums\Memberships\PeriodSource;
use App\Models\Memberships\MembershipPeriodCorrection;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\QueryException;

/**
 * The corrections of paid spans, read (MEM-6): the one place standing and the
 * lists read the day a span now ends, its latest correction's, and whether a correction withdrew the span.
 * A correction only shortens a span; one that ends it the day before its first day withdraws it, so that it
 * covers no day and every reader passes it by as if it were not recorded. The code survives a pending migration
 * (codingStandards, Database changes): while the corrections' table is not there, as when the code is in
 * place and its migration unapplied or stopped behind one that failed, no span is corrected and
 * each is read by its own day. A read inside a transaction runs under a savepoint of its own, so a
 * missing table leaves the transaction around it usable.
 */
final readonly class PeriodCorrections
{
    /** PostgreSQL's code for a table that does not exist. */
    private const string UNDEFINED_TABLE = '42P01';

    /**
     * @param  ConnectionResolverInterface  $connections  The savepoint a read inside a transaction runs under. Its default connection is asked at each call.
     */
    public function __construct(private ConnectionResolverInterface $connections) {}

    /**
     * Whether a span is withdrawn: the day it ends as read now, its latest correction's or else its own, is
     * before its first day.
     *
     * @param  string  $startsOn  The span's first day, `Y-m-d`.
     * @param  ?string  $paidThrough  The day it ends as read now, `Y-m-d`; null for no end.
     */
    public static function isWithdrawn(string $startsOn, ?string $paidThrough): bool
    {
        return $paidThrough !== null && $paidThrough < $startsOn;
    }

    /**
     * The condition that a span stands, not withdrawn ({@see isWithdrawn()}), in SQL.
     *
     * @param  literal-string  $startsOn  The SQL of the span's first day.
     * @param  literal-string  $paidThrough  The SQL of the day it ends as read now.
     * @return literal-string
     */
    public static function standsSql(string $startsOn, string $paidThrough): string
    {
        return '('.$paidThrough.' is null or '.$paidThrough.' >= '.$startsOn.')';
    }

    /**
     * The day each of some spans now ends by its latest correction, by the span's row key; a span never
     * corrected is left out, and so is every span while the table's migration is pending.
     *
     *
     * @param  list<int>  $periodIds  The spans' row keys.
     * @return array<int, string> Each day, `Y-m-d`.
     *
     * @throws QueryException When the read fails for any reason but a pending migration.
     */
    public function latest(array $periodIds): array
    {
        if ($periodIds === []) {
            return [];
        }
        $read = static function () use ($periodIds): array {
            $latest = [];
            foreach (MembershipPeriodCorrection::query()->whereIn('membership_period_id', $periodIds)->orderBy('id')->get() as $correction) {
                // The latest correction is the last met in row order.
                $latest[$correction->membership_period_id] = $correction->paid_through;
            }

            return $latest;
        };
        try {
            return $this->connections->connection()->transactionLevel() > 0 ? $this->connections->connection()->transaction($read) : $read();
        } catch (QueryException $exception) {
            if ($exception->getCode() === self::UNDEFINED_TABLE) {
                return [];
            }

            throw $exception;
        }
    }

    /**
     * What recorded the latest correction of each of some spans, by the span's row key; a span never corrected is
     * left out. Read once for the spans a first term's start corrected (MEM-24).
     *
     * @param  list<int>  $periodIds  The spans' row keys.
     * @return array<int, PeriodSource>
     */
    public function latestRecordedBy(array $periodIds): array
    {
        $latest = [];
        if ($periodIds === []) {
            return $latest;
        }
        foreach (MembershipPeriodCorrection::query()->whereIn('membership_period_id', $periodIds)->orderBy('id')->get() as $correction) {
            $latest[$correction->membership_period_id] = $correction->recorded_by;
        }

        return $latest;
    }

    /**
     * Whether the corrections' table is there to be read, so a list can sort by the day a span now ends.
     */
    public function available(): bool
    {
        $row = $this->connections->connection()->selectOne("select to_regclass('membership_period_corrections') is not null as present");

        return is_object($row) && ($row->present ?? false) === true;
    }
}
