<?php

declare(strict_types=1);

namespace App\Services\Reports\Lists;

use App\Contracts\Events\EventCategoryRepository;
use App\Contracts\People\PersonRepository;
use App\Contracts\Reports\ListReport;
use App\Contracts\Reports\SortedReport;
use App\Contracts\Reports\WholeReport;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Courses\CourseSort;
use App\Enums\Reports\ReportColumnType;
use App\Enums\Reports\ReportPeriodType;
use App\Http\Requests\Courses\ListCoursesRequest;
use App\Http\Requests\RetiredFilter;
use App\Models\Courses\Course;
use App\Services\ClassDemand\ClassDemand;
use App\Services\ClassRequests\LastClasses;
use App\Services\ClassRequests\NextClasses;
use App\Services\Courses\CourseResources;
use App\Services\Courses\Courses;
use App\Services\Events\PricingLevels;
use App\Support\Events\PricingLevelDetails;
use App\Support\Memberships\Money;
use App\Support\Reports\ReportColumn;
use App\Support\Reports\ReportNumber;
use App\Support\Reports\ReportParameter;
use App\Support\Reports\ReportQuery;
use App\Support\Reports\ReportRowValues;
use App\Support\Reports\ReportSort;

/**
 * The list of courses, declared as a report (docs/design.md REP-3, ADM-1, EVT-17), so it can be saved as
 * a view, exported and sent on a schedule: every course that is on file by the end of a day, those not retired or the retired ones alone,
 * by name, or in another of the list's orders, under the filters of the list `listCourses` by the same names. It reads its rows through the
 * list's own query ({@see Courses::listQuery()}), each value checked by the list's own rules, and each
 * value from what the list's answer reads it from ({@see CourseResources::courses()}): the prices, the
 * length and the seats from the course, its last class and its next class as the list works them out, and its demand by the
 * same rule the list's filters keep to, so whether it needs a teacher is as the list says now. It needs
 * the permission that views courses, and holds no personal data: a row is about a course and names nobody.
 *
 * The filters on demand are taken only from a reader of every course's demand, as the list takes them,
 * and the demand's two columns are given only to such a reader. The filter on a person's list of courses
 * they teach asks the permission that shows every course's instructors: a report is kept, shared and sent,
 * so it is never given the list's exception for the caller's own person. A member reaches the courses of
 * their own audience alone, and the list gives them those alone; the report is run only by a caller who
 * holds the permission for every course ({@see WholeReport}).
 */
