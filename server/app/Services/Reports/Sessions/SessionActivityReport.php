<?php

declare(strict_types=1);

namespace App\Services\Reports\Sessions;

use App\Contracts\Reports\ReportDefinition;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Reports\ReportColumnType;
use App\Enums\Reports\ReportPeriodType;
use App\Enums\Sessions\Attendance;
use App\Enums\Sessions\SessionState;
use App\Models\Categories\Category;
use App\Models\Registrations\Registration;
use App\Models\Sessions\Session;
use App\Services\Demand\Demand;
use App\Services\InstructorPay\EarningFigures;
use App\Services\Memberships\MembershipDays;
use App\Services\Registrations\AttendanceReader;
use App\Services\Sessions\SessionRules;
use App\Support\Memberships\Money;
use App\Support\Reports\ReportColumn;
use App\Support\Reports\ReportNumber;
use App\Support\Reports\ReportParameter;
use App\Support\Reports\ReportQuery;
use App\Support\Reports\ReportRowValues;
use App\Support\Sessions\SessionRuleSet;
use App\Support\System\SystemSettings;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * What each session of a span of days did (docs/design.md REP-4, REP-1, REP-2, REP-9): a row for each session
 * published by the moment the run is for, not a private use of an area, that started in the
 * span, canceled ones included with their state. It gives the session's title, day, program, categories and
 * instructors as every class page shows them, its seats as {@see SessionRules} reads them, and the seats
 * taken, registrations not canceled before its start, check-ins and completions by then, all events' counts read in one statement. Its
 * no-shows are those attendance says ({@see AttendanceReader}) of a session whose attendance was submitted
 * by then. Its income is what its seats and materials fees were paid less what was given back, before tax,
 * as the ledger's rows on file by then say ({@see EarningFigures::feesCollected()}), a money column shown
 * only to a reader who lists every payment. It may be narrowed to a program, a category or an instructor,
 * grouped by program, and set beside the period before. A class is marked where its program had unmet
 * demand at the moment the run is for, by the demand board's own rule ({@see Demand::unmetAt()}), read
 * once for every program the rows name: a column shown only to a reader who sees every program's demand.
 *
 * A row is about an event and names nobody but its instructors, whom every class page names, so it holds
 * no personal data. A run reads the same few statements however many sessions the span holds.
 */
