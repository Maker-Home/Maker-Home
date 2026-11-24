<?php

declare(strict_types=1);

namespace App\Services\Reports\Events;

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
use Illuminate\Database\ConnectionResolverInterface;

/**
 * The courses not taught for a while, on a day (docs/design.md REP-4, REP-1, REP-2): each course on file
 * and not retired by the moment the run is for whose last class's first meeting started more than the days
 * asked before it, or that has never had one, with the day its last class started, how many classes it
 * ever had, and its open requests then. A class counts as the demand by course counts one: published, not
 * private and not canceled by then, its first meeting started by then. A request is open from when it was
 * made until it ended, as the demand for a course counts it. A row is about a course and names nobody, so
 * the report holds no personal data. It is read in one statement.
 */
final readonly class CoursesNotTaughtReport implements ReportDefinition
{
    /** The days asked where none are given. */
    public const int DEFAULT_DAYS = 180;

    /** The fewest days that may be asked. */
    public const int FEWEST_DAYS = 30;

    /**
     * The statement of the rows. Its bindings, in order: the moment twice for the requests, three times
     * for the classes and twice for the courses on file and not retired, then the moment the days asked
     * end at, and the most rows.
     */
    private const string ROWS = <<<'SQL'
        SELECT taught.* FROM (
            SELECT courses.id, courses.name, classes.last_start, coalesce(classes.classes, 0) AS classes,
                (SELECT count(*) FROM class_requests asked
                    WHERE asked.course_id = courses.id AND asked.created_at <= ? AND (asked.ended_at IS NULL OR asked.ended_at > ?)) AS requests
            FROM courses
            LEFT JOIN LATERAL (
                SELECT count(*) AS classes, max(class_starts.first_start) AS last_start FROM (
                    SELECT min(event_meetings.starts_at) AS first_start
                    FROM events JOIN event_meetings ON event_meetings.event_id = events.id
                    WHERE events.course_id = courses.id AND events.published_at IS NOT NULL AND events.published_at <= ?
                    AND (events.canceled_at IS NULL OR events.canceled_at > ?) AND NOT events.private
                    GROUP BY events.id
                    HAVING min(event_meetings.starts_at) <= ?
                ) class_starts
            ) classes ON true
            WHERE courses.created_at <= ? AND (courses.retired_at IS NULL OR courses.retired_at > ?)
        ) taught
        WHERE taught.last_start IS NULL OR taught.last_start < ?
        ORDER BY taught.name, taught.id
        LIMIT ?
        SQL;

    /**
     * @param  MembershipDays  $days  The day each last class started.
     * @param  ConnectionResolverInterface  $connections  Reads the rows. Its default connection is asked at each call.
     */
    public function __construct(
        private MembershipDays $days,
        private ConnectionResolverInterface $connections,
    ) {}

    /**
     * Its key.
     */
    #[\Override]
    public function key(): string
    {
        return 'coursesNotTaught';
    }

    /**
     * Its name.
     */
    #[\Override]
    public function name(): string
    {
        return 'Courses not taught for a while';
    }

    /**
     * What it shows.
     */
    #[\Override]
    public function description(): string
    {
        return 'Each course offered whose last class started more than some days ago, or that has never had one, with how many classes it has had and the people waiting for one.';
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
            new ReportNumber('Course', 'Each course not retired on the day whose last class started more than the days asked before it, or that has never had a class. Named as it is now.'),
            new ReportNumber('Last class', 'The day the first meeting of its last class started. A class is published, not private and not canceled by the day, and its first meeting has started. Empty for a course that has never had one.'),
            new ReportNumber('Classes', 'How many classes it has ever had.'),
            new ReportNumber('Interested', 'The requests for a class of it made by the day and not ended by then.'),
        ];
    }

    /**
     * The days that count as a while.
     *
     * @return list<ReportParameter>
     */
    #[\Override]
    public function parameters(): array
    {
        return [
            new ReportParameter('days', 'How many days without a class, a whole number of '.self::FEWEST_DAYS.' or more; '.self::DEFAULT_DAYS.' where none is given.'),
        ];
    }

    /**
     * Its columns.
     *
     * @return list<ReportColumn>
     */
    #[\Override]
    public function columns(): array
    {
        return [
            new ReportColumn('course', 'Course', ReportColumnType::Text),
            new ReportColumn('lastClass', 'Last class', ReportColumnType::Date),
            new ReportColumn('classes', 'Classes', ReportColumnType::Integer, totaled: true),
            new ReportColumn('requests', 'Interested', ReportColumnType::Integer, totaled: true),
        ];
    }

    /**
     * It is run for a day.
     */
    #[\Override]
    public function period(): ReportPeriodType
    {
        return ReportPeriodType::Day;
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
     * The permission that reads every event as admins see it, as the demand by course asks.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return [Permission::EventsEventView];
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
    public function rowClass(): VisibilityClass
    {
        return VisibilityClass::Name;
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
     * One row for each course not taught for the days asked, by name. A number of days that is not a
     * whole number of the fewest or more finds none.
     *
     * @param  ReportQuery  $query  The day, the moment and the days.
     * @param  int  $limit  The most rows a run keeps.
     * @return list<ReportRowValues>
     */
    #[\Override]
    public function rows(ReportQuery $query, int $limit): array
    {
        $asked = $query->parameter('days') ?? (string) self::DEFAULT_DAYS;
        if (preg_match('/^[0-9]{1,5}$/', $asked) !== 1 || (int) $asked < self::FEWEST_DAYS) {
            return [];
        }
        $at = $query->atText();
        $since = $query->at->modify('-'.(int) $asked.' days')->format('Y-m-d H:i:s.uP');
        $rows = [];
        foreach ($this->connections->connection()->select(self::ROWS, [$at, $at, $at, $at, $at, $at, $at, $since, $limit + 1]) as $row) {
            /** @var object{name: string, last_start: ?string, classes: int|string, requests: int|string} $row */
            $rows[] = new ReportRowValues(null, [
                'course' => $row->name,
                'lastClass' => $row->last_start === null ? null : $this->days->dayOf(new \DateTimeImmutable($row->last_start)),
                'classes' => (int) $row->classes,
                'requests' => (int) $row->requests,
            ]);
        }

        return $rows;
    }
}
