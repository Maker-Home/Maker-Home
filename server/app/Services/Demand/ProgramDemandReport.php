<?php

declare(strict_types=1);

namespace App\Services\Demand;

use App\Contracts\Reports\ReportDefinition;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Reports\ReportColumnType;
use App\Enums\Reports\ReportPeriodType;
use App\Services\Memberships\MembershipDays;
use App\Support\Memberships\Money;
use App\Support\Reports\ReportColumn;
use App\Support\Reports\ReportNumber;
use App\Support\Reports\ReportParameter;
use App\Support\Reports\ReportQuery;
use App\Support\Reports\ReportRowValues;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * The demand for each program over a span of days (docs/design.md REP-10, REP-1, REP-2): for each program
 * with a class that started in the span, or a request made in it while no session of it was coming, how
 * many of its classes started, how many were full when they started, the median hours from publishing
 * to full of those not brought in by an import (whose publishing is the import's), how many places were still on the waiting list at the start, how many offers from a waiting
 * list ran out unanswered, how many requests were made while no class was coming, and whether it had
 * unmet demand at the period's end, by the demand board's own rule ({@see Demand::unmetAt()}).
 * A row is about a program and names nobody, so the report holds no personal data. It is read from what
 * was recorded by the moment it is run for, in two statements.
 */
final readonly class ProgramDemandReport implements ReportDefinition
{
    /** How a moment is handed to a query. */
    private const string MOMENT_FORMAT = 'Y-m-d H:i:s.uP';

    /**
     * The statement of the rows. Its bindings, in order: the span's start and its end for the requests,
     * then its end twice, its start and its end again for the classes, then the most rows.
     */
    private const string ROWS = <<<'SQL'
        SELECT demand.* FROM (
            SELECT programs.id, programs.name,
                coalesce(started.classes, 0) AS classes,
                coalesce(started.full_classes, 0) AS full_classes,
                started.median_hours,
                coalesce(started.waiting, 0) AS waiting,
                coalesce(started.missed, 0) AS missed,
                (SELECT count(*) FROM session_requests asked
                    WHERE asked.program_id = programs.id AND asked.created_at > ? AND asked.created_at <= ?
                    AND NOT EXISTS (SELECT 1 FROM sessions coming
                        WHERE coming.program_id = programs.id AND coming.published_at <= asked.created_at
                        AND (coming.canceled_at IS NULL OR coming.canceled_at > asked.created_at) AND NOT coming.private
                        AND coming.starts_at > asked.created_at)
                ) AS requests
            FROM programs
            LEFT JOIN LATERAL (
                SELECT count(*) AS classes,
                    count(*) FILTER (WHERE filled.is_full) AS full_classes,
                    round(percentile_cont(0.5) WITHIN GROUP (ORDER BY extract(epoch FROM filled.filled_at - filled.published_at) / 3600) FILTER (WHERE filled.is_full AND NOT filled.imported)) AS median_hours,
                    sum(filled.waiting) AS waiting,
                    sum(filled.missed) AS missed
                FROM (
                    SELECT counted.*,
                        (programs.seats IS NOT NULL AND counted.taken >= programs.seats) AS is_full,
                        (SELECT min(running.created_at) FROM (
                            SELECT seat.created_at, sum(1 + seat.guest_count) OVER (ORDER BY seat.created_at, seat.id) AS seats
                            FROM registrations seat
                            WHERE seat.session_id = counted.id AND seat.created_at <= counted.class_start AND (seat.canceled_at IS NULL OR seat.canceled_at > counted.class_start)
                        ) running WHERE running.seats >= programs.seats) AS filled_at
                    FROM (
                        SELECT class_starts.*,
                            (SELECT coalesce(sum(1 + seat.guest_count), 0) FROM registrations seat
                                WHERE seat.session_id = class_starts.id AND seat.created_at <= class_starts.class_start AND (seat.canceled_at IS NULL OR seat.canceled_at > class_starts.class_start)) AS taken,
                            (SELECT count(*) FROM session_waitlist_entries place
                                WHERE place.session_id = class_starts.id AND place.created_at <= class_starts.class_start AND (place.ended_at IS NULL OR place.ended_at > class_starts.class_start)) AS waiting,
                            (SELECT coalesce(sum(place.offers_missed), 0) FROM session_waitlist_entries place WHERE place.session_id = class_starts.id) AS missed
                        FROM (
                            SELECT sessions.id, sessions.published_at, sessions.starts_at AS class_start,
                                EXISTS (SELECT 1 FROM import_links brought WHERE brought.session_id = sessions.id AND brought.type = 'event') AS imported
                            FROM sessions
                            WHERE sessions.program_id = programs.id AND sessions.published_at IS NOT NULL AND sessions.published_at <= ?
                            AND (sessions.canceled_at IS NULL OR sessions.canceled_at > ?) AND NOT sessions.private
                            AND sessions.starts_at > ? AND sessions.starts_at <= ?
                        ) class_starts
                    ) counted
                ) filled
            ) started ON true
        ) demand
        WHERE demand.classes > 0 OR demand.requests > 0
        ORDER BY demand.name, demand.id
        LIMIT ?
        SQL;

    /**
     * @param  MembershipDays  $days  Where the span starts.
     * @param  ConnectionResolverInterface  $connections  Reads the rows. Its default connection is asked at each call.
     * @param  Demand  $demand  Whether each program had unmet demand at the period's end.
     */
    public function __construct(
        private MembershipDays $days,
        private ConnectionResolverInterface $connections,
        private Demand $demand,
    ) {}

    /**
     * Its key.
     */
    #[\Override]
    public function key(): string
    {
        return 'programDemand';
    }

    /**
     * Its name.
     */
    #[\Override]
    public function name(): string
    {
        return 'Demand by program';
    }

    /**
     * What it shows.
     */
    #[\Override]
    public function description(): string
    {
        return 'For each program, the classes that started in the period, how many were full and how quickly they filled, who was still waiting, the offers that ran out, and the people who became interested while no class was scheduled.';
    }

    /**
     * What its words mean.
     *
     * @return list<ReportNumber>
     */
    #[\Override]
    public function numbers(): array
    {
        return [
            new ReportNumber('Program', 'The program, named as it is now.'),
            new ReportNumber('Classes', 'Its classes published, not private and not canceled by the end of the period, that started in it.'),
            new ReportNumber('Full', 'Of those classes, how many had every seat taken when they started: the registrations made by then and not canceled by then, each with its guests, as many as the program\'s seats are now. A program with no limit on seats is never full.'),
            new ReportNumber('Median hours to full', 'Of the full classes, the middle of the hours from publishing to the registration that took the last seat, rounded to the hour. A class brought in by an import is left out, since it was published when it was brought in. Empty where none was full.'),
            new ReportNumber('Waiting at start', 'Of those classes, the places joined on a waiting list by its start and not ended by then.'),
            new ReportNumber('Offers ran out', 'Of those classes, the offers from a waiting list that ran out without an answer.'),
            new ReportNumber('Interested', 'The people who became interested in the program in the period, at a moment when no class of it was coming: published, not private, not canceled and not started.'),
            new ReportNumber('Unmet demand', 'Whether, at the end of the period, enough of the program\'s last classes that had started began with people still on the waiting list: of its classes published, not private and not canceled by then that had started by then, the latest as many as the setting of classes looked at says, as many as the setting of classes waiting says began with a place joined by its start and not ended by then. The two settings are read as they stand.'),
        ];
    }

    /**
     * It has no parameter of its own.
     *
     * @return list<ReportParameter>
     */
    #[\Override]
    public function parameters(): array
    {
        return [];
    }

    /**
     * Its columns. Whether a program has unmet demand is shown only to a reader who sees every program's
     * demand, as a program's own answer shows it.
     *
     * @return list<ReportColumn>
     */
    #[\Override]
    public function columns(): array
    {
        return [
            new ReportColumn('program', 'Program', ReportColumnType::Text),
            new ReportColumn('classes', 'Classes', ReportColumnType::Integer, totaled: true),
            new ReportColumn('fullClasses', 'Full', ReportColumnType::Integer, totaled: true),
            new ReportColumn('medianHoursToFull', 'Median hours to full', ReportColumnType::Integer),
            new ReportColumn('waitingAtStart', 'Waiting at start', ReportColumnType::Integer, totaled: true),
            new ReportColumn('offersRanOut', 'Offers ran out', ReportColumnType::Integer, totaled: true),
            new ReportColumn('requests', 'Interested', ReportColumnType::Integer, totaled: true),
            new ReportColumn('unmetDemand', 'Unmet demand', ReportColumnType::Boolean, shownWith: Permission::EventsDemandView),
        ];
    }

    /**
     * It is run over a period.
     */
    #[\Override]
    public function period(): ReportPeriodType
    {
        return ReportPeriodType::Period;
    }

    /**
     * It compares no periods.
     */
    #[\Override]
    public function comparesPeriods(): bool
    {
        return false;
    }

    /**
     * The permission that reads every session as admins see it, since its rows count every program's
     * classes, waiting lists and requests. The permission of a program's demand is not it, since a person
     * who teaches a program holds that one for their own program alone and a report's rows name no program
     * to ask it of.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return [Permission::EventsSessionView];
    }

    /**
     * It holds no personal data.
     */
    #[\Override]
    public function holdsPersonalData(): bool
    {
        return false;
    }

    /**
     * It is light.
     */
    #[\Override]
    public function isHeavy(): bool
    {
        return false;
    }

    /**
     * No row is about a person; the class is a name's, asked of none.
     */
    #[\Override]
    public function rowClass(): ?VisibilityClass
    {
        return null;
    }

    /**
     * A past day tells nothing of a person.
     */
    #[\Override]
    public function pastDayClass(): ?VisibilityClass
    {
        return null;
    }

    /**
     * It has no money column.
     *
     * @param  ReportQuery  $query  The query.
     * @return array<string, list<Money>>
     */
    #[\Override]
    public function moneyTotals(ReportQuery $query): array
    {
        return [];
    }

    /**
     * One row for each program with a session started or a request made in the span, by name.
     *
     * @param  ReportQuery  $query  The days and the moment.
     * @param  int  $limit  The most rows a run keeps.
     * @return list<ReportRowValues>
     */
    #[\Override]
    public function rows(ReportQuery $query, int $limit): array
    {
        $from = $this->days->momentOf(CarbonImmutable::parse($query->from)->subDay()->format('Y-m-d'))->format(self::MOMENT_FORMAT);
        $at = $query->atText();
        /** @var list<object{id: int|string, name: string, classes: int|string, full_classes: int|string, median_hours: float|int|string|null, waiting: int|string, missed: int|string, requests: int|string}> $found */
        $found = $this->connections->connection()->select(self::ROWS, [$from, $at, $at, $at, $from, $at, $limit + 1]);
        $unmet = $this->demand->unmetAt($query->at, array_map(static fn (object $row): int => (int) $row->id, $found));
        $rows = [];
        foreach ($found as $row) {
            $rows[] = new ReportRowValues(null, [
                'program' => $row->name,
                'classes' => (int) $row->classes,
                'fullClasses' => (int) $row->full_classes,
                'medianHoursToFull' => $row->median_hours === null ? null : (int) $row->median_hours,
                'waitingAtStart' => (int) $row->waiting,
                'offersRanOut' => (int) $row->missed,
                'requests' => (int) $row->requests,
                'unmetDemand' => $unmet[(int) $row->id]['unmetDemand'] ?? false,
            ]);
        }

        return $rows;
    }
}