final readonly class SessionActivityReport implements ReportDefinition
{
    /** How a moment is handed to a query. */
    private const string MOMENT_FORMAT = 'Y-m-d H:i:s.uP';

    /**
     * The statement of the sessions and their counts, before the conditions the parameters add to the
     * inner query. A registration is counted as it stood when the session started: one
     * canceled after that is still one of the session's, and one canceled before is not. Its bindings, in
     * order: the moment, then the moment for publishing, then any parameter's, then the span's start and
     * the moment.
     */
    private const string ROWS_START = <<<'SQL'
        SELECT started.id, started.starts_at,
            (SELECT count(*) FROM registrations seat
                WHERE seat.session_id = started.id AND seat.created_at <= started.at_moment AND (seat.canceled_at IS NULL OR seat.canceled_at > started.starts_at)) AS registrations,
            (SELECT coalesce(sum(1 + seat.guest_count), 0) FROM registrations seat
                WHERE seat.session_id = started.id AND seat.created_at <= started.at_moment AND (seat.canceled_at IS NULL OR seat.canceled_at > started.starts_at)) AS taken,
            (SELECT count(DISTINCT came.registration_id) FROM check_ins came
                JOIN registrations checked ON checked.id = came.registration_id
                WHERE checked.session_id = started.id AND came.checked_in_at IS NOT NULL AND came.checked_in_at <= started.at_moment) AS checked_in,
            (SELECT count(*) FROM registrations done
                WHERE done.session_id = started.id AND done.completed_at IS NOT NULL AND done.completion_took_effect_at <= started.at_moment) AS completed
        FROM (
            SELECT sessions.id, sessions.starts_at, ?::timestamptz AS at_moment
            FROM sessions
            WHERE NOT sessions.private AND sessions.published_at IS NOT NULL AND sessions.published_at <= ?
        SQL;

    /** The end of the statement. */
    private const string ROWS_END = <<<'SQL'
            AND sessions.starts_at > ? AND sessions.starts_at <= ?
        ) started
        ORDER BY started.starts_at, started.id
        SQL;

    /** The condition of one program. */
    private const string OF_PROGRAM = ' AND sessions.program_id = (SELECT programs.id FROM programs WHERE programs.public_id = ?)';

    /** The condition of one instructor. */
    private const string OF_INSTRUCTOR = ' AND EXISTS (SELECT 1 FROM session_instructors teaching JOIN people ON people.id = teaching.person_id WHERE teaching.session_id = sessions.id AND people.public_id = ?)';

    /** The money column, totaled by currency. */
    private const string INCOME = 'income';

    /**
     * @param  MembershipDays  $days  Where the span starts and each session's day.
     * @param  ConnectionResolverInterface  $connections  Reads the sessions and their counts. Its default connection is asked at each call.
     * @param  SessionRules  $rules  Each session's title, categories, program and seats.
     * @param  AttendanceReader  $attendance  Which registrations are no-shows.
     * @param  EarningFigures  $figures  What each session took in, from the ledger.
     * @param  SettingsReader  $settings  The organization's currency, which the fees are in.
     * @param  Demand  $demand  Whether each program had unmet demand at the moment.
     */
    public function __construct(
        private MembershipDays $days,
        private ConnectionResolverInterface $connections,
        private SessionRules $rules,
        private AttendanceReader $attendance,
        private EarningFigures $figures,
        private SettingsReader $settings,
        private Demand $demand,
    ) {}

    /**
     * Its key.
     */
    #[\Override]
    public function key(): string
    {
        return 'sessionActivity';
    }

    /**
     * Its name.
     */
    #[\Override]
    public function name(): string
    {
        return 'Session activity';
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
            new ReportNumber('Session', 'Each event published by the end of the period, not a private use of an area, that started in the period. A canceled event is counted with its status.'),
            new ReportNumber('Day', 'The day it started.'),
            new ReportNumber('Program', 'The program a class teaches, named as it is now. Empty for an event that is not a class.'),
            new ReportNumber('Categories', 'Its categories, as its page shows them.'),
            new ReportNumber('Instructors', 'Who teaches it now, by display name.'),
            new ReportNumber('Status', 'Canceled where it was canceled by the end of the period, published otherwise.'),
            new ReportNumber('Seats', 'How many people may attend, as its page shows it. Empty for no limit.'),
            new ReportNumber('Seats taken', 'The registrations made by the end of the period and not canceled before it started, each with its guests. One canceled after the start is still counted.'),
            new ReportNumber('Registrations', 'The registrations made by the end of the period and not canceled before it started, guests not counted.'),
            new ReportNumber('Checked in', 'The registrations checked in by the end of the period.'),
            new ReportNumber('Completed', 'The registrations marked completed whose completion took effect by the end of the period.'),
            new ReportNumber('No-shows', 'For an event whose attendance was submitted by the end of the period, the registrations made by then that attendance counts as no-shows: not checked in, not canceled in time, and confirmed before the submission.'),
            new ReportNumber('Income', 'What its seats and materials fees were paid by the end of the period, before tax, with every refund given by then taken off.'),
            new ReportNumber('Unmet demand', 'Each class whose program had unmet demand at the end of the period, by the demand board\'s rule: of its last classes that had started by then, as many as the setting says began with people still on the waiting list. Empty for an event that is not a class.'),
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
            new ReportColumn('event', 'Session', ReportColumnType::Text),
            new ReportColumn('day', 'Day', ReportColumnType::Date),
            new ReportColumn('program', 'Program', ReportColumnType::Text),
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
     * A run may set the period before beside its own.
     */
    #[\Override]
    public function comparesPeriods(): bool
    {
        return true;
    }

    /**
     * The permission that reads every session as admins see it, as the demand by program asks.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return [Permission::EventsSessionView];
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
     * The total income over every session the query finds, in the organization's currency.
     *
     * @param  ReportQuery  $query  The period and the parameters.
     * @return array<string, list<Money>>
     */
    #[\Override]
    public function moneyTotals(ReportQuery $query): array
    {
        $total = null;
        foreach ($this->found($query) as $row) {
            $income = $row->cells[self::INCOME] ?? null;
            if ($income instanceof Money) {
                $total = $total === null ? $income : $total->plus($income);
            }
        }

        return $total === null ? [] : [self::INCOME => [$total]];
    }

    /**
     * A row for each session, by its start.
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
        /** @var array<int, Session> $sessions */
        $sessions = Session::query()->whereKey(array_keys($counts))->get()->keyBy('id')->all();
        $ordered = array_map(static fn (int $key): Session => $sessions[$key], array_keys($counts));
        $rules = $this->rules->of($ordered);
        $category = $query->parameter('categoryId');
        $categoryKey = $category === null ? null : Category::query()->where('public_id', $category)->value('id');
        if ($category !== null) {
            $ordered = $categoryKey === null ? [] : array_values(array_filter($ordered, static fn (Session $session): bool => in_array((int) $categoryKey, $rules[$session->id]->categoryKeys, true)));
            if ($ordered === []) {
                return [];
            }
        }
        $categoryNames = $this->categoryNames($ordered, $rules);
        $instructors = $this->instructorsOf($ordered);
        $noShows = $this->noShows($ordered, $query->at);
        $income = $this->figures->feesCollected($ordered, true, $query->at);
        $currency = $this->settings->text(SystemSettings::ORGANIZATION_CURRENCY);
        $programKeys = [];
        foreach ($ordered as $session) {
            $program = $rules[$session->id]->program;
            $programKeys[$program->key] = $program->key;
        }
        $unmet = $this->demand->unmetAt($query->at, array_values($programKeys));
        $rows = [];
        foreach ($ordered as $session) {
            $rule = $rules[$session->id];
            $count = $counts[$session->id];
            $canceled = $session->canceled_at !== null && $session->canceled_at->toDateTimeImmutable() <= $query->at;
            $rows[] = new ReportRowValues(null, [
                'event' => $rule->title,
                'day' => $this->days->dayOf($count['startsAt']),
                'program' => $rule->program->name,
                'categories' => implode(', ', array_values(array_filter(array_map(static fn (int $key): ?string => $categoryNames[$key] ?? null, $rule->categoryKeys), static fn (?string $name): bool => $name !== null))),
                'instructors' => implode(', ', $instructors[$session->id] ?? []),
                'status' => ($canceled ? SessionState::Canceled : SessionState::Published)->value,
                'seats' => $rule->seats,
                'seatsTaken' => $count['taken'],
                'registrations' => $count['registrations'],
                'checkedIn' => $count['checkedIn'],
                'completed' => $count['completed'],
                'noShows' => $noShows[$session->id] ?? 0,
                self::INCOME => new Money($income[$session->id] ?? 0, $currency),
                'unmetDemand' => $rule->program->isClass() ? $unmet[$rule->program->key]['unmetDemand'] ?? false : null,
            ]);
        }

        return $rows;
    }

    /**
     * The sessions of the span the program and the instructor keep, with their counts at the query's moment,
     * by their starts: in one statement.
     *
     * @param  ReportQuery  $query  The period and the parameters.
     * @return array<int, array{startsAt: \DateTimeImmutable, registrations: int, taken: int, checkedIn: int, completed: int}> By the sessions' row keys, in order.
     */
    private function counts(ReportQuery $query): array
    {
        $from = $this->days->momentOf(CarbonImmutable::parse($query->from)->subDay()->format('Y-m-d'))->format(self::MOMENT_FORMAT);
        $at = $query->atText();
        $sql = self::ROWS_START;
        $bindings = [$at, $at];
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
        $sql .= "\n".self::ROWS_END;
        $bindings[] = $from;
        $bindings[] = $at;
        $counts = [];
        foreach ($this->connections->connection()->select($sql, $bindings) as $row) {
            /** @var object{id: int|string, starts_at: string, registrations: int|string, taken: int|string, checked_in: int|string, completed: int|string} $row */
            $counts[(int) $row->id] = [
                'startsAt' => new \DateTimeImmutable($row->starts_at),
                'registrations' => (int) $row->registrations,
                'taken' => (int) $row->taken,
                'checkedIn' => (int) $row->checked_in,
                'completed' => (int) $row->completed,
            ];
        }

        return $counts;
    }

    /**
     * The names of every category the sessions name, by row key, in one statement.
     *
     * @param  list<Session>  $sessions  The sessions.
     * @param  array<int, SessionRuleSet>  $rules  Their rules, by row key.
     * @return array<int, string>
     */
    private function categoryNames(array $sessions, array $rules): array
    {
        $keys = [];
        foreach ($sessions as $session) {
            foreach ($rules[$session->id]->categoryKeys as $key) {
                $keys[$key] = $key;
            }
        }
        if ($keys === []) {
            return [];
        }
        $names = [];
        foreach (Category::query()->whereKey(array_values($keys))->toBase()->get(['id', 'name'])->all() as $row) {
            /** @var object{id: int|string, name: string} $row */
            $names[(int) $row->id] = $row->name;
        }

        return $names;
    }

    /**
     * The display names of who teaches each session, by name, in one statement.
     *
     * @param  list<Session>  $sessions  The sessions.
     * @return array<int, list<string>> By the sessions' row keys.
     */
    private function instructorsOf(array $sessions): array
    {
        $names = [];
        $rows = $this->connections->connection()->table('session_instructors')->join('people', 'people.id', '=', 'session_instructors.person_id')
            ->whereIn('session_instructors.session_id', array_map(static fn (Session $session): int => $session->id, $sessions))
            ->orderBy('people.display_name')->orderBy('people.id')->get(['session_instructors.session_id', 'people.display_name'])->all();
        foreach ($rows as $row) {
            /** @var object{session_id: int|string, display_name: string} $row */
            $names[(int) $row->session_id][] = $row->display_name;
        }

        return $names;
    }

    /**
     * How many registrations attendance counts as no-shows, of each session whose attendance was submitted
     * by a moment, of the registrations made by then: in the few statements attendance reads for any
     * number.
     *
     * @param  list<Session>  $sessions  The sessions.
     * @param  \DateTimeImmutable  $at  The moment.
     * @return array<int, int> By the sessions' row keys; a session with none is left out.
     */
    private function noShows(array $sessions, \DateTimeImmutable $at): array
    {
        $submitted = array_values(array_map(static fn (Session $session): int => $session->id, array_filter($sessions, static fn (Session $session): bool => $session->attendance_submitted_at !== null && $session->attendance_submitted_at->toDateTimeImmutable() <= $at)));
        if ($submitted === []) {
            return [];
        }
        /** @var list<Registration> $registrations */
        $registrations = array_values(Registration::query()->whereIn('session_id', $submitted)->where('created_at', '<=', $at->format(self::MOMENT_FORMAT))->get()->all());
        $sessionOf = [];
        foreach ($registrations as $registration) {
            $sessionOf[$registration->id] = $registration->session_id;
        }
        $counts = [];
        foreach ($this->attendance->of($registrations) as $key => $answer) {
            if ($answer->attendance === Attendance::NoShow) {
                $counts[$sessionOf[$key]] = ($counts[$sessionOf[$key]] ?? 0) + 1;
            }
        }

        return $counts;
    }
}
