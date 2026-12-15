<?php

declare(strict_types=1);

namespace App\Services\Reports\Sessions;

use App\Contracts\Memberships\MembershipStatuses;
use App\Contracts\Reports\PeopleRows;
use App\Contracts\Reports\ReportDefinition;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Memberships\MembershipStatus;
use App\Enums\Reports\ReportColumnType;
use App\Enums\Reports\ReportPeriodType;
use App\Models\Memberships\Membership;
use App\Models\Memberships\Plan;
use App\Models\People\Person;
use App\Models\Sessions\Session;
use App\Services\Memberships\MembershipDays;
use App\Services\Reports\Lists\MembershipListReport;
use App\Services\Reports\Lists\PeopleListReport;
use App\Services\Sessions\SessionRules;
use App\Support\Memberships\Money;
use App\Support\Reports\ReportColumn;
use App\Support\Reports\ReportNumber;
use App\Support\Reports\ReportParameter;
use App\Support\Reports\ReportQuery;
use App\Support\Reports\ReportRowValues;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * The nonmembers who later joined, over a span of days (docs/design.md REP-4, REP-1, REP-2, REP-7): a row
 * for each person who held a registration for a session that started in the span, published
 * by the moment the run is for and not a private use of an area, while no membership covered them in good
 * standing or in grace at that start, and a membership they hold started on that session's day or later, after
 * its start, and by the
 * span's last day. It gives the person's name, the first such session and its day, and the day that
 * membership started, the first to start since, with its plan. One that started the same day counts where it
 * did not cover them yet at the session's start: the person who comes to a class and joins before going home. Where a person stood is read at each
 * session's start by the one decider of standing ({@see MembershipStatuses::getStatusesAtMoments()}), and the day a
 * membership started from its facts ({@see MembershipStatuses::getDetailsByMembership()}); nothing is stored.
 *
 * It holds personal data. Its permission and the class a run for a day before today tells are the list of
 * people's, by that list's own code ({@see PeopleListReport}). A row tells that its person became a member,
 * a fact of their membership, so the class it tells is the list of memberships' ({@see MembershipListReport}):
 * the engine gives a row only to a caller who sees its person's name and membership, and a caller who sees
 * names alone is given none of them. A run reads a few statements, and the standings at every session's
 * start someone is asked about together, in a number of statements that does not grow with the sessions.
 */
