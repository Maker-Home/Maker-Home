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
use App\Models\ClassReviews\ClassReview;
use App\Models\ClassReviews\ClassReviewQuestion;
use App\Models\Courses\Course;
use App\Models\Events\Event;
use App\Models\People\Person;
use App\Models\Registrations\Registration;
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
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * Each class review answered in a period, with its answers and words (docs/design.md EVT-47, REP-4, REP-7): a
 * row for each review answered in the period, by the moment the run is for, newest answered last. It gives
 * the class, its day and its course, whether the person lets the organization quote their words, the answer to
 * each of the organization's questions as they stand now, by key, and who wrote it, a column shown only to a
 * reader who may view every person. It may be narrowed to a course, an instructor, or the reviews whose words
 * may be quoted, or those whose may not.
 *
 * A row holds a person's words, and names them for such a reader, so the report holds personal data, and a
 * schedule or a key that sends it asks the permission to export it (REP-7). Its rows name no person to the
 * engine, so a reader who may not see the person still reads the words, without the name. A run reads the
 * same few statements however many reviews the period holds.
 */
final readonly class ClassReviewCommentsReport implements ReportDefinition
{
    /**
     * @param  MembershipDays  $days  Where the span starts and each class's day.
     * @param  EventRules  $rules  Each class's title.
     * @param  SettingsReader  $settings  The organization's questions.
     */
    public function __construct(
        private MembershipDays $days,
        private EventRules $rules,
        private SettingsReader $settings,
    ) {}

    /**
     * Its key.
     */
    #[\Override]
    public function key(): string
    {
        return 'classReviewComments';
    }

    /**
     * Its name.
     */
    #[\Override]
    public function name(): string
    {
        return 'Review comments';
    }

    /**
     * What it shows.
     */
    #[\Override]
    public function description(): string
    {
        return 'Each class review answered in the period, with its answers and words, whether it may be quoted, and who wrote it.';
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
            new ReportNumber('Review', 'Each class review answered in the period.'),
            new ReportNumber('Class', 'The class it is about, and the day its first meeting started.'),
            new ReportNumber('Course', 'The course the class teaches, named as it is now.'),
            new ReportNumber('Written by', 'Who wrote it, by display name. Shown only to a reader who may view every person.'),
            new ReportNumber('May be quoted', 'Whether the person lets the organization quote their words on its website and in its publicity, as it stands now. A review whose person did not answer, or withdrew it, may not be quoted.'),
            new ReportNumber('An answer', 'The rating given to a question on a scale, from 1 for Poor to 5 for Excellent; Yes or No; or the words written. Empty for a question left out, or not asked of that review.'),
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
            new ReportParameter('courseId', 'Only the reviews of this course\'s classes, by its id.'),
            new ReportParameter('instructorPersonId', 'Only the reviews of the classes this person teaches, by their id.'),
            new ReportParameter('quotable', 'Only the reviews that may be quoted, yes, or only those that may not, no.', ['yes', 'no']),
        ];
    }

    /**
     * Its columns: the review's, then one for each of the questions the organization asks now, in its order.
     *
     * @return list<ReportColumn>
     */
    #[\Override]
    public function columns(): array
    {
        $columns = [
            new ReportColumn('answered', 'Answered', ReportColumnType::Date),
            new ReportColumn('class', 'Class', ReportColumnType::Text),
            new ReportColumn('day', 'Day', ReportColumnType::Date),
            new ReportColumn('course', 'Course', ReportColumnType::Text),
            new ReportColumn('writtenBy', 'Written by', ReportColumnType::Text, shownWith: Permission::MembersPersonView),
            new ReportColumn('quotable', 'May be quoted', ReportColumnType::Boolean),
        ];
        foreach (ClassReviewSettings::questions($this->settings->structured(ClassReviewSettings::QUESTIONS)) as $question) {
            $columns[] = new ReportColumn(ClassReviewsReport::columnOf($question['key']), $question['text'], match ($question['type']) {
                ClassReviewQuestionType::Scale => ReportColumnType::Integer,
                ClassReviewQuestionType::YesNo => ReportColumnType::Boolean,
                ClassReviewQuestionType::Text => ReportColumnType::Text,
            });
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
     * Its rows are words, which no period before is set beside.
     */
    #[\Override]
    public function comparesPeriods(): bool
    {
        return false;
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
     * It holds personal data: what each person wrote, and for a reader who may view every person, who wrote it.
     */
    #[\Override]
    public function holdsPersonalData(): bool
    {
        return true;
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
     * A row names nobody to the engine: who wrote it is a column a permission shows.
     */
    #[\Override]
    public function rowClass(): ?VisibilityClass
    {
        return null;
    }

    /**
     * A past period tells nothing of a person beyond the rows.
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
     * A row for each review answered in the period, by when it was answered.
     *
     * @param  ReportQuery  $query  The period and the parameters.
     * @param  int  $limit  The most rows a run keeps.
     * @return list<ReportRowValues>
     */
    #[\Override]
    public function rows(ReportQuery $query, int $limit): array
    {
        $from = $this->days->momentOf(CarbonImmutable::parse($query->from)->subDay()->format('Y-m-d'));
        $reviews = ClassReview::query()->where('answered_at', '>', $from)->where('answered_at', '<=', $query->at);
        $course = $query->parameter('courseId');
        if ($course !== null) {
            $reviews->where('course_id', (int) (Course::query()->where('public_id', $course)->value('id') ?? 0));
        }
        $instructor = $query->parameter('instructorPersonId');
        if ($instructor !== null) {
            $reviews->whereExists(static function (QueryBuilder $teaching) use ($instructor): void {
                $teaching->from('event_instructors')->join('people', 'people.id', '=', 'event_instructors.person_id')
                    ->whereColumn('event_instructors.event_id', 'class_reviews.event_id')->where('people.public_id', $instructor);
            });
        }
        $quotable = $query->parameter('quotable');
        if ($quotable === 'yes') {
            $reviews->where('quotable', true);
        } elseif ($quotable === 'no') {
            $reviews->where(static fn (Builder $not): Builder => $not->whereNull('quotable')->orWhere('quotable', false));
        }
        /** @var list<ClassReview> $found */
        $found = array_values($reviews->orderBy('answered_at')->orderBy('id')->limit($limit + 1)->get()->all());
        if ($found === []) {
            return [];
        }
        /** @var array<int, Event> $events */
        $events = Event::query()->whereKey(array_values(array_unique(array_map(static fn (ClassReview $review): int => $review->event_id, $found))))->get()->keyBy('id')->all();
        $rules = $this->rules->of(array_values($events));
        /** @var array<int, Course> $courses */
        $courses = Course::query()->whereKey(array_values(array_unique(array_map(static fn (ClassReview $review): int => $review->course_id, $found))))->get()->keyBy('id')->all();
        /** @var array<int, Registration> $registrations */
        $registrations = Registration::query()->whereKey(array_map(static fn (ClassReview $review): int => $review->event_registration_id, $found))->get()->keyBy('id')->all();
        /** @var array<int, Person> $people */
        $people = Person::query()->whereKey(array_values(array_unique(array_map(static fn (Registration $registration): int => $registration->person_id, $registrations))))->get()->keyBy('id')->all();
        $answers = [];
        foreach (ClassReviewQuestion::query()->whereIn('class_review_id', array_map(static fn (ClassReview $review): int => $review->id, $found))->get()->all() as $question) {
            $answers[$question->class_review_id][$question->key] = match ($question->type) {
                ClassReviewQuestionType::Scale => $question->rating,
                ClassReviewQuestionType::YesNo => $question->yes,
                ClassReviewQuestionType::Text => $question->words,
            };
        }
        $starts = [];
        foreach (Event::query()->whereKey(array_keys($events))->join('event_meetings', 'event_meetings.event_id', '=', 'events.id')->groupBy('events.id')->selectRaw('events.id, min(event_meetings.starts_at) AS first_start')->toBase()->get()->all() as $row) {
            /** @var object{id: int|string, first_start: string} $row */
            $starts[(int) $row->id] = new \DateTimeImmutable($row->first_start);
        }
        $questions = ClassReviewSettings::questions($this->settings->structured(ClassReviewSettings::QUESTIONS));
        $rows = [];
        foreach ($found as $review) {
            $person = $people[$registrations[$review->event_registration_id]->person_id ?? 0] ?? null;
            $cells = [
                'answered' => $this->days->dayOf(($review->answered_at ?? $review->created_at)->toDateTimeImmutable()),
                'class' => $rules[$review->event_id]->title,
                'day' => isset($starts[$review->event_id]) ? $this->days->dayOf($starts[$review->event_id]) : null,
                'course' => $courses[$review->course_id]->name,
                'writtenBy' => $person?->display_name,
                'quotable' => $review->quotable === true,
            ];
            foreach ($questions as $question) {
                $cells[ClassReviewsReport::columnOf($question['key'])] = $answers[$review->id][$question['key']] ?? null;
            }
            $rows[] = new ReportRowValues(null, $cells);
        }

        return $rows;
    }
}
