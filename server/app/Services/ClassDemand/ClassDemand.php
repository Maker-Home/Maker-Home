<?php

declare(strict_types=1);

namespace App\Services\ClassDemand;

use App\Contracts\SettingsReader;
use App\Enums\Certifications\CertificationState;
use App\Enums\ClassRequests\TimeOfDay;
use App\Enums\ClassRequests\Weekday;
use App\Http\Resources\Courses\CourseDemand;
use App\Models\Courses\Course;
use App\Services\Certifications\CertificationHoldings;
use App\Services\Certifications\CertificationStandings;
use App\Services\ClassRequests\ClassRequestReader;
use App\Services\Events\EventDays;
use App\Services\TeachingOffers\TeachingOfferTables;
use App\Support\ClassDemand\ClassDemandSettings;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * The one place where the demand for a course is worked out (docs/design.md EVT-18, EVT-20, REP-10,
 * CERT-8, P6): written once as SQL, so a page of courses, the list's filters and the queue all ask the
 * same rule, and nothing of it is stored.
 *
 * A coming class is the one {@see ClassRequestReader::comingClasses()} gives a course's next class by.
 * The people who want a course are each person with an open request for it and, while no class of it is
 * coming and the setting `classDemandCountsExpiring` is on, each holder due for renewal or expired, as
 * {@see CertificationStandings} decides it today, in a certification not deleted that the course
 * refreshes; a person counts once. It needs a teacher while
 * they are at or over the threshold and no class is coming. Its last classes that have started are its
 * published classes, not canceled and not private, whose first meeting has started, the latest first, as
 * many as the setting says; one began with a place still on the waiting list where a place joined by
 * the start of its first meeting had not ended by then. It is not meeting demand where as many of them
 * as the other setting says began so. The same rule is asked of a moment before now ({@see unmetAt()}):
 * the classes published, not canceled and started by then.
 *
 * Its open offers to teach are the offers for the course itself, and not for a class of it, that are not
 * accepted, declined or withdrawn (EVT-18).
 *
 * A page of courses is read in one statement, whatever the requests, the classes and the holders.
 */