final readonly class NonmembersWhoJoinedReport implements PeopleRows, ReportDefinition
{
    /** How a moment is handed to a query. */
    private const string MOMENT_FORMAT = 'Y-m-d H:i:s.uP';

    /**
     * The statement of each registration held at the start of a session of the span, by a person on file
     * who holds a membership made by the moment, by person and then by the session's start. Its bindings, in
     * order: the moment for publishing, the span's start and the moment for the start, and the moment for
     * the memberships.
     */
    private const string HELD = <<<'SQL'
        SELECT seat.person_id, started.id AS session_id, started.starts_at
        FROM (
            SELECT sessions.id, sessions.starts_at
            FROM sessions
            WHERE NOT sessions.private AND sessions.published_at IS NOT NULL AND sessions.published_at <= ?
            AND sessions.starts_at > ? AND sessions.starts_at <= ?
        ) started
        JOIN registrations seat ON seat.session_id = started.id AND seat.created_at <= started.starts_at
            AND (seat.canceled_at IS NULL OR seat.canceled_at > started.starts_at)
        JOIN people ON people.id = seat.person_id AND people.merged_into_person_id IS NULL
        WHERE EXISTS (SELECT 1 FROM memberships held WHERE held.person_id = seat.person_id AND held.created_at <= ?)
        ORDER BY seat.person_id, started.starts_at, started.id
        SQL;

    /**
     * @param  MembershipStatuses  $statuses  Where a person stood at a session's start, and the day a membership started.
     * @param  MembershipDays  $days  Where the span starts, and each session's day.
     * @param  ConnectionResolverInterface  $connections  Reads the registrations. Its default connection is asked at each call.
     * @param  SessionRules  $rules  Each session's title.
     * @param  PeopleListReport  $people  The list of people, whose permission and past day's class it keeps.
     * @param  MembershipListReport  $memberships  The list of memberships, whose row class it keeps.
     */
    public function __construct(
        private MembershipStatuses $statuses,
        private MembershipDays $days,
        private ConnectionResolverInterface $connections,
        private SessionRules $rules,
        private PeopleListReport $people,
        private MembershipListReport $memberships,
    ) {}

    /**
     * Its key.
     */
    #[\Override]
    public function key(): string
    {
        return 'nonmembersWhoJoined';
    }

    /**
     * Its name.
     */
    #[\Override]
    public function name(): string
    {
        return 'Nonmembers who later joined';
    }

    /**
     * What it shows.
     */
    #[\Override]
    public function description(): string
    {
        return 'The people who came to an event in the period while not a member, and became a member after it.';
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
            new ReportNumber('Person', 'Each person who held a registration for an event that started in the period, at a moment when no membership covered them in good standing or in grace, and a membership of whose own started after that event\'s start, on its day or later, and by the period\'s last day.'),
            new ReportNumber('Session', 'The first such event: published, not a private use of an area, the registration made by its start and not canceled by then.'),
            new ReportNumber('Session day', 'The day it started.'),
            new ReportNumber('Member since', 'The first day paid for of the first of their memberships to start on that event\'s day or later.'),
            new ReportNumber('Plan', 'That membership\'s plan, named as it is now.'),
        ];
    }

    /**
     * It has no parameter of its own.
     *
     * @return list<ReportParameter>
     */
    #[\Override]
    public function parameters(): array
    {
        return [];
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
            new ReportColumn('displayName', 'Display name', ReportColumnType::Text),
            new ReportColumn('event', 'Session', ReportColumnType::Text),
            new ReportColumn('sessionDay', 'Session day', ReportColumnType::Date),
            new ReportColumn('memberSince', 'Member since', ReportColumnType::Date, VisibilityClass::Account),
            new ReportColumn('plan', 'Plan', ReportColumnType::Text, VisibilityClass::Account),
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
     * It compares no periods.
     */
    #[\Override]
    public function comparesPeriods(): bool
    {
        return false;
    }

    /**
     * The list of people's permission.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return $this->people->permissions();
    }

    /**
     * It holds personal data.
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
     * The class a row of the list of memberships tells: that its person holds a membership.
     */
    #[\Override]
    public function rowClass(): VisibilityClass
    {
        return $this->memberships->rowClass();
    }

    /**
     * The class a run of the list of people for a day before today tells.
     */
    #[\Override]
    public function pastDayClass(): VisibilityClass
    {
        return $this->people->pastDayClass();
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
     * One row for each person who joined after a session of the span, by display name.
     *
     * @param  ReportQuery  $query  The period and the moment.
     * @param  int  $limit  The most rows a run keeps.
     * @return list<ReportRowValues>
     */
    #[\Override]
    public function rows(ReportQuery $query, int $limit): array
    {
        $from = $this->days->momentOf(CarbonImmutable::parse($query->from)->subDay()->format('Y-m-d'))->format(self::MOMENT_FORMAT);
        $at = $query->atText();
        $held = [];
        foreach ($this->connections->connection()->select(self::HELD, [$at, $from, $at, $at]) as $row) {
            /** @var object{person_id: int|string, session_id: int|string, starts_at: string} $row */
            $held[(int) $row->person_id][] = ['session' => (int) $row->session_id, 'start' => new \DateTimeImmutable($row->starts_at)];
        }
        if ($held === []) {
            return [];
        }
        $joined = $this->joinedBy(array_keys($held), $query);
        // Each person's sessions after whose start a membership of theirs was made that started on its day or later, each with that membership.
        $asked = [];
        foreach ($held as $personKey => $sessions) {
            foreach ($sessions as $session) {
                $membership = self::firstAfter($joined[$personKey] ?? [], $session['start'], $this->days->dayOf($session['start']));
                if ($membership !== null) {
                    $asked[$personKey][] = [...$session, 'membership' => $membership];
                }
            }
        }
        if ($asked === []) {
            return [];
        }
        /** @var array<int, Person> $people */
        $people = Person::query()->whereKey(array_keys($asked))->get()->keyBy('id')->all();
        $found = $this->firstWhileNotMember($asked, $people, $joined);
        if ($found === []) {
            return [];
        }
        /** @var array<int, Session> $sessions */
        $sessions = Session::query()->whereKey(array_values(array_unique(array_map(static fn (array $first): int => $first['session'], $found))))->get()->keyBy('id')->all();
        $rules = $this->rules->of(array_values($sessions));
        $plans = Plan::query()->whereKey(array_values(array_unique(array_map(static fn (array $first): int => $first['membership']['plan'], $found))))->pluck('name', 'id')->all();
        uksort($found, static fn (int $one, int $other): int => [$people[$one]->display_name, $one] <=> [$people[$other]->display_name, $other]);
        $rows = [];
        foreach ($found as $personKey => $first) {
            $person = $people[$personKey];
            $rows[] = new ReportRowValues($person->publicId(), [
                'displayName' => $person->display_name,
                'event' => $rules[$first['session']]->title,
                'sessionDay' => $this->days->dayOf($first['start']),
                'memberSince' => $first['membership']['startedOn'],
                'plan' => isset($plans[$first['membership']['plan']]) ? (string) $plans[$first['membership']['plan']] : null,
            ]);
            if (count($rows) > $limit) {
                break;
            }
        }

        return $rows;
    }

    /**
     * The memberships each of some people holds, made by the query's moment, that started by the span's
     * last day, each with the day it started, the moment it was made and its plan, the first to start first.
     *
     * @param  list<int>  $personKeys  The people's row keys.
     * @param  ReportQuery  $query  The period and the moment.
     * @return array<int, list<array{startedOn: string, madeAt: \DateTimeImmutable, plan: int}>> By the people's row keys.
     */
    private function joinedBy(array $personKeys, ReportQuery $query): array
    {
        /** @var list<Membership> $memberships */
        $memberships = array_values(Membership::query()->whereIn('person_id', $personKeys)->where('created_at', '<=', $query->atText())->get()->all());
        $byKey = [];
        foreach ($memberships as $membership) {
            $byKey[$membership->id] = $membership;
        }
        $joined = [];
        foreach ($this->statuses->getDetailsByMembership($memberships) as $key => $details) {
            $startedOn = $details->startedOn();
            if ($startedOn !== null && $startedOn <= $query->to && isset($byKey[$key])) {
                $joined[$byKey[$key]->person_id][] = ['startedOn' => $startedOn, 'madeAt' => $byKey[$key]->created_at->toDateTimeImmutable(), 'plan' => $byKey[$key]->plan_id];
            }
        }
        foreach ($joined as $personKey => $started) {
            usort($started, static fn (array $one, array $other): int => [$one['startedOn'], $one['madeAt']] <=> [$other['startedOn'], $other['madeAt']]);
            $joined[$personKey] = $started;
        }

        return $joined;
    }

    /**
     * Of some memberships, the first to start that was made after a session's start and started on its day
     * or later; null for none.
     *
     * @param  list<array{startedOn: string, madeAt: \DateTimeImmutable, plan: int}>  $memberships  The memberships, the first to start first.
     * @param  \DateTimeImmutable  $start  The session's start.
     * @param  string  $day  Its day, `Y-m-d`.
     * @return ?array{startedOn: string, madeAt: \DateTimeImmutable, plan: int}
     */
    private static function firstAfter(array $memberships, \DateTimeImmutable $start, string $day): ?array
    {
        foreach ($memberships as $membership) {
            if ($membership['startedOn'] >= $day && $membership['madeAt'] > $start) {
                return $membership;
            }
        }

        return null;
    }

    /**
     * For each person, the first of their sessions at whose start no membership covered them in good
     * standing or in grace. The one decider of standing reads a membership's paid days whole, so a
     * membership made after the start that pays for its day would read as covering the start: a person
     * the decider gives good or grace at the start is still a nonmember then where it gave neither at the
     * end of the day before, and no membership of theirs made by the start started on its day. The
     * standings at each session's start and at each session's day before, for the people asked about it, are
     * read together, in a number of statements that does not grow with the moments.
     *
     * @param  array<int, list<array{session: int, start: \DateTimeImmutable, membership: array{startedOn: string, madeAt: \DateTimeImmutable, plan: int}}>>  $asked  Each person's sessions, by their row keys, the first first.
     * @param  array<int, Person>  $people  The people, by row key.
     * @param  array<int, list<array{startedOn: string, madeAt: \DateTimeImmutable, plan: int}>>  $joined  Each person's memberships ({@see joinedBy()}).
     * @return array<int, array{session: int, start: \DateTimeImmutable, membership: array{startedOn: string, madeAt: \DateTimeImmutable, plan: int}}> By the people's row keys.
     */
    private function firstWhileNotMember(array $asked, array $people, array $joined): array
    {
        $moments = [];
        foreach ($asked as $personKey => $sessions) {
            foreach ($sessions as $session) {
                $before = $this->days->momentOf(self::dayBefore($this->days->dayOf($session['start'])));
                foreach ([$session['start'], $before] as $moment) {
                    $text = $moment->format(self::MOMENT_FORMAT);
                    $moments[$text]['at'] = $moment;
                    $moments[$text]['people'][$personKey] = $people[$personKey];
                }
            }
        }
        $texts = array_keys($moments);
        $member = [];
        foreach ($this->statuses->getStatusesAtMoments(array_map(static fn (array $asking): array => ['people' => array_values($asking['people']), 'at' => $asking['at']], array_values($moments))) as $position => $statuses) {
            foreach ($statuses as $personKey => $status) {
                $member[$texts[$position]][$personKey] = $status === MembershipStatus::Good || $status === MembershipStatus::Grace;
            }
        }
        $found = [];
        foreach ($asked as $personKey => $sessions) {
            foreach ($sessions as $session) {
                $day = $this->days->dayOf($session['start']);
                $atStart = $member[$session['start']->format(self::MOMENT_FORMAT)][$personKey] ?? false;
                $dayBefore = $member[$this->days->momentOf(self::dayBefore($day))->format(self::MOMENT_FORMAT)][$personKey] ?? false;
                $begunThatDay = array_filter($joined[$personKey] ?? [], static fn (array $membership): bool => $membership['startedOn'] === $day && $membership['madeAt'] <= $session['start']) !== [];
                if (! $atStart || (! $dayBefore && ! $begunThatDay)) {
                    $found[$personKey] = $session;

                    break;
                }
            }
        }

        return $found;
    }

    /**
     * The day before a day.
     *
     * @param  string  $day  The day, `Y-m-d`.
     */
    private static function dayBefore(string $day): string
    {
        return CarbonImmutable::parse($day)->subDay()->format('Y-m-d');
    }
}
