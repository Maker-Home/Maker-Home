<?php

declare(strict_types=1);

namespace App\Services\Reports\Sessions;

use App\Contracts\Reports\ReportDefinition;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Reports\ReportColumnType;
use App\Enums\Reports\ReportPeriodType;
use App\Enums\SessionReviews\SessionReviewQuestionType;
use App\Models\People\Person;
use App\Models\Programs\Program;
use App\Models\Registrations\Registration;
use App\Models\SessionReviews\SessionReview;
use App\Models\SessionReviews\SessionReviewQuestion;
use App\Models\Sessions\Session;
use App\Services\Memberships\MembershipDays;
use App\Services\Sessions\SessionRules;
use App\Support\Memberships\Money;
use App\Support\Reports\ReportColumn;
use App\Support\Reports\ReportNumber;
use App\Support\Reports\ReportParameter;
use App\Support\Reports\ReportQuery;
use App\Support\Reports\ReportRowValues;
use App\Support\SessionReviews\SessionReviewSettings;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * Each session review answered in a period, with its answers and words (docs/design.md EVT-47, REP-4, REP-7): a
 * row for each review answered in the period, by the moment the run is for, newest answered last. It gives
 * the class, its day and its program, whether the person lets the organization quote their words, the answer to
 * each of the organization's questions as they stand now, by key, and who wrote it, a column shown only to a
 * reader who may view every person. It may be narrowed to a program, an instructor, or the reviews whose words
 * may be quoted, or those whose may not.
 *
 * A row holds a person's words, and names them for such a reader, so the report holds personal data, and a
 * schedule or a key that sends it asks the permission to export it (REP-7). Its rows name no person to the
 * engine, so a reader who may not see the person still reads the words, without the name. A run reads the
 * same few statements however many reviews the period holds.
 */
final readonly class SessionReviewCommentsReport implements ReportDefinition
{
    /**
     * @param  MembershipDays  $days  Where the span starts and each session's day.
     * @param  SessionRules  $rules  Each session's title.
     * @param  SettingsReader  $settings  The organization's questions.
     */
    public function __construct(
        private MembershipDays $days,
        private SessionRules $rules,
        private SettingsReader $settings,
    ) {}

    /**
     * Its key.
     */
    #[\Override]
    public function key(): string
    {
        return 'sessionReviewComments';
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
        return 'Each session review answered in the period, with its answers and words, whether it may be quoted, and who wrote it.';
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
            new ReportNumber('Review', 'Each session review answered in the period.'),
            new ReportNumber('Class', 'The class it is about, and the day it started.'),
            new ReportNumber('Program', 'The program the class teaches, named as it is now.'),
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
            new ReportParameter('programId', 'Only the reviews of this program\'s classes, by its id.'),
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
            new ReportColumn('program', 'Program', ReportColumnType::Text),
            new ReportColumn('writtenBy', 'Written by', ReportColumnType::Text, shownWith: Permission::MembersPersonView),
            new ReportColumn('quotable', 'May be quoted', ReportColumnType::Boolean),
        ];
        foreach (SessionReviewSettings::questions($this->settings->structured(SessionReviewSettings::QUESTIONS)) as $question) {
            $columns[] = new ReportColumn(SessionReviewsReport::columnOf($question['key']), $question['text'], match ($question['type']) {
                SessionReviewQuestionType::Scale => ReportColumnType::Integer,
                SessionReviewQuestionType::YesNo => ReportColumnType::Boolean,
                SessionReviewQuestionType::Text => ReportColumnType::Text,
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
        return [Permission::EventsSessionReviewView];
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
        $reviews = SessionReview::query()->where('answered_at', '>', $from)->where('answered_at', '<=', $query->at);
        $program = $query->parameter('programId');
        if ($program !== null) {
            $reviews->where('program_id', (int) (Program::query()->where('public_id', $program)->value('id') ?? 0));
        }
        $instructor = $query->parameter('instructorPersonId');
        if ($instructor !== null) {
            $reviews->whereExists(static function (QueryBuilder $teaching) use ($instructor): void {
                $teaching->from('session_instructors')->join('people', 'people.id', '=', 'session_instructors.person_id')
                    ->whereColumn('session_instructors.session_id', 'session_reviews.session_id')->where('people.public_id', $instructor);
            });
        }
        $quotable = $query->parameter('quotable');
        if ($quotable === 'yes') {
            $reviews->where('quotable', true);
        } elseif ($quotable === 'no') {
            $reviews->where(static fn (Builder $not): Builder => $not->whereNull('quotable')->orWhere('quotable', false));
        }
        /** @var list<SessionReview> $found */
        $found = array_values($reviews->orderBy('answered_at')->orderBy('id')->limit($limit + 1)->get()->all());
        if ($found === []) {
            return [];
        }
        /** @var array<int, Session> $sessions */
        $sessions = Session::query()->whereKey(array_values(array_unique(array_map(static fn (SessionReview $review): int => $review->session_id, $found))))->get()->keyBy('id')->all();
        $rules = $this->rules->of(array_values($sessions));
        /** @var array<int, Program> $programs */
        $programs = Program::query()->whereKey(array_values(array_unique(array_map(static fn (SessionReview $review): int => $review->program_id, $found))))->get()->keyBy('id')->all();
        /** @var array<int, Registration> $registrations */
        $registrations = Registration::query()->whereKey(array_map(static fn (SessionReview $review): int => $review->registration_id, $found))->get()->keyBy('id')->all();
        /** @var array<int, Person> $people */
        $people = Person::query()->whereKey(array_values(array_unique(array_map(static fn (Registration $registration): int => $registration->person_id, $registrations))))->get()->keyBy('id')->all();
        $answers = [];
        foreach (SessionReviewQuestion::query()->whereIn('session_review_id', array_map(static fn (SessionReview $review): int => $review->id, $found))->get()->all() as $question) {
            $answers[$question->session_review_id][$question->key] = match ($question->type) {
                SessionReviewQuestionType::Scale => $question->rating,
                SessionReviewQuestionType::YesNo => $question->yes,
                SessionReviewQuestionType::Text => $question->words,
            };
        }
        $starts = [];
        foreach (Session::query()->whereKey(array_keys($sessions))->toBase()->get(['id', 'starts_at'])->all() as $row) {
            /** @var object{id: int|string, starts_at: string} $row */
            $starts[(int) $row->id] = new \DateTimeImmutable($row->starts_at);
        }
        $questions = SessionReviewSettings::questions($this->settings->structured(SessionReviewSettings::QUESTIONS));
        $rows = [];
        foreach ($found as $review) {
            $person = $people[$registrations[$review->registration_id]->person_id ?? 0] ?? null;
            $cells = [
                'answered' => $this->days->dayOf(($review->answered_at ?? $review->created_at)->toDateTimeImmutable()),
                'class' => $rules[$review->session_id]->title,
                'day' => isset($starts[$review->session_id]) ? $this->days->dayOf($starts[$review->session_id]) : null,
                'program' => $programs[$review->program_id]->name,
                'writtenBy' => $person?->display_name,
                'quotable' => $review->quotable === true,
            ];
            foreach ($questions as $question) {
                $cells[SessionReviewsReport::columnOf($question['key'])] = $answers[$review->id][$question['key']] ?? null;
            }
            $rows[] = new ReportRowValues(null, $cells);
        }

        return $rows;
    }
}