final readonly class ClassDemand
{
    /** How a moment is handed to a query. */
    private const string MOMENT_FORMAT = 'Y-m-d H:i:s.uP';

    /**
     * @param  ClassRequestReader  $classes  The coming classes.
     * @param  CertificationStandings  $standings  The rule of a holding due for renewal or expired, as a condition of a query.
     * @param  CertificationHoldings  $holdings  The day today, as the certifications count it.
     * @param  EventDays  $days  The time now.
     * @param  SettingsReader  $settings  The threshold, how many classes are looked at, and whether expiring holders count.
     * @param  ConnectionResolverInterface  $connections  Reads the numbers. Its default connection is asked at each call.
     * @param  TeachingOfferTables  $offers  Whether the offers to teach are kept yet.
     */
    public function __construct(
        private ClassRequestReader $classes,
        private CertificationStandings $standings,
        private CertificationHoldings $holdings,
        private EventDays $days,
        private SettingsReader $settings,
        private ConnectionResolverInterface $connections,
        private TeachingOfferTables $offers,
    ) {}

    /**
     * The demand for each of some courses, in one statement.
     *
     * @param  list<Course>  $courses  The courses, saved.
     * @return array<int, CourseDemand> By the courses' row keys.
     */
    public function of(array $courses): array
    {
        $keys = array_values(array_unique(array_map(static fn (Course $course): int => $course->id, $courses)));
        if ($keys === []) {
            return [];
        }
        $demand = [];
        foreach ($this->demand($keys)->get() as $row) {
            $demand[(int) $row->id] = self::answer($row);
        }

        return $demand;
    }

    /**
     * Narrow a query of courses to those that need a teacher, or not, and that are meeting demand, or
     * not, by the same rule a course's demand gives, in the query itself so that its pages stay whole.
     *
     * @param  Builder<Course>  $courses  The query.
     * @param  ?bool  $needsTeacher  Only those that need one, or only those that do not; null for both.
     * @param  ?bool  $notMeetingDemand  Only those not meeting demand, or only those that are; null for both.
     */
    public function narrow(Builder $courses, ?bool $needsTeacher, ?bool $notMeetingDemand): void
    {
        if ($needsTeacher === null && $notMeetingDemand === null) {
            return;
        }
        $matching = $this->demand(null)->select('demand.id');
        if ($needsTeacher !== null) {
            $matching->whereRaw($needsTeacher ? 'demand.needs_teacher' : 'NOT demand.needs_teacher');
        }
        if ($notMeetingDemand !== null) {
            $matching->whereRaw($notMeetingDemand ? 'demand.not_meeting_demand' : 'NOT demand.not_meeting_demand');
        }
        $courses->whereIn('courses.id', $matching);
    }

    /**
     * Whether each of some courses, or every one, was meeting demand at a moment (REP-10), by the same
     * rule a course's demand gives now: of its last classes that had started by then, as many as the
     * setting says, how many began with a place still waiting, and whether that is as many as the other
     * setting says. The settings are read as they stand. In one statement.
     *
     * @param  \DateTimeImmutable  $at  The moment.
     * @param  ?list<int>  $keys  The courses' row keys; null for every course.
     * @return array<int, array{classesWaiting: int, notMeetingDemand: bool}> By the courses' row keys.
     */
    public function unmetAt(\DateTimeImmutable $at, ?array $keys = null): array
    {
        if ($keys === []) {
            return [];
        }
        $rows = $this->connections->connection()->table('courses')->select('courses.id', 'recent.recent_classes_waiting')
            ->selectRaw('(recent.recent_classes_waiting >= ?) AS not_meeting_demand', [$this->classesWaiting()])
            ->leftJoinLateral($this->recent($at), 'recent')
            ->when($keys !== null, static fn (QueryBuilder $some): QueryBuilder => $some->whereIn('courses.id', $keys ?? []))
            ->get()->all();
        $unmet = [];
        foreach ($rows as $row) {
            /** @var object{id: int|string, recent_classes_waiting: int|string, not_meeting_demand: bool} $row */
            $unmet[(int) $row->id] = ['classesWaiting' => (int) $row->recent_classes_waiting, 'notMeetingDemand' => (bool) $row->not_meeting_demand];
        }

        return $unmet;
    }

    /**
     * The courses not retired that need a teacher or are not meeting demand, by name, with since when, as
     * near as the records say: for a course that needs a teacher, the later of when its last class began
     * and its oldest open request, or when it was made where it has neither; for one not meeting demand,
     * when its last class began; for one that is both, the sooner.
     *
     * @param  ?string  $publicId  Only the course of this id; null for every one.
     * @return list<array{course: Course, since: \DateTimeImmutable}>
     */
    public function wanting(?string $publicId = null): array
    {
        $rows = $this->demand(null)->where(static fn (QueryBuilder $flagged): QueryBuilder => $flagged->whereRaw('demand.needs_teacher')->orWhereRaw('demand.not_meeting_demand'))
            ->whereNull('demand.retired_at')
            ->when($publicId !== null, static fn (QueryBuilder $one): QueryBuilder => $one->where('demand.public_id', $publicId))
            ->orderBy('demand.name')->orderBy('demand.id')->get()->all();
        if ($rows === []) {
            return [];
        }
        $courses = Course::query()->whereKey(array_map(static fn (\stdClass $row): int => (int) $row->id, $rows))->get()->keyBy('id');
        $wanting = [];
        foreach ($rows as $row) {
            $course = $courses->get((int) $row->id);
            if (! $course instanceof Course) {
                continue;
            }
            $made = $course->created_at->toDateTimeImmutable();
            $taught = self::moment($row->last_taught_at === null ? null : (string) $row->last_taught_at);
            $since = [];
            if ((bool) $row->needs_teacher) {
                $since[] = self::teacherNeededSince($row, $course);
            }
            if ((bool) $row->not_meeting_demand && $taught !== null) {
                $since[] = $taught;
            }
            $wanting[] = ['course' => $course, 'since' => $since === [] ? $made : min($since)];
        }

        return $wanting;
    }

    /**
     * The courses not retired that need a teacher (EVT-18), by name, with since when, as near as the
     * records say: the later of when its last class began and its oldest open request, or when it was made
     * where it has neither.
     *
     * @param  ?string  $publicId  Only the course of this id; null for every one.
     * @return list<array{course: Course, since: \DateTimeImmutable}>
     */
    public function needingTeacher(?string $publicId = null): array
    {
        $rows = $this->demand(null)->whereRaw('demand.needs_teacher')->whereNull('demand.retired_at')
            ->when($publicId !== null, static fn (QueryBuilder $one): QueryBuilder => $one->where('demand.public_id', $publicId))
            ->orderBy('demand.name')->orderBy('demand.id')->get()->all();
        if ($rows === []) {
            return [];
        }
        $courses = Course::query()->whereKey(array_map(static fn (\stdClass $row): int => (int) $row->id, $rows))->get()->keyBy('id');
        $needing = [];
        foreach ($rows as $row) {
            $course = $courses->get((int) $row->id);
            if ($course instanceof Course) {
                $needing[] = ['course' => $course, 'since' => self::teacherNeededSince($row, $course)];
            }
        }

        return $needing;
    }

    /**
     * Since when a course that needs a teacher has needed one, as near as the records say.
     *
     * @param  \stdClass  $row  The course's row of `demand`.
     * @param  Course  $course  The course.
     */
    private static function teacherNeededSince(\stdClass $row, Course $course): \DateTimeImmutable
    {
        $known = array_values(array_filter([
            self::moment($row->last_taught_at === null ? null : (string) $row->last_taught_at),
            self::moment($row->oldest_request_at === null ? null : (string) $row->oldest_request_at),
        ]));

        return $known === [] ? $course->created_at->toDateTimeImmutable() : max($known);
    }

    /**
     * The numbers of some courses, or of every one, with the two flags beside them, as a query whose rows
     * are `demand`.
     *
     * @param  ?list<int>  $keys  The courses' row keys; null for every course.
     */
    private function demand(?array $keys): QueryBuilder
    {
        $figures = $this->connections->connection()->table($this->figures($keys), 'figures')->select('figures.*')
            ->selectRaw('(figures.total >= ? AND NOT figures.coming) AS needs_teacher', [$this->settings->integer(ClassDemandSettings::THRESHOLD)])
            ->selectRaw('(figures.recent_classes_waiting >= ?) AS not_meeting_demand', [$this->classesWaiting()]);

        return $this->connections->connection()->table($figures, 'demand')->select('demand.*');
    }

    /**
     * How many of a course's last classes must have begun with a place still waiting for it not to be
     * meeting demand, as the setting stands.
     */
    private function classesWaiting(): int
    {
        return $this->settings->integer(ClassDemandSettings::CLASSES_WAITING);
    }

    /**
     * The numbers of some courses, or of every one, each a column of a row of `courses`.
     *
     * @param  ?list<int>  $keys  The courses' row keys; null for every course.
     */
    private function figures(?array $keys): QueryBuilder
    {
        $wanted = $this->connections->connection()->table($this->requests()->select('class_requests.person_id')->union($this->expiring()->select('certification_holdings.person_id')), 'wanted')->selectRaw('count(*)');
        $weekdays = $this->requests()->selectRaw(self::countsOf('weekdays', count(Weekday::cases())), self::bindings(Weekday::cases()));
        $times = $this->requests()->selectRaw(self::countsOf('times_of_day', count(TimeOfDay::cases())), self::bindings(TimeOfDay::cases()));
        $waitlist = $this->connections->connection()->table('event_waitlist_entries')->selectRaw('count(*)')->whereNull('event_waitlist_entries.ended_at')
            ->whereIn('event_waitlist_entries.event_id', $this->coming()->select('events.id'));

        return $this->connections->connection()->table('courses')
            ->select('courses.id', 'courses.public_id', 'courses.name', 'courses.retired_at')
            ->selectSub($this->coming()->selectRaw('count(*) > 0'), 'coming')
            ->selectSub($this->requests()->selectRaw('count(*)'), 'request_count')
            ->selectSub($this->requests()->selectRaw('min(class_requests.created_at)'), 'oldest_request_at')
            ->selectSub($this->expiring()->selectRaw('count(DISTINCT certification_holdings.person_id)'), 'expiring_count')
            ->selectSub($wanted, 'total')
            ->selectSub($weekdays, 'weekdays')
            ->selectSub($times, 'times_of_day')
            ->selectSub($waitlist, 'waitlist_count')
            ->addSelect('recent.recent_class_count', 'recent.recent_classes_waiting', 'recent.last_taught_at')
            ->when(
                $this->offers->areThere(),
                fn (QueryBuilder $counted): QueryBuilder => $counted->selectSub($this->connections->connection()->table('teaching_offers')->selectRaw('count(*)')
                    ->whereColumn('teaching_offers.course_id', 'courses.id')->whereNull('teaching_offers.event_id')->whereNull('teaching_offers.ended_at'), 'open_offer_count'),
                static fn (QueryBuilder $none): QueryBuilder => $none->selectRaw('0 AS open_offer_count'),
            )
            ->leftJoinLateral($this->recent($this->days->now()), 'recent')
            ->when($keys !== null, static fn (QueryBuilder $some): QueryBuilder => $some->whereIn('courses.id', $keys ?? []));
    }

    /**
     * The open requests for the course of the row.
     */
    private function requests(): QueryBuilder
    {
        return $this->connections->connection()->table('class_requests')->whereColumn('class_requests.course_id', 'courses.id')->whereNull('class_requests.ended_at');
    }

    /**
     * The holdings due for renewal or expired today in a certification not deleted that the course of the
     * row refreshes, while no class of it is coming; none while the setting that counts them is off, so the
     * statement keeps its shape either way.
     */
    private function expiring(): QueryBuilder
    {
        $today = $this->holdings->today();
        [$due, $dueBindings] = $this->standings->condition(CertificationState::DueForRenewal, $today);
        [$expired, $expiredBindings] = $this->standings->condition(CertificationState::Expired, $today);

        return $this->connections->connection()->table('certification_holdings')
            ->join('certifications', 'certifications.id', '=', 'certification_holdings.certification_id')
            ->whereColumn('certifications.refresher_course_id', 'courses.id')
            ->whereNull('certifications.retired_at')
            ->whereRaw("({$due} OR {$expired})", [...$dueBindings, ...$expiredBindings])
            ->whereNotExists($this->coming())
            ->when(! $this->settings->boolean(ClassDemandSettings::COUNTS_EXPIRING), static fn (QueryBuilder $none): QueryBuilder => $none->whereRaw('false'));
    }

    /**
     * The coming classes of the course of the row.
     */
    private function coming(): QueryBuilder
    {
        return $this->classes->comingClasses()->whereColumn('events.course_id', 'courses.id')->toBase();
    }

    /**
     * Of the last classes of the course of the row that had started by a moment, how many are looked at,
     * how many began with a place still on the waiting list, and when the last began: the classes
     * published by then, not canceled by then and not private, whose first meeting had started by then.
     * A class published, canceled or started after the moment is as it was then.
     *
     * @param  \DateTimeImmutable  $at  The moment.
     */
    private function recent(\DateTimeImmutable $at): QueryBuilder
    {
        $moment = $at->format(self::MOMENT_FORMAT);
        $last = $this->connections->connection()->table('events')
            ->join('event_meetings', 'event_meetings.event_id', '=', 'events.id')
            ->whereColumn('events.course_id', 'courses.id')
            ->whereNotNull('events.published_at')->where('events.published_at', '<=', $moment)
            ->where(static fn (QueryBuilder $standing): QueryBuilder => $standing->whereNull('events.canceled_at')->orWhere('events.canceled_at', '>', $moment))
            ->where('events.private', false)
            ->groupBy('events.id')
            ->havingRaw('min(event_meetings.starts_at) <= ?', [$moment])
            ->select('events.id')->selectRaw('min(event_meetings.starts_at) AS first_start')
            ->orderByRaw('min(event_meetings.starts_at) DESC')->orderByDesc('events.id')
            ->limit($this->settings->integer(ClassDemandSettings::CLASSES));

        return $this->connections->connection()->table($last, 'last_classes')
            ->selectRaw('count(*) AS recent_class_count')
            ->selectRaw('count(*) FILTER (WHERE EXISTS (SELECT 1 FROM event_waitlist_entries waiting WHERE waiting.event_id = last_classes.id AND waiting.created_at <= last_classes.first_start AND (waiting.ended_at IS NULL OR waiting.ended_at > last_classes.first_start))) AS recent_classes_waiting')
            ->selectRaw('max(last_classes.first_start) AS last_taught_at');
    }

    /**
     * The SQL of a JSON object of how many requests named each of some values of a column, one that named
     * none counted for every one: for each value, its key and its pattern are bound ({@see bindings()}).
     *
     * @param  'weekdays'|'times_of_day'  $column  The column, its values joined by commas.
     * @param  int  $values  How many values there are.
     * @return literal-string
     */
    private static function countsOf(string $column, int $values): string
    {
        $pair = $column === 'weekdays'
            ? "CAST(? AS text), count(*) FILTER (WHERE class_requests.weekdays = '' OR (',' || class_requests.weekdays || ',') LIKE ?)"
            : "CAST(? AS text), count(*) FILTER (WHERE class_requests.times_of_day = '' OR (',' || class_requests.times_of_day || ',') LIKE ?)";

        return 'json_build_object('.implode(', ', array_fill(0, $values, $pair)).')';
    }

    /**
     * What {@see countsOf()} binds: for each value, its key and its pattern.
     *
     * @param  list<\BackedEnum>  $values  The values.
     * @return list<string>
     */
    private static function bindings(array $values): array
    {
        $bindings = [];
        foreach ($values as $value) {
            $bindings[] = (string) $value->value;
            $bindings[] = '%,'.$value->value.',%';
        }

        return $bindings;
    }

    /**
     * One row of the numbers as the API gives it.
     *
     * @param  \stdClass  $row  The row of `demand`: each number, the two objects of counts as text, the last start, and the two flags.
     */
    private static function answer(\stdClass $row): CourseDemand
    {
        return new CourseDemand(
            (int) $row->total,
            (int) $row->request_count,
            (int) $row->expiring_count,
            self::counts((string) $row->weekdays),
            self::counts((string) $row->times_of_day),
            (int) $row->waitlist_count,
            (int) $row->recent_class_count,
            (int) $row->recent_classes_waiting,
            self::moment($row->last_taught_at === null ? null : (string) $row->last_taught_at),
            (int) $row->open_offer_count,
            (bool) $row->needs_teacher,
            (bool) $row->not_meeting_demand,
        );
    }

    /**
     * The counts of a JSON object the query gave.
     *
     * @param  string  $json  The object, as text.
     * @return array<string, int>
     */
    private static function counts(string $json): array
    {
        $decoded = json_decode($json, true, 2, JSON_THROW_ON_ERROR);
        $counts = [];
        foreach (is_array($decoded) ? $decoded : [] as $key => $count) {
            $counts[(string) $key] = is_int($count) ? $count : 0;
        }

        return $counts;
    }

    /**
     * A moment the query gave; null for none.
     *
     * @param  ?string  $value  The moment, as text; null for none.
     */
    private static function moment(?string $value): ?\DateTimeImmutable
    {
        return $value === null ? null : CarbonImmutable::parse($value)->toDateTimeImmutable();
    }
}
