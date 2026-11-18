<?php

declare(strict_types=1);

namespace App\Services\Reports;

use App\Contracts\SettingsReader;
use App\Enums\Reports\ReportRunState;
use App\Enums\WorkingTable;
use App\Models\Reports\ReportSchedule;
use App\Services\Audit\WorkingStore;
use App\Services\Memberships\MembershipDays;
use App\Support\PublicId;
use App\Support\PublicIdGenerator;
use App\Support\Reports\KeptReportResult;
use App\Support\Reports\KeptReportRun;
use App\Support\Reports\ReportQuery;
use App\Support\Reports\ReportsSettings;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Psr\Clock\ClockInterface;

/**
 * The kept runs of reports (docs/design.md REP-5, REP-8, the working table `report_runs`): written
 * through the working store and no other way. A run is begun waiting, then done with what it found or
 * failed with nothing. A run of a schedule names the schedule and its day, and the table holds one such
 * run for each holder and day, so a schedule sent twice in one day makes no second run.
 *
 * Whether a run still stands is derived, and decided by {@see stands()} alone, which a read and an export
 * ask through {@see find()} and the purge asks of every run: a run a caller asked for stands for the
 * setting's hours from when it was made; a schedule's run stands until that schedule is next due, and
 * those hours more, and no longer once its schedule is removed. A run that no longer stands is not
 * found, and the purge collects it.
 *
 * A run keeps the order a list's report was asked in once the column for it is there
 * ({@see ReportOrderColumns}); until then it keeps none, and is worked in its list's own order.
 */
