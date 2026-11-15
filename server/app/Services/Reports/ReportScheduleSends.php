<?php

declare(strict_types=1);

namespace App\Services\Reports;

use App\Enums\WorkingTable;
use App\Services\Audit\WorkingStore;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Psr\Clock\ClockInterface;

/**
 * The claims that a report schedule was sent for a day it was due (docs/design.md REP-5, the working
 * table `report_schedule_sends`), written through the working store and no other way. A day is claimed
 * before it is sent and finished once every holder was told, or once nothing is to be sent for it, so a
 * day missed is found from the last day claimed, a send that failed part way is finished by a later run,
 * and no day is claimed twice.
 */
final readonly class ReportScheduleSends
{
    /** The format a moment is written in. */
    private const string MOMENT = 'Y-m-d H:i:s.uP';

    /**
     * @param  WorkingStore  $store  Writes the table.
     * @param  ClockInterface  $clock  The time now.
     */
    public function __construct(
        private WorkingStore $store,
        private ClockInterface $clock,
    ) {}

    /**
     * Claim a day for a schedule; a day claimed already is left as it is.
     *
     * @param  string  $schedulePublicId  The schedule.
     * @param  string  $day  The day it was due, `Y-m-d`.
     */
    public function claim(string $schedulePublicId, string $day): void
    {
        $now = CarbonImmutable::instance($this->clock->now())->format(self::MOMENT);
        $this->store->write(WorkingTable::ReportScheduleSends, static fn (Builder $table): int => $table->insertOrIgnore([
            'schedule_public_id' => $schedulePublicId,
            'day' => $day,
            'claimed_at' => $now,
            'finished_at' => null,
        ]));
    }

    /**
     * Mark a day of a schedule finished.
     *
     * @param  string  $schedulePublicId  The schedule.
     * @param  string  $day  The day.
     */
    public function finish(string $schedulePublicId, string $day): void
    {
        $now = CarbonImmutable::instance($this->clock->now())->format(self::MOMENT);
        $this->store->write(WorkingTable::ReportScheduleSends, static fn (Builder $table): int => $table->where('schedule_public_id', $schedulePublicId)->where('day', $day)
            ->whereNull('finished_at')->update(['finished_at' => $now]));
    }

    /**
     * The last day claimed for a schedule; null for none.
     *
     * @param  string  $schedulePublicId  The schedule.
     */
    public function lastDay(string $schedulePublicId): ?string
    {
        $day = $this->store->table(WorkingTable::ReportScheduleSends)->where('schedule_public_id', $schedulePublicId)->max('day');

        return is_string($day) ? $day : null;
    }

    /**
     * The days claimed for a schedule and not yet finished, the oldest first.
     *
     * @param  string  $schedulePublicId  The schedule.
     * @return list<string>
     */
    public function unfinished(string $schedulePublicId): array
    {
        return array_values(array_map(strval(...), $this->store->table(WorkingTable::ReportScheduleSends)->where('schedule_public_id', $schedulePublicId)
            ->whereNull('finished_at')->orderBy('day')->pluck('day')->all()));
    }

    /**
     * The days of every schedule that are finished and are not that schedule's last, and every day of a
     * schedule no longer kept: what nothing reads again.
     *
     * @param  list<string>  $keptSchedules  The public ids of the schedules kept.
     * @return int How many were removed.
     */
    public function purge(array $keptSchedules): int
    {
        return $this->store->write(WorkingTable::ReportScheduleSends, static fn (Builder $table): int => $table
            ->where(static fn (Builder $gone): Builder => $gone->whereNotIn('schedule_public_id', $keptSchedules)
                ->orWhere(static fn (Builder $old): Builder => $old->whereNotNull('finished_at')
                    ->whereRaw('day < (SELECT max(later.day) FROM report_schedule_sends AS later WHERE later.schedule_public_id = report_schedule_sends.schedule_public_id)')))
            ->delete());
    }
}
