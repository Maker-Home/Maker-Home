<?php

declare(strict_types=1);

namespace App\Services\Reports\Events;

use App\Contracts\Reports\ReportDefinition;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\EventGround\Attendance;
use App\Enums\Events\EventState;
use App\Enums\Reports\ReportColumnType;
use App\Enums\Reports\ReportPeriodType;
use App\Models\EventCategories\EventCategory;
use App\Models\Events\Event;
use App\Models\Registrations\Registration;
use App\Services\ClassDemand\ClassDemand;
use App\Services\Events\EventRules;
use App\Services\InstructorPay\EarningFigures;
use App\Services\Memberships\MembershipDays;
use App\Services\Registrations\AttendanceReader;
use App\Support\Events\EventRuleSet;
use App\Support\Memberships\Money;
use App\Support\Reports\ReportColumn;
use App\Support\Reports\ReportNumber;
use App\Support\Reports\ReportParameter;
use App\Support\Reports\ReportQuery;
use App\Support\Reports\ReportRowValues;
use App\Support\System\SystemSettings;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * What each event of a span of days did (docs/design.md REP-4, REP-1, REP-2, REP-9): a row for each event
 * published by the moment the run is for, not a private use of an area, whose first meeting started in the
 * span, canceled ones included with their state. It gives the event's title, day, course, categories and
 * instructors as every class page shows them, its seats as {@see EventRules} reads them, and the seats
 * taken, registrations not canceled before its start, check-ins and completions by then, all events' counts read in one statement. Its
 * no-shows are those attendance says ({@see AttendanceReader}) of an event whose attendance was submitted
 * by then. Its income is what its seats and materials fees were paid less what was given back, before tax,
 * as the ledger's rows on file by then say ({@see EarningFigures::feesCollected()}), a money column shown
 * only to a reader who lists every payment. It may be narrowed to a course, a category or an instructor,
 * grouped by course, and set beside the period before. A class is marked where its course was not meeting
 * demand at the moment the run is for, by the demand board's own rule ({@see ClassDemand::unmetAt()}), read
 * once for every course the rows name: a column shown only to a reader who sees every course's demand.
 *
 * A row is about an event and names nobody but its instructors, whom every class page names, so it holds
 * no personal data. A run reads the same few statements however many events the span holds.
 */
