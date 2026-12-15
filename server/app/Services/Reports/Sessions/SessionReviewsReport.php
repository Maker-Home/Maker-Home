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
use Illuminate\Database\ConnectionResolverInterface;

/**
 * What the reviews of each class say (docs/design.md EVT-47, REP-4, REP-9): a row for each class whose
 * reviews were asked in the period, as its attendance was handed in, by the moment the run is for. It gives
 * the class, its day, its program and its instructors as every class page shows them, how many were checked
 * in, asked and answered by then, and for each question of the organization's questions as they stand now
 * the mean of a scale to one decimal or the share of Yes as a whole percent, of the answers given by then. It
 * may be narrowed to a program or an instructor, grouped by either, and set beside the period before.
 *
 * A row is about a class and names nobody but its instructors, whom every class page names, so it holds no
 * personal data. A run reads the same few statements however many classes the period holds.
 */
final readonly class SessionReviewsReport implements ReportDefinition
{
    /**
     * The classes and their counts: each class with a review asked in the period, its reviews asked and
     * answered by the moment, and the registrations checked in by then. Its bindings, in order: the moment
     * twice, the span's start and the moment, then any parameter's.
     */
    private const string ROWS = <<<'SQL'
        SELECT session_reviews.session_id, min(session_reviews.created_at) AS asked_at, count(*) AS asked,
            count(*) FILTER (WHERE session_reviews.answered_at <= ?) AS answered,
            (SELECT count(DISTINCT came.registration_id) FROM check_ins came
                JOIN registrations checked ON checked.id = came.registration_id
                WHERE checked.session_id = session_reviews.session_id AND came.checked_in_at IS NOT NULL AND came.checked_in_at <= ?) AS checked_in
        FROM session_reviews
        WHERE session_reviews.created_at > ? AND session_reviews.created_at <= ?
        SQL;

    /** The figures of each question of each class, of the answers given by the moment. Its bindings: the moment. */
    private const string FIGURES = <<<'SQL'
        SELECT session_reviews.session_id, question.key, avg(question.rating) AS mean, count(question.rating) AS rated,
            count(*) FILTER (WHERE question.yes) AS yes, count(question.yes) AS said
        FROM session_review_questions question JOIN session_reviews ON session_reviews.id = question.session_review_id
        WHERE session_reviews.answered_at <= ? AND session_reviews.session_id IN (%s)
        GROUP BY session_reviews.session_id, question.key
        SQL;

    /** The condition of one program. */
    private const string OF_PROGRAM = ' AND session_reviews.program_id = (SELECT programs.id FROM programs WHERE programs.public_id = ?)';

    /** The condition of one instructor. */
    private const string OF_INSTRUCTOR = ' AND EXISTS (SELECT 1 FROM session_instructors teaching JOIN people ON people.id = teaching.person_id WHERE teaching.session_id = session_reviews.session_id AND people.public_id = ?)';

    /**
     * @param  MembershipDays  $days  Where the span starts and each session's day.
     * @param  ConnectionResolverInterface  $connections  Reads the classes and their figures. Its default connection is asked at each call.
     * @param  SessionRules  $rules  Each session's title and program.
     * @param  SettingsReader  $settings  The organization's questions.
     */
    public function __construct(
        private MembershipDays $days,
        private ConnectionResolverInterface $connections,
        private SessionRules $rules,
        private SettingsReader $settings,
    ) {}

    /**
     * Its key.
     */
    #[\Override]
    public function key(): string
    {
        return 'sessionReviews';
    }

    /**
     * Its name.
     */
    #[\Override]
    public function name(): string
    {
        return 'Reviews';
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
            new ReportNumber('Day', 'The day it started.'),
            new ReportNumber('Program', 'The program it teaches, named as it is now.'),
            new ReportNumber('Instructors', 'Who teaches it now, by display name.'),
            new ReportNumber('Checked in', 'The registrations checked in by the end of the period.'),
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
            new ReportParameter('programId', 'Only the classes of this program, by its id.'),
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
            new ReportColumn('program', 'Program', ReportColumnType::Text),
            new ReportColumn('instructors', 'Instructors', ReportColumnType::Text),
            new ReportColumn('checkedIn', 'Checked in', ReportColumnType::Integer, totaled: true),
            new ReportColumn('asked', 'Asked', ReportColumnType::Integer, totaled: true),
            new ReportColumn('answered', 'Answered', ReportColumnType::Integer, totaled: true),
        ];
        foreach ($this->questions() as $question) {
            $columns[] = new ReportColumn(self::columnOf($question['key']), $question['text'], $question['type'] === SessionReviewQuestionType::Scale ? ReportColumnType::Text : ReportColumnType::Integer);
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
        return [Permission::EventsSessionReviewView];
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
        $program = $query->parameter('programId');
        if ($program !== null) {
            $sql .= self::OF_PROGRAM;
            $bindings[] = $program;
        }
        $instructor = $query->parameter('instructorPersonId');
        if ($instructor !== null) {
            $sql .= self::OF_INSTRUCTOR;
            $bindings[] = $instructor;
        }
        $sql .= "\nGROUP BY session_reviews.session_id ORDER BY min(session_reviews.created_at), session_reviews.session_id LIMIT ".($limit + 1);
        $counts = [];
        foreach ($this->connections->connection()->select($sql, $bindings) as $row) {
            /** @var object{session_id: int|string, asked: int|string, answered: int|string, checked_in: int|string} $row */
            $counts[(int) $row->session_id] = ['asked' => (int) $row->asked, 'answered' => (int) $row->answered, 'checkedIn' => (int) $row->checked_in];
        }
        if ($counts === []) {
            return [];
        }
        $figures = $this->figuresOf(array_keys($counts), $at);
        /** @var array<int, Session> $sessions */
        $sessions = Session::query()->whereKey(array_keys($counts))->get()->keyBy('id')->all();
        $ordered = array_map(static fn (int $key): Session => $sessions[$key], array_keys($counts));
        $rules = $this->rules->of($ordered);
        $instructors = $this->instructorsOf(array_keys($counts));
        $starts = $this->firstStartsOf(array_keys($counts));
        $questions = $this->questions();
        $rows = [];
        foreach ($ordered as $session) {
            $cells = [
                'class' => $rules[$session->id]->title,
                'day' => isset($starts[$session->id]) ? $this->days->dayOf($starts[$session->id]) : null,
                'program' => $rules[$session->id]->program->name,
                'instructors' => implode(', ', $instructors[$session->id] ?? []),
                'checkedIn' => $counts[$session->id]['checkedIn'],
                'asked' => $counts[$session->id]['asked'],
                'answered' => $counts[$session->id]['answered'],
            ];
            foreach ($questions as $question) {
                $figure = $figures[$session->id][$question['key']] ?? null;
                $cells[self::columnOf($question['key'])] = match (true) {
                    $figure === null => null,
                    $question['type'] === SessionReviewQuestionType::Scale => $figure['rated'] === 0 ? null : number_format($figure['mean'], 1),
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
     * @return list<array{key: string, text: string, type: SessionReviewQuestionType}>
     */
    private function questions(): array
    {
        return array_values(array_filter(
            SessionReviewSettings::questions($this->settings->structured(SessionReviewSettings::QUESTIONS)),
            static fn (array $question): bool => $question['type'] !== SessionReviewQuestionType::Text,
        ));
    }

    /**
     * What the answers given by a moment say to each question of each class, in one statement.
     *
     * @param  list<int>  $sessionKeys  The classes' row keys.
     * @param  string  $at  The moment, as a query takes it.
     * @return array<int, array<string, array{mean: float, rated: int, yes: int, said: int}>> By class, then by the question's key.
     */
    private function figuresOf(array $sessionKeys, string $at): array
    {
        $figures = [];
        $sql = sprintf(self::FIGURES, implode(', ', array_fill(0, count($sessionKeys), '?')));
        foreach ($this->connections->connection()->select($sql, [$at, ...$sessionKeys]) as $row) {
            /** @var object{session_id: int|string, key: string, mean: float|string|null, rated: int|string, yes: int|string, said: int|string} $row */
            $figures[(int) $row->session_id][$row->key] = ['mean' => (float) ($row->mean ?? 0), 'rated' => (int) $row->rated, 'yes' => (int) $row->yes, 'said' => (int) $row->said];
        }

        return $figures;
    }

    /**
     * The display names of who teaches each class, by name, in one statement.
     *
     * @param  list<int>  $sessionKeys  The classes' row keys.
     * @return array<int, list<string>> By the classes' row keys.
     */
    private function instructorsOf(array $sessionKeys): array
    {
        $names = [];
        $rows = $this->connections->connection()->table('session_instructors')->join('people', 'people.id', '=', 'session_instructors.person_id')
            ->whereIn('session_instructors.session_id', $sessionKeys)->orderBy('people.display_name')->orderBy('people.id')->get(['session_instructors.session_id', 'people.display_name'])->all();
        foreach ($rows as $row) {
            /** @var object{session_id: int|string, display_name: string} $row */
            $names[(int) $row->session_id][] = $row->display_name;
        }

        return $names;
    }

    /**
     * When each session started, in one statement.
     *
     * @param  list<int>  $sessionKeys  The classes' row keys.
     * @return array<int, \DateTimeImmutable> By the classes' row keys.
     */
    private function firstStartsOf(array $sessionKeys): array
    {
        $starts = [];
        foreach ($this->connections->connection()->table('sessions')->whereIn('id', $sessionKeys)->get(['id', 'starts_at'])->all() as $row) {
            /** @var object{id: int|string, starts_at: string} $row */
            $starts[(int) $row->id] = new \DateTimeImmutable($row->starts_at);
        }

        return $starts;
    }
}
