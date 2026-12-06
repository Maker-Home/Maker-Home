<?php

declare(strict_types=1);

namespace App\Services\Reports\Events;

use App\Contracts\Reports\ReportDefinition;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\ClassReviews\ClassReviewQuestionType;
use App\Enums\Reports\ReportColumnType;
use App\Enums\Reports\ReportPeriodType;
use App\Models\Events\Event;
use App\Services\Events\EventRules;
use App\Services\Memberships\MembershipDays;
use App\Support\ClassReviews\ClassReviewSettings;
use App\Support\Memberships\Money;
use App\Support\Reports\ReportColumn;
use App\Support\Reports\ReportNumber;
use App\Support\Reports\ReportParameter;
use App\Support\Reports\ReportQuery;
use App\Support\Reports\ReportRowValues;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * What the reviews of each class say (docs/design.md EVT-47, REP-4, REP-9): a row for each class whose
 * reviews were asked in the period, as its attendance was handed in, by the moment the run is for. It gives
 * the class, its day, its course and its instructors as every class page shows them, how many were checked
 * in, asked and answered by then, and for each question of the organization's questions as they stand now
 * the mean of a scale to one decimal or the share of Yes as a whole percent, of the answers given by then. It
 * may be narrowed to a course or an instructor, grouped by either, and set beside the period before.
 *
 * A row is about a class and names nobody but its instructors, whom every class page names, so it holds no
 * personal data. A run reads the same few statements however many classes the period holds.
 */