final readonly class ReportRuns
{
    /** The format a moment is written in. */
    private const string MOMENT = 'Y-m-d H:i:s.uP';

    /**
     * @param  WorkingStore  $store  Writes the table.
     * @param  PublicIdGenerator  $ids  Each run's id.
     * @param  ClockInterface  $clock  The time now.
     * @param  SettingsReader  $settings  How long a run stands.
     * @param  MembershipDays  $days  The organization's days.
     * @param  ReportOrderColumns  $orderColumns  Whether a run keeps its order yet.
     */
    public function __construct(
        private WorkingStore $store,
        private PublicIdGenerator $ids,
        private ClockInterface $clock,
        private SettingsReader $settings,
        private MembershipDays $days,
        private ReportOrderColumns $orderColumns,
    ) {}

    /**
     * Begin a run, waiting.
     *
     * @param  string  $reportKey  The report.
     * @param  ?int  $personKey  The person it is for; null for a key.
     * @param  ?int  $integrationKeyKey  The key that runs it; null for a person.
     * @param  ReportQuery  $query  What it is for.
     * @param  bool  $comparePrevious  Whether the period before is set beside it.
     * @param  ?string  $groupBy  The column its rows are grouped by.
     * @param  ?string  $schedulePublicId  The schedule it is run for; null for one asked for.
     * @param  ?string  $scheduleDay  The day the schedule sent it, `Y-m-d`; null for one asked for.
     * @return ?KeptReportRun Null where the schedule has made this run on that day already.
     *
     * @throws \InvalidArgumentException When neither or both of a person and a key are named.
     */
    public function begin(string $reportKey, ?int $personKey, ?int $integrationKeyKey, ReportQuery $query, bool $comparePrevious, ?string $groupBy, ?string $schedulePublicId = null, ?string $scheduleDay = null): ?KeptReportRun
    {
        if (($personKey === null) === ($integrationKeyKey === null)) {
            throw new \InvalidArgumentException('A run is for one person or one key.');
        }
        $publicId = $this->ids->next();
        $now = CarbonImmutable::instance($this->clock->now());
        $order = $this->orderColumns->areThere() ? ['sort' => $query->sort] : [];
        $inserted = $this->store->write(WorkingTable::ReportRuns, fn (Builder $table): bool => $table->insertOrIgnore([
            ...$order,
            'public_id' => $publicId->value,
            'report_key' => $reportKey,
            'person_id' => $personKey,
            'integration_key_id' => $integrationKeyKey,
            'schedule_public_id' => $schedulePublicId,
            'schedule_day' => $scheduleDay,
            'state' => ReportRunState::Waiting->value,
            'from_day' => $query->from,
            'to_day' => $query->to,
            'at' => CarbonImmutable::instance($query->at)->format(self::MOMENT),
            'compare_previous' => $comparePrevious,
            'group_by' => $groupBy,
            'parameters' => json_encode((object) $query->parameters, JSON_THROW_ON_ERROR),
            'result' => null,
            'created_at' => $now->format(self::MOMENT),
            'finished_at' => null,
        ]) === 1);

        return $inserted ? $this->read($publicId->value) : null;
    }

    /**
     * Keep what a run found and mark it done.
     *
     * @param  KeptReportRun  $run  The run.
     * @param  KeptReportResult  $result  What it found.
     */
    public function finish(KeptReportRun $run, KeptReportResult $result): KeptReportRun
    {
        $this->settle($run, ReportRunState::Done, json_encode($result->toStored(), JSON_THROW_ON_ERROR));

        return $this->read($run->publicId->value) ?? throw new \LogicException('A run finished is gone.');
    }

    /**
     * Mark a run failed, keeping nothing.
     *
     * @param  KeptReportRun  $run  The run.
     */
    public function fail(KeptReportRun $run): void
    {
        $this->settle($run, ReportRunState::Failed, null);
    }

    /**
     * The run an id names, while it still stands; null for none, one that no longer stands, or an id of
     * the wrong shape.
     *
     * @param  string  $publicId  Its id.
     */
    public function find(string $publicId): ?KeptReportRun
    {
        $row = $this->store->table(WorkingTable::ReportRuns)->where('public_id', $publicId)->first();
        if ($row === null) {
            return null;
        }
        $schedulePublicId = $row->schedule_public_id === null ? null : (string) $row->schedule_public_id;
        $schedule = $schedulePublicId === null ? null : ReportSchedule::query()->where('public_id', $schedulePublicId)->first();

        return $this->stands($row, $schedule, $this->clock->now()) ? self::of($row) : null;
    }

    /**
     * Every run a schedule made for a day, done, failed or waiting, in the order they were begun.
     *
     * @param  string  $schedulePublicId  The schedule.
     * @param  string  $day  The day it sent them, `Y-m-d`.
     * @return list<KeptReportRun>
     */
    public function ofScheduleDay(string $schedulePublicId, string $day): array
    {
        $runs = [];
        foreach ($this->store->table(WorkingTable::ReportRuns)->where('schedule_public_id', $schedulePublicId)->where('schedule_day', $day)->orderBy('id')->get() as $row) {
            $runs[] = self::of($row);
        }

        return $runs;
    }

    /**
     * Whether a run still stands at a moment: the one rule of how long a run is kept.
     *
     * @param  \stdClass  $row  The run's row.
     * @param  ?ReportSchedule  $schedule  The schedule it was run for, as it stands; null for a run a
     *                                     caller asked for, or for one whose schedule is removed.
     * @param  \DateTimeImmutable  $at  The moment.
     */
    private function stands(\stdClass $row, ?ReportSchedule $schedule, \DateTimeImmutable $at): bool
    {
        $hours = max(1, $this->settings->integer(ReportsSettings::RUN_KEEP_HOURS));
        $keptFrom = CarbonImmutable::instance($at)->subHours($hours);
        if ($row->schedule_public_id === null) {
            return CarbonImmutable::parse((string) $row->created_at)->greaterThan($keptFrom);
        }
        if ($schedule === null || $row->schedule_day === null) {
            return false;
        }
        $next = ScheduleDays::dueAfter($schedule->frequency, $this->days->dayOf($schedule->created_at), (string) $row->schedule_day);

        return $this->days->dayOf($keptFrom->toDateTimeImmutable()) < $next;
    }

    /**
     * Remove every run that no longer stands, as {@see stands()} decides.
     *
     * @return int How many were removed.
     */
    public function purge(): int
    {
        $now = $this->clock->now();
        $removed = 0;
        $this->store->table(WorkingTable::ReportRuns)->select(['id', 'schedule_public_id', 'schedule_day', 'created_at'])->orderBy('id')
            ->chunkById(500, function (Collection $rows) use ($now, &$removed): void {
                $named = $rows->pluck('schedule_public_id')->filter()->unique()->values()->all();
                $schedules = $named === [] ? [] : ReportSchedule::query()->whereIn('public_id', $named)->get()->keyBy('public_id')->all();
                $gone = [];
                foreach ($rows as $row) {
                    $schedule = $row->schedule_public_id === null ? null : ($schedules[(string) $row->schedule_public_id] ?? null);
                    if (! $this->stands($row, $schedule, $now)) {
                        $gone[] = (int) $row->id;
                    }
                }
                if ($gone !== []) {
                    $removed += $this->store->write(WorkingTable::ReportRuns, static fn (Builder $table): int => $table->whereIn('id', $gone)->delete());
                }
            });

        return $removed;
    }

    /**
     * Move the runs of one person to another, for a merge (MEM-14). Where both had a run of one
     * schedule and day, as two holders of the role it went to do, the merged person's is removed first,
     * since the table holds one for each person and day.
     *
     * @param  int  $fromPersonKey  The person merged away.
     * @param  int  $toPersonKey  The person kept.
     */
    public function movePerson(int $fromPersonKey, int $toPersonKey): void
    {
        $this->store->write(WorkingTable::ReportRuns, static fn (Builder $table): int => $table->where('person_id', $fromPersonKey)->whereNotNull('schedule_public_id')
            ->whereExists(static fn (Builder $kept): Builder => $kept->from(WorkingTable::ReportRuns->value, 'kept')->where('kept.person_id', $toPersonKey)
                ->whereColumn('kept.schedule_public_id', 'report_runs.schedule_public_id')->whereColumn('kept.schedule_day', 'report_runs.schedule_day'))
            ->delete());
        $this->store->write(WorkingTable::ReportRuns, static fn (Builder $table): int => $table->where('person_id', $fromPersonKey)->update(['person_id' => $toPersonKey]));
    }

    /**
     * The run an id names, whether it stands or not, for this class's own use right after it wrote it.
     *
     * @param  string  $publicId  Its id.
     */
    private function read(string $publicId): ?KeptReportRun
    {
        $row = $this->store->table(WorkingTable::ReportRuns)->where('public_id', $publicId)->first();

        return $row === null ? null : self::of($row);
    }

    /**
     * Settle a waiting run.
     *
     * @param  KeptReportRun  $run  The run.
     * @param  ReportRunState  $state  Done or failed.
     * @param  ?string  $result  What it found, as JSON; null for nothing.
     */
    private function settle(KeptReportRun $run, ReportRunState $state, ?string $result): void
    {
        $finishedAt = CarbonImmutable::instance($this->clock->now())->format(self::MOMENT);
        $this->store->write(WorkingTable::ReportRuns, static fn (Builder $table): int => $table->where('id', $run->id)->where('state', ReportRunState::Waiting->value)
            ->update(['state' => $state->value, 'result' => $result, 'finished_at' => $finishedAt]));
    }

    /**
     * A run from its row.
     *
     * @param  \stdClass  $row  The row.
     *
     * @throws \UnexpectedValueException For a row that is not as written.
     */
    private static function of(\stdClass $row): KeptReportRun
    {
        $publicId = PublicId::fromText((string) $row->public_id);
        $parameters = json_decode((string) $row->parameters, true, 8, JSON_THROW_ON_ERROR);
        $result = $row->result === null ? null : json_decode((string) $row->result, true, 16, JSON_THROW_ON_ERROR);
        if (! $publicId instanceof PublicId || ! is_array($parameters) || ($result !== null && ! is_array($result))) {
            throw new \UnexpectedValueException('A kept report run is not as it was written.');
        }

        return new KeptReportRun(
            (int) $row->id,
            $publicId,
            (string) $row->report_key,
            $row->person_id === null ? null : (int) $row->person_id,
            $row->integration_key_id === null ? null : (int) $row->integration_key_id,
            ReportRunState::from((string) $row->state),
            (string) $row->from_day,
            (string) $row->to_day,
            CarbonImmutable::parse((string) $row->at),
            (bool) $row->compare_previous,
            $row->group_by === null ? null : (string) $row->group_by,
            array_map(strval(...), array_filter($parameters, is_scalar(...))),
            $result === null ? null : KeptReportResult::fromStored($result),
            CarbonImmutable::parse((string) $row->created_at),
            $row->finished_at === null ? null : CarbonImmutable::parse((string) $row->finished_at),
            isset($row->sort) ? (string) $row->sort : null,
        );
    }
}