final readonly class CourseListReport implements ListReport, SortedReport, WholeReport
{
    /** How many courses are read at once. */
    private const int BATCH = 500;

    /**
     * @param  Courses  $courses  The list's own query.
     * @param  NextClasses  $next  Each course's next class, as the list gives it.
     * @param  LastClasses  $last  Each course's last class, as the list gives it.
     * @param  ClassDemand  $demand  Each course's demand, as the list gives it.
     * @param  PersonRepository  $people  The person a filter names.
     * @param  ListFilters  $filters  Checks the filters by the list's own rules.
     * @param  PricingLevels  $levels  Each course's pricing levels.
     * @param  EventCategoryRepository  $categories  The category a filter names.
     */
    public function __construct(
        private Courses $courses,
        private NextClasses $next,
        private LastClasses $last,
        private ClassDemand $demand,
        private PersonRepository $people,
        private ListFilters $filters,
        private PricingLevels $levels,
        private EventCategoryRepository $categories,
    ) {}

    /**
     * Its key.
     */
    #[\Override]
    public function key(): string
    {
        return 'courseList';
    }

    /**
     * Its name.
     */
    #[\Override]
    public function name(): string
    {
        return 'Courses';
    }

    /**
     * What it shows.
     */
    #[\Override]
    public function description(): string
    {
        return 'Every course not retired on file by the end of a day, with its prices, its length, its seats, when it was last offered and its next class. Each course\'s last and next class and its demand are shown as they are now, even for a past day.';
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
            new ReportNumber('Duration', 'How long a class of it runs, in minutes, a part of a minute counted as a whole one; empty where it is not set.'),
            new ReportNumber('Last offered', 'When its last class that has started began; empty for a course never offered.'),
            new ReportNumber('Next class', 'When its next class coming starts; empty for a course with none.'),
            new ReportNumber('Needs a teacher', 'Its demand has reached the number the setting says, and no class of it is coming.'),
            new ReportNumber('Not meeting demand', 'Of its last classes, as many as the setting says began with a place still waiting.'),
        ];
    }

    /**
     * The filters of the list of courses, by their names there.
     *
     * @return list<ReportParameter>
     */
    #[\Override]
    public function parameters(): array
    {
        return [
            new ReportParameter('search', 'Only the courses whose name holds every word, case ignored.'),
            new ReportParameter('scheduled', 'Only the courses with a class coming, with true; only those with none, with false.', ['true', 'false']),
            new ReportParameter('needsTeacher', 'Only the courses that need a teacher, with true; only those that do not, with false.', ['true', 'false'], asks: Permission::EventsDemandView),
            new ReportParameter('notMeetingDemand', 'Only the courses not meeting demand, with true; only those that are, with false.', ['true', 'false'], asks: Permission::EventsDemandView),
            new ReportParameter('needsMoreInstructors', 'Only the courses that need more instructors, with true; only those that do not, with false.', ['true', 'false']),
            new ReportParameter(RetiredFilter::FIELD, 'Only the courses retired, with true; only those not retired, with false or left out.', ['true', 'false']),
            new ReportParameter('instructorId', 'Only the courses this person is on the list of instructors of, by their id.', asks: Permission::EventsCourseInstructorView),
            new ReportParameter('categoryId', 'Only the courses that name this category, by its id.'),
        ];
    }

    /**
     * The orders of the list of courses, none of them on anything of a person.
     *
     * @return list<ReportSort>
     */
    #[\Override]
    public function sorts(): array
    {
        return array_map(static fn (CourseSort $sort): ReportSort => new ReportSort($sort->value), CourseSort::cases());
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
            new ReportColumn('name', 'Name', ReportColumnType::Text),
            new ReportColumn('pricingLevels', 'Pricing levels', ReportColumnType::Integer),
            new ReportColumn('memberPrice', 'A member\'s price', ReportColumnType::Money),
            new ReportColumn('nonmemberPrice', 'A nonmember\'s price', ReportColumnType::Money),
            new ReportColumn('materialsFee', 'Materials fee', ReportColumnType::Money),
            new ReportColumn('durationMinutes', 'Duration', ReportColumnType::Integer),
            new ReportColumn('seats', 'Seats', ReportColumnType::Integer),
            new ReportColumn('lastClassAt', 'Last offered', ReportColumnType::Text),
            new ReportColumn('nextClassAt', 'Next class', ReportColumnType::Text),
            new ReportColumn('needsTeacher', 'Needs a teacher', ReportColumnType::Boolean, shownWith: Permission::EventsDemandView),
            new ReportColumn('notMeetingDemand', 'Not meeting demand', ReportColumnType::Boolean, shownWith: Permission::EventsDemandView),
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
     * The permission that views courses.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return [Permission::EventsCourseView];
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
     * Its list's operation asks nothing for everyone beside the report's own permission.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function listPermissions(): array
    {
        return [];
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
     * A past day tells when each course was made, which the list shows already.
     */
    #[\Override]
    public function pastDayClass(): ?VisibilityClass
    {
        return null;
    }

    /**
     * Its money is not totaled: a price is not a sum.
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
     * The courses not retired on file at the query's moment that the list's filters keep, in the list's
     * order asked, by name where none is, read a batch at a time, each batch's last and next classes and
     * demand read together. A filter the list
     * would refuse finds none, and a person or a category not on file finds none, as the list does.
     *
     * @param  ReportQuery  $query  The day, and the list's filters.
     * @param  int  $limit  The most rows a run keeps.
     * @return list<ReportRowValues>
     */
    #[\Override]
    public function rows(ReportQuery $query, int $limit): array
    {
        if (! $this->filters->accepts(new ListCoursesRequest, $query->sort === null ? $query->parameters : [...$query->parameters, 'sort' => $query->sort])) {
            return [];
        }
        $instructorId = $query->parameter('instructorId');
        $instructor = $instructorId === null ? null : $this->people->find($instructorId);
        if ($instructorId !== null && $instructor === null) {
            return [];
        }
        $categoryId = $query->parameter('categoryId');
        $category = $categoryId === null ? null : $this->categories->find($categoryId);
        if ($categoryId !== null && $category === null) {
            return [];
        }
        $search = $query->parameter('search');
        $words = $search === null ? [] : preg_split('/\s+/u', trim($search), -1, PREG_SPLIT_NO_EMPTY);
        $courses = $this->courses->listQuery(
            null,
            self::flag($query->parameter('scheduled')),
            self::flag($query->parameter('needsTeacher')),
            self::flag($query->parameter('notMeetingDemand')),
            self::flag($query->parameter('needsMoreInstructors')),
            $instructor?->id,
            $words === false ? [] : $words,
            $query->sort === null ? CourseSort::Name : CourseSort::from($query->sort),
            $query->parameter(RetiredFilter::FIELD) === 'true',
            $category?->key,
        )->where('courses.created_at', '<=', $query->atText());
        $rows = [];
        foreach ($courses->lazy(self::BATCH)->chunk(self::BATCH) as $chunk) {
            /** @var list<Course> $batch */
            $batch = array_values($chunk->all());
            $next = $this->next->of($batch);
            $last = $this->last->of($batch);
            $demand = $this->demand->of($batch);
            $levels = $this->levels->ofCourses(array_map(static fn (Course $course): int => $course->id, $batch));
            foreach ($batch as $course) {
                // The prices are its first level's, which is its only one where it offers one (EVT-43).
                $offered = array_values(array_filter($levels[$course->id], static fn (PricingLevelDetails $level): bool => ! $level->retired));
                $rows[] = new ReportRowValues(null, [
                    'name' => $course->name,
                    'pricingLevels' => count($offered),
                    'memberPrice' => ($offered[0] ?? null)?->memberPrice,
                    'nonmemberPrice' => ($offered[0] ?? null)?->nonmemberPrice,
                    'materialsFee' => ($offered[0] ?? null)?->materialsFee,
                    'durationMinutes' => self::minutes($course->lengthSeconds()),
                    'seats' => $course->seats,
                    'lastClassAt' => self::moment($last[$course->id]->startsAt ?? null),
                    'nextClassAt' => self::moment($next[$course->id]->startsAt ?? null),
                    'needsTeacher' => $demand[$course->id]->needsTeacher ?? null,
                    'notMeetingDemand' => $demand[$course->id]->notMeetingDemand ?? null,
                ]);
                if (count($rows) > $limit) {
                    return $rows;
                }
            }
        }

        return $rows;
    }

    /**
     * A length in whole minutes, a part of a minute counted as one; null for none.
     *
     * @param  ?int  $seconds  The length, in seconds.
     */
    private static function minutes(?int $seconds): ?int
    {
        return $seconds === null ? null : intdiv($seconds + 59, 60);
    }

    /**
     * A filter of true or false, already accepted; null where it was left out.
     *
     * @param  ?string  $value  The value.
     */
    private static function flag(?string $value): ?bool
    {
        return $value === null ? null : $value === 'true';
    }

    /**
     * A moment as a cell writes it, in UTC; null for none.
     *
     * @param  ?\DateTimeInterface  $moment  The moment.
     */
    private static function moment(?\DateTimeInterface $moment): ?string
    {
        return $moment === null ? null : \DateTimeImmutable::createFromInterface($moment)->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z');
    }
}