final readonly class EventActivityReport implements ReportDefinition
{
    /** How a moment is handed to a query. */
    private const string MOMENT_FORMAT = 'Y-m-d H:i:s.uP';

    /**
     * The statement of the events and their counts, before the conditions the parameters add to the
     * inner query. A registration is counted as it stood when the event's first meeting started: one
     * canceled after that is still one of the event's, and one canceled before is not. Its bindings, in
     * order: the moment, then the moment for publishing, then any parameter's, then the span's start and
     * the moment.
     */
    private const string ROWS_START = <<<'SQL'
        SELECT started.id, started.first_start,
            (SELECT count(*) FROM event_registrations seat
                WHERE seat.event_id = started.id AND seat.created_at <= started.at_moment AND (seat.canceled_at IS NULL OR seat.canceled_at > started.first_start)) AS registrations,
            (SELECT coalesce(sum(1 + seat.guest_count), 0) FROM event_registrations seat
                WHERE seat.event_id = started.id AND seat.created_at <= started.at_moment AND (seat.canceled_at IS NULL OR seat.canceled_at > started.first_start)) AS taken,
            (SELECT count(DISTINCT came.event_registration_id) FROM event_check_ins came
                JOIN event_meetings meeting ON meeting.id = came.event_meeting_id
                WHERE meeting.event_id = started.id AND came.checked_in_at IS NOT NULL AND came.checked_in_at <= started.at_moment) AS checked_in,
            (SELECT count(*) FROM event_registrations done
                WHERE done.event_id = started.id AND done.completed_at IS NOT NULL AND done.completion_took_effect_at <= started.at_moment) AS completed
        FROM (
            SELECT events.id, min(event_meetings.starts_at) AS first_start, ?::timestamptz AS at_moment
            FROM events JOIN event_meetings ON event_meetings.event_id = events.id
            WHERE NOT events.private AND events.published_at IS NOT NULL AND events.published_at <= ?
        SQL;

    /** The end of the statement. */
    private const string ROWS_END = <<<'SQL'
            GROUP BY events.id
            HAVING min(event_meetings.starts_at) > ? AND min(event_meetings.starts_at) <= ?
        ) started
        ORDER BY started.first_start, started.id
        SQL;

    /** The condition of one course. */
    private const string OF_COURSE = ' AND events.course_id = (SELECT courses.id FROM courses WHERE courses.public_id = ?)';

    /** The condition of one instructor. */
    private const string OF_INSTRUCTOR = ' AND EXISTS (SELECT 1 FROM event_instructors teaching JOIN people ON people.id = teaching.person_id WHERE teaching.event_id = events.id AND people.public_id = ?)';

    /** The money column, totaled by currency. */
    private const string INCOME = 'income';

    /**
     * @param  MembershipDays  $days  Where the span starts and each event's day.
     * @param  ConnectionResolverInterface  $connections  Reads the events and their counts. Its default connection is asked at each call.
     * @param  EventRules  $rules  Each event's title, categories, course and seats.
     * @param  AttendanceReader  $attendance  Which registrations are no-shows.
     * @param  EarningFigures  $figures  What each event took in, from the ledger.
     * @param  SettingsReader  $settings  The organization's currency, which the fees are in.
     * @param  ClassDemand  $demand  Whether each course was meeting demand at the moment.
     */
    public function __construct(
        private MembershipDays $days,
        private ConnectionResolverInterface $connections,
        private EventRules $rules,
        private AttendanceReader $attendance,
        private EarningFigures $figures,
        private SettingsReader $settings,
        private ClassDemand $demand,
    ) {}

    /**
     * Its key.
     */
    #[\Override]
    public function key(): string
    {
        return 'eventActivity';
    }

    /**
     * Its name.
     */
    #[\Override]
    public function name(): string
    {
        return 'Event activity';
    }

    /**
     * What it shows.
     */
    #[\Override]
    public function description(): string
    {
        return 'For each event that started in the period, its seats filled, registrations, check-ins, completions, no-shows and income.';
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
            new ReportNumber('Event', 'Each event published by the end of the period, not a private use of an area, whose first meeting started in the period. A canceled event is counted with its status.'),
            new ReportNumber('Day', 'The day its first meeting started.'),
            new ReportNumber('Course', 'The course a class teaches, named as it is now. Empty for an event that is not a class.'),
            new ReportNumber('Categories', 'Its categories, as its page shows them.'),
            new ReportNumber('Instructors', 'Who teaches it now, by display name.'),
            new ReportNumber('Status', 'Canceled where it was canceled by the end of the period, published otherwise.'),
            new ReportNumber('Seats', 'How many people may attend, as its page shows it. Empty for no limit.'),
            new ReportNumber('Seats taken', 'The registrations made by the end of the period and not canceled before its first meeting started, each with its guests. One canceled after the start is still counted.'),
            new ReportNumber('Registrations', 'The registrations made by the end of the period and not canceled before its first meeting started, guests not counted.'),
            new ReportNumber('Checked in', 'The registrations checked in at one meeting or more by the end of the period.'),
            new ReportNumber('Completed', 'The registrations marked completed whose completion took effect by the end of the period.'),
            new ReportNumber('No-shows', 'For an event whose attendance was submitted by the end of the period, the registrations made by then that attendance counts as no-shows: checked in at no meeting, not canceled in time, and confirmed before the submission.'),
            new ReportNumber('Income', 'What its seats and materials fees were paid by the end of the period, before tax, with every refund given by then taken off.'),
            new ReportNumber('Not meeting demand', 'Each class whose course was not meeting demand at the end of the period, by the demand board\'s rule: of its last classes that had started by then, as many as the setting says began with people still on the waiting list. Empty for an event that is not a class.'),
        ];
    }

    /**
     * What a run may be narrowed to.
     *
     * @return list<ReportParameter>
     */
    #[\Override]
    public function parameters(): array
    {
        return [
            new ReportParameter('courseId', 'Only the classes of this course, by its id.'),
            new ReportParameter('categoryId', 'Only the events of this category, by its id.'),
            new ReportParameter('instructorPersonId', 'Only the events this person teaches, by their id.'),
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
            new ReportColumn('event', 'Event', ReportColumnType::Text),
            new ReportColumn('day', 'Day', ReportColumnType::Date),
            new ReportColumn('course', 'Course', ReportColumnType::Text),
            new ReportColumn('categories', 'Categories', ReportColumnType::Text),
            new ReportColumn('instructors', 'Instructors', ReportColumnType::Text),
            new ReportColumn('status', 'Status', ReportColumnType::Text),
            new ReportColumn('seats', 'Seats', ReportColumnType::Integer),
            new ReportColumn('seatsTaken', 'Seats taken', ReportColumnType::Integer, totaled: true),
            new ReportColumn('registrations', 'Registrations', ReportColumnType::Integer, totaled: true),
            new ReportColumn('checkedIn', 'Checked in', ReportColumnType::Integer, totaled: true),
            new ReportColumn('completed', 'Completed', ReportColumnType::Integer, totaled: true),
            new ReportColumn('noShows', 'No-shows', ReportColumnType::Integer, totaled: true),
            new ReportColumn(self::INCOME, 'Income', ReportColumnType::Money, totaled: true, shownWith: Permission::MoneyPaymentView),
            new ReportColumn('notMeetingDemand', 'Not meeting demand', ReportColumnType::Boolean, shownWith: Permission::EventsDemandView),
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
     * A run may set the period before beside its own.
     */
    #[\Override]
    public function comparesPeriods(): bool
    {
        return true;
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
     * It holds no personal data: an instructor's name is on every class page.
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
     * A past period tells nothing of a person.
     */
    #[\Override]
    public function pastDayClass(): ?VisibilityClass
    {
        return null;
    }

    /**
     * The total income over every event the query finds, in the organization's currency.
     *
     * @param  ReportQuery  $query  The period and the parameters.
     * @return array<string, list<Money>>
     */
    #[\Override]
    public function moneyTotals(ReportQuery $query): array
    {
        $amount = 0;
        $currency = null;
        foreach ($this->found($query) as $row) {
            $income = $row->cells[self::INCOME] ?? null;
            if ($income instanceof Money) {
                $amount += $income->amount;
                $currency = $income->currency;
            }
        }

        return $currency === null ? [] : [self::INCOME => [new Money($amount, $currency)]];
    }

    /**
     * A row for each event, by the start of its first meeting.
     *
     * @param  ReportQuery  $query  The period and the parameters.
     * @param  int  $limit  The most rows a run keeps.
     * @return list<ReportRowValues>
     */
    #[\Override]
    public function rows(ReportQuery $query, int $limit): array
    {
        return array_slice($this->found($query), 0, $limit + 1);
    }

    /**
     * Every row the query finds, in order.
     *
     * @param  ReportQuery  $query  The period and the parameters.
     * @return list<ReportRowValues>
     */
    private function found(ReportQuery $query): array
    {
        $counts = $this->counts($query);
        if ($counts === []) {
            return [];
        }
        /** @var array<int, Event> $events */
        $events = Event::query()->whereKey(array_keys($counts))->get()->keyBy('id')->all();
        $ordered = array_map(static fn (int $key): Event => $events[$key], array_keys($counts));
        $rules = $this->rules->of($ordered);
        $category = $query->parameter('categoryId');
        $categoryKey = $category === null ? null : EventCategory::query()->where('public_id', $category)->value('id');
        if ($category !== null) {
            $ordered = $categoryKey === null ? [] : array_values(array_filter($ordered, static fn (Event $event): bool => in_array((int) $categoryKey, $rules[$event->id]->categoryKeys, true)));
            if ($ordered === []) {
                return [];
            }
        }
        $categoryNames = $this->categoryNames($ordered, $rules);
        $instructors = $this->instructorsOf($ordered);
        $noShows = $this->noShows($ordered, $query->at);
        $income = $this->figures->feesCollected($ordered, true, $query->at);
        $currency = $this->settings->text(SystemSettings::ORGANIZATION_CURRENCY);
        $courseKeys = [];
        foreach ($ordered as $event) {
            $course = $rules[$event->id]->course;
            if ($course !== null) {
                $courseKeys[$course->key] = $course->key;
            }
        }
        $unmet = $this->demand->unmetAt($query->at, array_values($courseKeys));
        $rows = [];
        foreach ($ordered as $event) {
            $rule = $rules[$event->id];
            $count = $counts[$event->id];
            $canceled = $event->canceled_at !== null && $event->canceled_at->toDateTimeImmutable() <= $query->at;
            $rows[] = new ReportRowValues(null, [
                'event' => $rule->title,
                'day' => $this->days->dayOf($count['firstStart']),
                'course' => $rule->course?->name,
                'categories' => implode(', ', array_values(array_filter(array_map(static fn (int $key): ?string => $categoryNames[$key] ?? null, $rule->categoryKeys), static fn (?string $name): bool => $name !== null))),
                'instructors' => implode(', ', $instructors[$event->id] ?? []),
                'status' => ($canceled ? EventState::Canceled : EventState::Published)->value,
                'seats' => $rule->seats,
                'seatsTaken' => $count['taken'],
                'registrations' => $count['registrations'],
                'checkedIn' => $count['checkedIn'],
                'completed' => $count['completed'],
                'noShows' => $noShows[$event->id] ?? 0,
                self::INCOME => new Money($income[$event->id] ?? 0, $currency),
                'notMeetingDemand' => $rule->course === null ? null : ($unmet[$rule->course->key]['notMeetingDemand'] ?? false),
            ]);
        }

        return $rows;
    }

    /**
     * The events of the span the course and the instructor keep, with their counts at the query's moment,
     * by the start of their first meetings: in one statement.
     *
     * @param  ReportQuery  $query  The period and the parameters.
     * @return array<int, array{firstStart: \DateTimeImmutable, registrations: int, taken: int, checkedIn: int, completed: int}> By the events' row keys, in order.
     */
    private function counts(ReportQuery $query): array
    {
        $from = $this->days->momentOf(CarbonImmutable::parse($query->from)->subDay()->format('Y-m-d'))->format(self::MOMENT_FORMAT);
        $at = $query->atText();
        $sql = self::ROWS_START;
        $bindings = [$at, $at];
        $course = $query->parameter('courseId');
        if ($course !== null) {
            $sql .= self::OF_COURSE;
            $bindings[] = $course;
        }
        $instructor = $query->parameter('instructorPersonId');
        if ($instructor !== null) {
            $sql .= self::OF_INSTRUCTOR;
            $bindings[] = $instructor;
        }
        $sql .= "\n".self::ROWS_END;
        $bindings[] = $from;
        $bindings[] = $at;
        $counts = [];
        foreach ($this->connections->connection()->select($sql, $bindings) as $row) {
            /** @var object{id: int|string, first_start: string, registrations: int|string, taken: int|string, checked_in: int|string, completed: int|string} $row */
            $counts[(int) $row->id] = [
                'firstStart' => new \DateTimeImmutable($row->first_start),
                'registrations' => (int) $row->registrations,
                'taken' => (int) $row->taken,
                'checkedIn' => (int) $row->checked_in,
                'completed' => (int) $row->completed,
            ];
        }

        return $counts;
    }

    /**
     * The names of every category the events name, by row key, in one statement.
     *
     * @param  list<Event>  $events  The events.
     * @param  array<int, EventRuleSet>  $rules  Their rules, by row key.
     * @return array<int, string>
     */
    private function categoryNames(array $events, array $rules): array
    {
        $keys = [];
        foreach ($events as $event) {
            foreach ($rules[$event->id]->categoryKeys as $key) {
                $keys[$key] = $key;
            }
        }
        if ($keys === []) {
            return [];
        }
        $names = [];
        foreach (EventCategory::query()->whereKey(array_values($keys))->toBase()->get(['id', 'name'])->all() as $row) {
            /** @var object{id: int|string, name: string} $row */
            $names[(int) $row->id] = $row->name;
        }

        return $names;
    }

    /**
     * The display names of who teaches each event, by name, in one statement.
     *
     * @param  list<Event>  $events  The events.
     * @return array<int, list<string>> By the events' row keys.
     */
    private function instructorsOf(array $events): array
    {
        $names = [];
        $rows = $this->connections->connection()->table('event_instructors')->join('people', 'people.id', '=', 'event_instructors.person_id')
            ->whereIn('event_instructors.event_id', array_map(static fn (Event $event): int => $event->id, $events))
            ->orderBy('people.display_name')->orderBy('people.id')->get(['event_instructors.event_id', 'people.display_name'])->all();
        foreach ($rows as $row) {
            /** @var object{event_id: int|string, display_name: string} $row */
            $names[(int) $row->event_id][] = $row->display_name;
        }

        return $names;
    }

    /**
     * How many registrations attendance counts as no-shows, of each event whose attendance was submitted
     * by a moment, of the registrations made by then: in the few statements attendance reads for any
     * number.
     *
     * @param  list<Event>  $events  The events.
     * @param  \DateTimeImmutable  $at  The moment.
     * @return array<int, int> By the events' row keys; an event with none is left out.
     */
    private function noShows(array $events, \DateTimeImmutable $at): array
    {
        $submitted = array_values(array_map(static fn (Event $event): int => $event->id, array_filter($events, static fn (Event $event): bool => $event->attendance_submitted_at !== null && $event->attendance_submitted_at->toDateTimeImmutable() <= $at)));
        if ($submitted === []) {
            return [];
        }
        /** @var list<Registration> $registrations */
        $registrations = array_values(Registration::query()->whereIn('event_id', $submitted)->where('created_at', '<=', $at->format(self::MOMENT_FORMAT))->get()->all());
        $eventOf = [];
        foreach ($registrations as $registration) {
            $eventOf[$registration->id] = $registration->event_id;
        }
        $counts = [];
        foreach ($this->attendance->of($registrations) as $key => $answer) {
            if ($answer->attendance === Attendance::NoShow) {
                $counts[$eventOf[$key]] = ($counts[$eventOf[$key]] ?? 0) + 1;
            }
        }

        return $counts;
    }
}
