<?php

declare(strict_types=1);

namespace App\Services\Demand;

use App\Contracts\SettingsReader;
use App\Enums\Certifications\CertificationState;
use App\Enums\SessionRequests\TimeOfDay;
use App\Enums\SessionRequests\Weekday;
use App\Http\Resources\Programs\ProgramDemand;
use App\Models\Programs\Program;
use App\Services\Certifications\CertificationHoldings;
use App\Services\Certifications\CertificationStatuses;
use App\Services\SessionRequests\SessionRequestReader;
use App\Services\Sessions\SessionDays;
use App\Services\TeachingOffers\TeachingOfferTables;
use App\Support\Demand\DemandSettings;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * The one place where the demand for a program is worked out (docs/design.md EVT-18, EVT-20, REP-10,
 * CERT-8, P6): written once as SQL, so a page of programs, the list's filters and the task list all ask the
 * same rule, and nothing of it is stored.
 *
 * A coming session is the one {@see SessionRequestReader::comingClasses()} gives a program's next class by.
 * The people who want a program are each person with an open request for it and, while no session of it is
 * coming and the setting `demandCountsExpiring` is on, each holder due for renewal or expired, as
 * {@see CertificationStatuses} decides it today, in a certification not deleted that the program
 * refreshes; a person counts once. It needs a teacher while
 * they are at or over the threshold and no class is coming. Its last sessiones that have started are its
 * published classes, not canceled and not private, that have started, the latest first, as many as the
 * setting says; one began with a place still on the waiting list where a place joined by its start had
 * not ended by then. It has unmet demand where as many of them
 * as the other setting says began so. The same rule is asked of a moment before now ({@see unmetAt()}):
 * the classes published, not canceled and started by then.
 *
 * Its open offers to teach are the offers for the program itself, and not for a session of it, that are not
 * accepted, declined or withdrawn (EVT-18).
 *
 * A page of programs is read in one statement, whatever the requests, the classes and the holders.
 */