final readonly class ClassReviewsReport implements ReportDefinition
{
    /**
     * The classes and their counts: each class with a review asked in the period, its reviews asked and
     * answered by the moment, and the registrations checked in by then. Its bindings, in order: the moment
     * twice, the span's start and the moment, then any parameter's.
     */
    private const string ROWS = <<<'SQL'
        SELECT class_reviews.event_id, min(class_reviews.created_at) AS asked_at, count(*) AS asked,
            count(*) FILTER (WHERE class_reviews.answered_at <= ?) AS answered,
            (SELECT count(DISTINCT came.event_registration_id) FROM event_check_ins came
                JOIN event_meetings meeting ON meeting.id = came.event_meeting_id
                WHERE meeting.event_id = class_reviews.event_id AND came.checked_in_at IS NOT NULL AND came.checked_in_at <= ?) AS checked_in
        FROM class_reviews
        WHERE class_reviews.created_at > ? AND class_reviews.created_at <= ?
        SQL;

    /** The figures of each question of each class, of the answers given by the moment. Its bindings: the moment. */
    private const string FIGURES = <<<'SQL'
        SELECT class_reviews.event_id, question.key, avg(question.rating) AS mean, count(question.rating) AS rated,
            count(*) FILTER (WHERE question.yes) AS yes, count(question.yes) AS said
        FROM class_review_questions question JOIN class_reviews ON class_reviews.id = question.class_review_id
        WHERE class_reviews.answered_at <= ? AND class_reviews.event_id IN (%s)
        GROUP BY class_reviews.event_id, question.key
        SQL;

    /** The condition of one course. */
    private const string OF_COURSE = ' AND class_reviews.course_id = (SELECT courses.id FROM courses WHERE courses.public_id = ?)';

    /** The condition of one instructor. */
    private const string OF_INSTRUCTOR = ' AND EXISTS (SELECT 1 FROM event_instructors teaching JOIN people ON people.id = teaching.person_id WHERE teaching.event_id = class_reviews.event_id AND people.public_id = ?)';

    /**
     * @param  MembershipDays  $days  Where the span starts and each class's day.
     * @param  ConnectionResolverInterface  $connections  Reads the classes and their figures. Its default connection is asked at each call.
     * @param  EventRules  $rules  Each class's title and course.
     * @param  SettingsReader  $settings  The organization's questions.
     */
    public function __construct(
        private MembershipDays $days,
        private ConnectionResolverInterface $connections,
        private EventRules $rules,
        private SettingsReader $settings,
    ) {}

    /**
     * Its key.
     */
    #[\Override]
    public function key(): string
    {
        return 'classReviews';
    }

    /**
     * Its name.
     */
    #[\Override]
    public function name(): string
    {
        return 'Class reviews';
    }

    /**
     * What it shows.
     */
    #[\Override]
    public function description(): string
    {
        return 'For each class whose reviews were asked in the period, how many came, were asked and answered, and what the answers say to each question.';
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
            new ReportNumber('Class', 'Each class whose reviews were asked in the period, as its attendance was handed in.'),
            new ReportNumber('Day', 'The day its first meeting started.'),
            new ReportNumber('Course', 'The course it teaches, named as it is now.'),
            new ReportNumber('Instructors', 'Who teaches it now, by display name.'),
            new ReportNumber('Checked in', 'The registrations checked in at one meeting or more by the end of the period.'),
            new ReportNumber('Asked', 'The reviews asked: one for each registration confirmed and checked in when attendance was handed in.'),
            new ReportNumber('Answered', 'The reviews answered by the end of the period.'),
            new ReportNumber('A question on a scale', 'The mean of the ratings given, from 1 for Poor to 5 for Excellent, to one decimal. Empty where nobody rated it.'),
            new ReportNumber('A Yes or No question', 'The share of the answers that said Yes, as a whole percent. Empty where nobody answered it.'),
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
            new ReportParameter('instructorPersonId', 'Only the classes this person teaches, by their id.'),
        ];
    }

    /**
     * Its columns: the class's, then one for each question of a scale or of Yes or No that the organization
     * asks now, in its order.
     *
     * @return list<ReportColumn>
     */
    #[\Override]
    public function columns(): array
    {
        $columns = [
            new ReportColumn('class', 'Class', ReportColumnType::Text),
            new ReportColumn('day', 'Day', ReportColumnType::Date),
            new ReportColumn('course', 'Course', ReportColumnType::Text),
            new ReportColumn('instructors', 'Instructors', ReportColumnType::Text),
            new ReportColumn('checkedIn', 'Checked in', ReportColumnType::Integer, totaled: true),
            new ReportColumn('asked', 'Asked', ReportColumnType::Integer, totaled: true),
            new ReportColumn('answered', 'Answered', ReportColumnType::Integer, totaled: true),
        ];
        foreach ($this->questions() as $question) {
            $columns[] = new ReportColumn(self::columnOf($question['key']), $question['text'], $question['type'] === ClassReviewQuestionType::Scale ? ReportColumnType::Text : ReportColumnType::Integer);
        }

        return $columns;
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
     * The permission that reads every review.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return [Permission::EventsClassReviewView];
    }

    /**
     * It holds no personal data: an instructor's name is on every class page, and no row names who wrote.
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
     * No row is about a person.
     */
    #[\Override]
    public function rowClass(): ?VisibilityClass
    {
        return null;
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
     * It counts no money.
     *
     * @param  ReportQuery  $query  The period and the parameters.
     * @return array<string, list<Money>>
     */
    #[\Override]
    public function moneyTotals(ReportQuery $query): array
    {
        return [];
    }

    /**
     * A row for each class, by when its reviews were asked.
     *
     * @param  ReportQuery  $query  The period and the parameters.
     * @param  int  $limit  The most rows a run keeps.
     * @return list<ReportRowValues>
     */
    #[\Override]
    public function rows(ReportQuery $query, int $limit): array
    {
        $at = $query->atText();
        $from = $this->days->momentOf(CarbonImmutable::parse($query->from)->subDay()->format('Y-m-d'))->format('Y-m-d H:i:s.uP');
        $sql = self::ROWS;
        $bindings = [$at, $at, $from, $at];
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
        $sql .= "\nGROUP BY class_reviews.event_id ORDER BY min(class_reviews.created_at), class_reviews.event_id LIMIT ".($limit + 1);
        $counts = [];
        foreach ($this->connections->connection()->select($sql, $bindings) as $row) {
            /** @var object{event_id: int|string, asked: int|string, answered: int|string, checked_in: int|string} $row */
            $counts[(int) $row->event_id] = ['asked' => (int) $row->asked, 'answered' => (int) $row->answered, 'checkedIn' => (int) $row->checked_in];
        }
        if ($counts === []) {
            return [];
        }
        $figures = $this->figuresOf(array_keys($counts), $at);
        /** @var array<int, Event> $events */
        $events = Event::query()->whereKey(array_keys($counts))->get()->keyBy('id')->all();
        $ordered = array_map(static fn (int $key): Event => $events[$key], array_keys($counts));
        $rules = $this->rules->of($ordered);
        $instructors = $this->instructorsOf(array_keys($counts));
        $starts = $this->firstStartsOf(array_keys($counts));
        $questions = $this->questions();
        $rows = [];
        foreach ($ordered as $event) {
            $cells = [
                'class' => $rules[$event->id]->title,
                'day' => isset($starts[$event->id]) ? $this->days->dayOf($starts[$event->id]) : null,
                'course' => $rules[$event->id]->course?->name,
                'instructors' => implode(', ', $instructors[$event->id] ?? []),
                'checkedIn' => $counts[$event->id]['checkedIn'],
                'asked' => $counts[$event->id]['asked'],
                'answered' => $counts[$event->id]['answered'],
            ];
            foreach ($questions as $question) {
                $figure = $figures[$event->id][$question['key']] ?? null;
                $cells[self::columnOf($question['key'])] = match (true) {
                    $figure === null => null,
                    $question['type'] === ClassReviewQuestionType::Scale => $figure['rated'] === 0 ? null : number_format($figure['mean'], 1),
                    default => $figure['said'] === 0 ? null : (int) round($figure['yes'] * 100 / $figure['said']),
                };
            }
            $rows[] = new ReportRowValues(null, $cells);
        }

        return $rows;
    }

    /**
     * The key of the column of a question.
     *
     * @param  string  $key  The question's key.
     */
    public static function columnOf(string $key): string
    {
        return 'answer'.ucfirst($key);
    }

    /**
     * The organization's questions of a scale or of Yes or No, as they stand now.
     *
     * @return list<array{key: string, text: string, type: ClassReviewQuestionType}>
     */
    private function questions(): array
    {
        return array_values(array_filter(
            ClassReviewSettings::questions($this->settings->structured(ClassReviewSettings::QUESTIONS)),
            static fn (array $question): bool => $question['type'] !== ClassReviewQuestionType::Text,
        ));
    }

    /**
     * What the answers given by a moment say to each question of each class, in one statement.
     *
     * @param  list<int>  $eventKeys  The classes' row keys.
     * @param  string  $at  The moment, as a query takes it.
     * @return array<int, array<string, array{mean: float, rated: int, yes: int, said: int}>> By class, then by the question's key.
     */
    private function figuresOf(array $eventKeys, string $at): array
    {
        $figures = [];
        $sql = sprintf(self::FIGURES, implode(', ', array_fill(0, count($eventKeys), '?')));
        foreach ($this->connections->connection()->select($sql, [$at, ...$eventKeys]) as $row) {
            /** @var object{event_id: int|string, key: string, mean: float|string|null, rated: int|string, yes: int|string, said: int|string} $row */
            $figures[(int) $row->event_id][$row->key] = ['mean' => (float) ($row->mean ?? 0), 'rated' => (int) $row->rated, 'yes' => (int) $row->yes, 'said' => (int) $row->said];
        }

        return $figures;
    }

    /**
     * The display names of who teaches each class, by name, in one statement.
     *
     * @param  list<int>  $eventKeys  The classes' row keys.
     * @return array<int, list<string>> By the classes' row keys.
     */
    private function instructorsOf(array $eventKeys): array
    {
        $names = [];
        $rows = $this->connections->connection()->table('event_instructors')->join('people', 'people.id', '=', 'event_instructors.person_id')
            ->whereIn('event_instructors.event_id', $eventKeys)->orderBy('people.display_name')->orderBy('people.id')->get(['event_instructors.event_id', 'people.display_name'])->all();
        foreach ($rows as $row) {
            /** @var object{event_id: int|string, display_name: string} $row */
            $names[(int) $row->event_id][] = $row->display_name;
        }

        return $names;
    }

    /**
     * When each class's first meeting started, in one statement.
     *
     * @param  list<int>  $eventKeys  The classes' row keys.
     * @return array<int, \DateTimeImmutable> By the classes' row keys; one with no meeting is left out.
     */
    private function firstStartsOf(array $eventKeys): array
    {
        $starts = [];
        foreach ($this->connections->connection()->table('event_meetings')->whereIn('event_id', $eventKeys)->groupBy('event_id')->selectRaw('event_id, min(starts_at) AS first_start')->get()->all() as $row) {
            /** @var object{event_id: int|string, first_start: string} $row */
            $starts[(int) $row->event_id] = new \DateTimeImmutable($row->first_start);
        }

        return $starts;
    }
}
