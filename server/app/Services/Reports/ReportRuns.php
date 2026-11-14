<?php

declare(strict_types=1);

namespace App\Services\Reports;

use App\Enums\Reports\ReportRunState;
use App\Enums\WorkingTable;
use App\Services\Audit\WorkingStore;
use App\Support\PublicId;
use App\Support\PublicIdGenerator;
use App\Support\Reports\KeptReportResult;
use App\Support\Reports\KeptReportRun;
use App\Support\Reports\ReportQuery;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Psr\Clock\ClockInterface;

/**
 * The kept runs of reports (docs/design.md REP-8, the working table `report_runs`): written through the
 * working store and no other way. A run is begun waiting, then done with what it found or failed with
 * nothing, and purged by age. A run of a schedule names the schedule and its day, and the table holds
 * one such run for each holder and day, so a schedule sent twice in one day makes no second run.
 */
final readonly class ReportRuns
{
    /** The format a moment is written in. */
    private const string MOMENT = 'Y-m-d H:i:s.uP';

    /**
     * @param  WorkingStore  $store  Writes the table.
     * @param  PublicIdGenerator  $ids  Each run's id.
     * @param  ClockInterface  $clock  The time now.
     */
    public function __construct(
        private WorkingStore $store,
        private PublicIdGenerator $ids,
        private ClockInterface $clock,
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
        $inserted = $this->store->write(WorkingTable::ReportRuns, fn (Builder $table): bool => $table->insertOrIgnore([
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

        return $inserted ? $this->find($publicId->value) : null;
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

        return $this->find($run->publicId->value) ?? throw new \LogicException('A run finished is gone.');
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
     * The run an id names; null for none, or an id of the wrong shape.
     *
     * @param  string  $publicId  Its id.
     */
    public function find(string $publicId): ?KeptReportRun
    {
        $row = $this->store->table(WorkingTable::ReportRuns)->where('public_id', $publicId)->first();

        return $row === null ? null : self::of($row);
    }

    /**
     * Remove every run asked for before a moment.
     *
     * @param  \DateTimeImmutable  $before  The moment.
     * @return int How many were removed.
     */
    public function purge(\DateTimeImmutable $before): int
    {
        $cutoff = CarbonImmutable::instance($before)->format(self::MOMENT);

        return $this->store->write(WorkingTable::ReportRuns, static fn (Builder $table): int => $table->where('created_at', '<', $cutoff)->delete());
    }

    /**
     * Move the runs of one person to another, for a merge (MEM-14).
     *
     * @param  int  $fromPersonKey  The person merged away.
     * @param  int  $toPersonKey  The person kept.
     */
    public function movePerson(int $fromPersonKey, int $toPersonKey): void
    {
        $this->store->write(WorkingTable::ReportRuns, static fn (Builder $table): int => $table->where('person_id', $fromPersonKey)->update(['person_id' => $toPersonKey]));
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
        );
    }
}