final readonly class Demand
{
    /** How a moment is handed to a query. */
    private const string MOMENT_FORMAT = 'Y-m-d H:i:s.uP';

    /**
     * @param  SessionRequestReader  $sessionRequests  The coming sessiones.
     * @param  CertificationStatuses  $statuses  The rule of a holding due for renewal or expired, as a condition of a query.
     * @param  CertificationHoldings  $holdings  The day today, as the certifications count it.
     * @param  SessionDays  $days  The time now.
     * @param  SettingsReader  $settings  The threshold, how many classes are looked at, and whether expiring holders count.
     * @param  ConnectionResolverInterface  $connections  Reads the numbers. Its default connection is asked at each call.
     * @param  TeachingOfferTables  $offers  Whether the offers to teach are kept yet.
     */
    public function __construct(
        private SessionRequestReader $sessionRequests,
        private CertificationStatuses $statuses,
        private CertificationHoldings $holdings,
        private SessionDays $days,
        private SettingsReader $settings,
        private ConnectionResolverInterface $connections,
        private TeachingOfferTables $offers,
    ) {}

    /**
     * The demand for each of some programs, in one statement.
     *
     * @param  list<Program>  $programs  The programs, saved.
     * @return array<int, ProgramDemand> By the programs' row keys.
     */
    public function of(array $programs): array
    {
        $keys = array_values(array_unique(array_map(static fn (Program $program): int => $program->id, $programs)));
        if ($keys === []) {
            return [];
        }
        $demand = [];
        foreach ($this->demand($keys)->get() as $row) {
            $demand[(int) $row->id] = self::getResource($row);
        }

        return $demand;
    }

    /**
     * Narrow a query of programs to those that need a teacher, or not, that have unmet demand, or not,
     * and that have any demand, or none, by the same rule a program's demand gives, in the query itself so that its pages stay whole.
     *
     * @param  Builder<Program>  $programs  The query.
     * @param  ?bool  $needsTeacher  Only those that need one, or only those that do not; null for both.
     * @param  ?bool  $unmetDemand  Only those with unmet demand, or only those without; null for both.
     * @param  ?bool  $hasDemand  Only those with any demand, or only those with none; null for both. A
     *                            program has demand where it has an open request, a place on a waiting
     *                            list or an open offer to teach, or where it needs a teacher or has unmet
     *                            demand.
     */
    public function narrow(Builder $programs, ?bool $needsTeacher, ?bool $unmetDemand, ?bool $hasDemand = null): void
    {
        if ($needsTeacher === null && $unmetDemand === null && $hasDemand === null) {
            return;
        }
        $matching = $this->demand(null)->select('demand.id');
        if ($needsTeacher !== null) {
            $matching->whereRaw($needsTeacher ? 'demand.needs_teacher' : 'NOT demand.needs_teacher');
        }
        if ($unmetDemand !== null) {
            $matching->whereRaw($unmetDemand ? 'demand.unmet_demand' : 'NOT demand.unmet_demand');
        }
        if ($hasDemand !== null) {
            $any = '((demand.request_count + demand.waitlist_count + demand.open_offer_count) > 0 OR demand.needs_teacher OR demand.unmet_demand)';
            $matching->whereRaw($hasDemand ? $any : "NOT {$any}");
        }
        $programs->whereIn('programs.id', $matching);
    }

    /**
     * Whether each of some programs, or every one, had unmet demand at a moment (REP-10), by the same
     * rule a program's demand gives now: of its last sessiones that had started by then, as many as the
     * setting says, how many began with a place still waiting, and whether that is as many as the other
     * setting says. The settings are read as they stand. In one statement.
     *
     * @param  \DateTimeImmutable  $at  The moment.
     * @param  ?list<int>  $keys  The programs' row keys; null for every program.
     * @return array<int, array{classesWaiting: int, unmetDemand: bool}> By the programs' row keys.
     */
    public function unmetAt(\DateTimeImmutable $at, ?array $keys = null): array
    {
        if ($keys === []) {
            return [];
        }
        $rows = $this->connections->connection()->table('programs')->select('programs.id', 'recent.recent_classes_waiting')
            ->selectRaw('(recent.recent_classes_waiting >= ?) AS unmet_demand', [$this->classesWaiting()])
            ->leftJoinLateral($this->recent($at), 'recent')
            ->when($keys !== null, static fn (QueryBuilder $some): QueryBuilder => $some->whereIn('programs.id', $keys ?? []))
            ->get()->all();
        $unmet = [];
        foreach ($rows as $row) {
            /** @var object{id: int|string, recent_classes_waiting: int|string, unmet_demand: bool} $row */
            $unmet[(int) $row->id] = ['classesWaiting' => (int) $row->recent_classes_waiting, 'unmetDemand' => (bool) $row->unmet_demand];
        }

        return $unmet;
    }

    /**
     * The programs not retired that need a teacher or have unmet demand, by name, with since when, as
     * near as the records say: for a program that needs a teacher, the later of when its last session began
     * and its oldest open request, or when it was made where it has neither; for one with unmet demand,
     * when its last session began; for one that is both, the sooner.
     *
     * @param  ?string  $publicId  Only the program of this id; null for every one.
     * @return list<array{program: Program, since: \DateTimeImmutable}>
     */
    public function wanting(?string $publicId = null): array
    {
        $rows = $this->demand(null)->where(static fn (QueryBuilder $flagged): QueryBuilder => $flagged->whereRaw('demand.needs_teacher')->orWhereRaw('demand.unmet_demand'))
            ->whereNull('demand.retired_at')
            ->when($publicId !== null, static fn (QueryBuilder $one): QueryBuilder => $one->where('demand.public_id', $publicId))
            ->orderBy('demand.name')->orderBy('demand.id')->get()->all();
        if ($rows === []) {
            return [];
        }
        $programs = Program::query()->whereKey(array_map(static fn (\stdClass $row): int => (int) $row->id, $rows))->get()->keyBy('id');
        $wanting = [];
        foreach ($rows as $row) {
            $program = $programs->get((int) $row->id);
            if (! $program instanceof Program) {
                continue;
            }
            $made = $program->created_at->toDateTimeImmutable();
            $taught = self::moment($row->last_taught_at === null ? null : (string) $row->last_taught_at);
            $since = [];
            if ((bool) $row->needs_teacher) {
                $since[] = self::teacherNeededSince($row, $program);
            }
            if ((bool) $row->unmet_demand && $taught !== null) {
                $since[] = $taught;
            }
            $wanting[] = ['program' => $program, 'since' => $since === [] ? $made : min($since)];
        }

        return $wanting;
    }

    /**
     * The programs not retired that need a teacher (EVT-18), by name, with since when, as near as the
     * records say: the later of when its last session began and its oldest open request, or when it was made
     * where it has neither.
     *
     * @param  ?string  $publicId  Only the program of this id; null for every one.
     * @return list<array{program: Program, since: \DateTimeImmutable}>
     */
    public function needingTeacher(?string $publicId = null): array
    {
        $rows = $this->demand(null)->whereRaw('demand.needs_teacher')->whereNull('demand.retired_at')
            ->when($publicId !== null, static fn (QueryBuilder $one): QueryBuilder => $one->where('demand.public_id', $publicId))
            ->orderBy('demand.name')->orderBy('demand.id')->get()->all();
        if ($rows === []) {
            return [];
        }
        $programs = Program::query()->whereKey(array_map(static fn (\stdClass $row): int => (int) $row->id, $rows))->get()->keyBy('id');
        $needing = [];
        foreach ($rows as $row) {
            $program = $programs->get((int) $row->id);
            if ($program instanceof Program) {
                $needing[] = ['program' => $program, 'since' => self::teacherNeededSince($row, $program)];
            }
        }

        return $needing;
    }

    /**
     * Since when a program that needs a teacher has needed one, as near as the records say.
     *
     * @param  \stdClass  $row  The program's row of `demand`.
     * @param  Program  $program  The program.
     */
    private static function teacherNeededSince(\stdClass $row, Program $program): \DateTimeImmutable
    {
        $known = array_values(array_filter([
            self::moment($row->last_taught_at === null ? null : (string) $row->last_taught_at),
            self::moment($row->oldest_request_at === null ? null : (string) $row->oldest_request_at),
        ]));

        return $known === [] ? $program->created_at->toDateTimeImmutable() : max($known);
    }

    /**
     * The numbers of some programs, or of every one, with the two flags beside them, as a query whose rows
     * are `demand`.
     *
     * @param  ?list<int>  $keys  The programs' row keys; null for every program.
     */
    private function demand(?array $keys): QueryBuilder
    {
        $figures = $this->connections->connection()->table($this->figures($keys), 'figures')->select('figures.*')
            ->selectRaw('(figures.total >= ? AND NOT figures.coming) AS needs_teacher', [$this->settings->integer(DemandSettings::THRESHOLD)])
            ->selectRaw('(figures.recent_classes_waiting >= ?) AS unmet_demand', [$this->classesWaiting()]);

        return $this->connections->connection()->table($figures, 'demand')->select('demand.*');
    }

    /**
     * How many of a program's last classes must have begun with a place still waiting for it to have
     * unmet demand, as the setting stands.
     */
    private function classesWaiting(): int
    {
        return $this->settings->integer(DemandSettings::CLASSES_WAITING);
    }

    /**
     * The numbers of some programs, or of every one, each a column of a row of `programs`.
     *
     * @param  ?list<int>  $keys  The programs' row keys; null for every program.
     */
    private function figures(?array $keys): QueryBuilder
    {
        $wanted = $this->connections->connection()->table($this->requests()->select('session_requests.person_id')->union($this->expiring()->select('certification_holdings.person_id')), 'wanted')->selectRaw('count(*)');
        $weekdays = $this->requests()->selectRaw(self::countsOf('weekdays', count(Weekday::cases())), self::bindings(Weekday::cases()));
        $times = $this->requests()->selectRaw(self::countsOf('times_of_day', count(TimeOfDay::cases())), self::bindings(TimeOfDay::cases()));
        $waitlist = $this->connections->connection()->table('session_waitlist_entries')->selectRaw('count(*)')->whereNull('session_waitlist_entries.ended_at')
            ->whereIn('session_waitlist_entries.session_id', $this->coming()->select('sessions.id'));

        return $this->connections->connection()->table('programs')
            ->select('programs.id', 'programs.public_id', 'programs.name', 'programs.retired_at')
            ->selectSub($this->coming()->selectRaw('count(*) > 0'), 'coming')
            ->selectSub($this->requests()->selectRaw('count(*)'), 'request_count')
            ->selectSub($this->requests()->selectRaw('min(session_requests.created_at)'), 'oldest_request_at')
            ->selectSub($this->expiring()->selectRaw('count(DISTINCT certification_holdings.person_id)'), 'expiring_count')
            ->selectSub($wanted, 'total')
            ->selectSub($weekdays, 'weekdays')
            ->selectSub($times, 'times_of_day')
            ->selectSub($waitlist, 'waitlist_count')
            ->addSelect('recent.recent_class_count', 'recent.recent_classes_waiting', 'recent.last_taught_at')
            ->when(
                $this->offers->areThere(),
                fn (QueryBuilder $counted): QueryBuilder => $counted->selectSub($this->connections->connection()->table('teaching_offers')->selectRaw('count(*)')
                    ->whereColumn('teaching_offers.program_id', 'programs.id')->whereNull('teaching_offers.session_id')->whereNull('teaching_offers.ended_at'), 'open_offer_count'),
                static fn (QueryBuilder $none): QueryBuilder => $none->selectRaw('0 AS open_offer_count'),
            )
            ->leftJoinLateral($this->recent($this->days->now()), 'recent')
            ->when($keys !== null, static fn (QueryBuilder $some): QueryBuilder => $some->whereIn('programs.id', $keys ?? []));
    }

    /**
     * The open requests for the program of the row.
     */
    private function requests(): QueryBuilder
    {
        return $this->connections->connection()->table('session_requests')->whereColumn('session_requests.program_id', 'programs.id')->whereNull('session_requests.ended_at');
    }

    /**
     * The holdings due for renewal or expired today in a certification not deleted that the program of the
     * row refreshes, while no session of it is coming; none while the setting that counts them is off, so the
     * statement keeps its shape either way.
     */
    private function expiring(): QueryBuilder
    {
        $today = $this->holdings->today();
        [$due, $dueBindings] = $this->statuses->condition(CertificationState::DueForRenewal, $today);
        [$expired, $expiredBindings] = $this->statuses->condition(CertificationState::Expired, $today);

        return $this->connections->connection()->table('certification_holdings')
            ->join('certifications', 'certifications.id', '=', 'certification_holdings.certification_id')
            ->whereColumn('certifications.refresher_program_id', 'programs.id')
            ->whereNull('certifications.retired_at')
            ->whereRaw("({$due} OR {$expired})", [...$dueBindings, ...$expiredBindings])
            ->whereNotExists($this->coming())
            ->when(! $this->settings->boolean(DemandSettings::COUNTS_EXPIRING), static fn (QueryBuilder $none): QueryBuilder => $none->whereRaw('false'));
    }

    /**
     * The coming sessiones of the program of the row.
     */
    private function coming(): QueryBuilder
    {
        return $this->sessionRequests->comingClasses()->whereColumn('sessions.program_id', 'programs.id')->toBase();
    }

    /**
     * Of the last sessiones of the program of the row that had started by a moment, how many are looked at,
     * how many began with a place still on the waiting list, and when the last began: the classes
     * published by then, not canceled by then and not private, that had started by then.
     * A class published, canceled or started after the moment is as it was then.
     *
     * @param  \DateTimeImmutable  $at  The moment.
     */
    private function recent(\DateTimeImmutable $at): QueryBuilder
    {
        $moment = $at->format(self::MOMENT_FORMAT);
        $last = $this->connections->connection()->table('sessions')
            ->whereColumn('sessions.program_id', 'programs.id')
            ->whereNotNull('sessions.published_at')->where('sessions.published_at', '<=', $moment)
            ->where(static fn (QueryBuilder $status): QueryBuilder => $status->whereNull('sessions.canceled_at')->orWhere('sessions.canceled_at', '>', $moment))
            ->where('sessions.private', false)
            ->where('sessions.starts_at', '<=', $moment)
            ->select(['sessions.id', 'sessions.starts_at'])
            ->orderByDesc('sessions.starts_at')->orderByDesc('sessions.id')
            ->limit($this->settings->integer(DemandSettings::CLASSES));

        return $this->connections->connection()->table($last, 'last_classes')
            ->selectRaw('count(*) AS recent_class_count')
            ->selectRaw('count(*) FILTER (WHERE EXISTS (SELECT 1 FROM session_waitlist_entries waiting WHERE waiting.session_id = last_classes.id AND waiting.created_at <= last_classes.starts_at AND (waiting.ended_at IS NULL OR waiting.ended_at > last_classes.starts_at))) AS recent_classes_waiting')
            ->selectRaw('max(last_classes.starts_at) AS last_taught_at');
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
            ? "CAST(? AS text), count(*) FILTER (WHERE session_requests.weekdays = '' OR (',' || session_requests.weekdays || ',') LIKE ?)"
            : "CAST(? AS text), count(*) FILTER (WHERE session_requests.times_of_day = '' OR (',' || session_requests.times_of_day || ',') LIKE ?)";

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
     * @param  \stdClass  $row  The row of `demand`: each number, the two objects of counts as text, and the two flags.
     */
    private static function getResource(\stdClass $row): ProgramDemand
    {
        return new ProgramDemand(
            (int) $row->total,
            (int) $row->request_count,
            (int) $row->expiring_count,
            self::counts((string) $row->weekdays),
            self::counts((string) $row->times_of_day),
            (int) $row->waitlist_count,
            (int) $row->recent_class_count,
            (int) $row->recent_classes_waiting,
            (int) $row->open_offer_count,
            (bool) $row->needs_teacher,
            (bool) $row->unmet_demand,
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
