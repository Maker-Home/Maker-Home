<?php

declare(strict_types=1);

namespace Tests\Support\Permissions\Holders;

use App\Models\People\Person;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;

/**
 * The world the permission tests ask the API in: the sample set, and for each path parameter how its record is
 * chosen, and for each relationship who stands in it to which records.
 *
 * A record is chosen by a natural fact of it (a name, a title, a time it is about), never by its id, so the
 * same record is chosen on every run. A parameter whose records have no table of their own (a task, a
 * search's result, a key of a catalogue) is chosen from the list the API gives All permissions at the path
 * before it, first row first.
 *
 * A relationship is a set of callers and, for each, a filter: the rows the caller stands in it to, by the
 * column that names them (`people.id` for a person's own row, `person_id` for a record of a person,
 * `event_id` for a record of a class, `event_registrations.id` for a registration made for another). A parameter whose table has a column the filter names is chosen among
 * those rows; any other is chosen as for everyone.
 */
final class HolderWorld
{
    /** The tables of the parameters whose table is not the plural of their name. */
    private const array TABLES = [
        'personId' => 'people',
        'guardianPersonId' => 'people',
        'meetingId' => 'event_meetings',
        'hardwareId' => 'hardware',
        'roleGrantId' => 'role_grants',
        'planChangeId' => 'membership_plan_changes',
        'personalTokenId' => 'sign_in_sessions',
        'signInSessionId' => 'sign_in_sessions',
        'mergedPersonId' => 'people',
        'keepSignInOfPersonId' => 'people',
        'toPersonId' => 'people',
        'hardwareReleaseId' => 'hardware_releases',
        'releaseId' => 'hardware_releases',
        'resultId' => 'people',
    ];

    /** The values of the parameters that name a key of a fixed list rather than a record, and of a file's name. */
    private const array FIXED = ['lineType' => 'materialsFee', 'hardwareType' => 'reader', 'releaseVersion' => '0.4.0', 'documentFileName' => 'holders.png', 'taxClassKey' => 'holdersGoods', 'searchGroupKey' => 'people'];

    /** How many candidates of a parameter with a table are tried before the world says it has no record for a path. */
    private const int CANDIDATES = 4;

    /** How many candidates of a parameter read from a list are tried: every task list, for one with tasks. */
    private const int LISTED = 25;

    /** The columns that name a record's person, any of which a filter by person reads. */
    private const array SAME = ['person_id' => ['person_id', 'payer_person_id', 'for_person_id']];

    /**
     * The rows a table holds that no path of the API reaches, by the column that marks them when it holds a
     * value: a piece of hardware's own webhook subscription, which the subscriptions' operations answer as not
     * found for every caller (docs/design.md INT-8), so the world chooses one an admin made.
     */
    private const array UNREACHED = ['webhook_subscriptions' => 'hardware_id'];

    /** The columns a record is ordered by to choose one, the first a table has, before its key. */
    private const array NATURAL = ['name', 'title', 'display_name', 'key', 'task_list_key', 'starts_at', 'created_at'];

    /**
     * The condition, on a person `p`, that they hold no role and no certification that carries permissions: a
     * relationship's caller holds nothing but the relationship, so what a role gives is never measured as what
     * the relationship gives.
     */
    public static function noRole(): string
    {
        return 'not exists (select 1 from role_grants rg where rg.person_id = p.id and (rg.ends_at is null or rg.ends_at > '.self::now().'))'
            .' and not exists (select 1 from certification_holdings ch join certifications c on c.id = ch.certification_id where ch.person_id = p.id and ch.revoked_at is null'
            .' and exists (select 1 from certification_permissions a where a.certification_id = c.id))';
    }

    /**
     * The test's clock as a moment the database compares with, in place of the database's own `now()`: the
     * world is chosen at the moment the sample set was loaded under, never at the machine's.
     */
    public static function now(): string
    {
        return "timestamptz '".CarbonImmutable::now()->utc()->format('Y-m-d H:i:s.uP')."'";
    }

    /** @var array<string, ?string> The table of each parameter, null where it has none. */
    private array $tables = [];

    /** @var array<string, list<string>> The columns of each table. */
    private array $columns = [];

    /** @var array<string, list<int>> The callers of each relationship, by person key, set by the callers. */
    private array $made = [];

    /**
     * @param  ConnectionInterface  $db  The run's database.
     * @param  int  $subject  The person whose records everyone but a relationship's caller is asked about.
     */
    public function __construct(
        private readonly ConnectionInterface $db,
        public readonly int $subject,
    ) {}

    /**
     * Say who stands in a relationship that the callers make, as the holder of a role a task list is given to.
     *
     * @param  string  $relationship  The relationship.
     * @param  list<int>  $people  The people, by key.
     */
    public function standIn(string $relationship, array $people): void
    {
        $this->made[$relationship] = $people;
    }

    /**
     * The people who stand in a relationship to some record, by key, in the order they are tried.
     *
     * @param  string  $relationship  The relationship.
     * @return list<int>
     */
    public function callersOf(string $relationship): array
    {
        $q = fn (string $sql): array => array_values(array_map(static fn (object $row): int => (int) ((array) $row)['k'], $this->db->select($sql)));

        return array_slice(match ($relationship) {
            'own' => [$this->subject, ...$q('select p.id as k from people p join memberships m on m.person_id = p.id where m.canceled_at is null and '.self::noRole().' and p.date_of_birth < '.self::now().' - interval \'18 years\' and p.merged_into_person_id is null order by exists (select 1 from household_members x where x.person_id = p.id) desc, p.display_name limit 8')],
            'payer' => $q('select h.payer_person_id as k from households h join people p on p.id = h.payer_person_id where '.self::noRole().' and exists (select 1 from household_members x where x.household_id = h.id and x.person_id <> h.payer_person_id) order by (select display_name from people where id = h.payer_person_id) limit 8'),
            'householdAdult' => $q('select x.person_id as k from household_members x join households h on h.id = x.household_id join people p on p.id = x.person_id where x.person_id <> h.payer_person_id and '.self::noRole().' and p.date_of_birth < '.self::now().' - interval \'18 years\' order by p.display_name limit 8'),
            'householdUnder18' => $q('select x.person_id as k from household_members x join households h on h.id = x.household_id join people p on p.id = x.person_id where x.person_id <> h.payer_person_id and '.self::noRole().' and (p.date_of_birth is null or p.date_of_birth > '.self::now().' - interval \'18 years\') order by p.display_name limit 8'),
            'guardian' => $q('select distinct g.guardian_person_id as k, p.display_name from guardianships g join people p on p.id = g.guardian_person_id where '.self::noRole().' order by p.display_name limit 8'),
            'child' => $q('select g.person_id as k from guardianships g join people p on p.id = g.person_id where '.self::noRole().' order by p.display_name limit 8'),
            'instructor', 'student' => $q('select distinct i.person_id as k, p.display_name from event_instructors i join people p on p.id = i.person_id join events e on e.id = i.event_id where '.self::noRole().' and (e.published_at is not null or e.private)'
                ." and e.canceled_at is null and e.registration = 'here' and exists (select 1 from event_meetings m where m.event_id = e.id and m.ends_at > ".self::now().') order by p.display_name limit 8'),
            'courseInstructor' => $q('select distinct i.person_id as k, p.display_name from course_active_instructors i join people p on p.id = i.person_id where '.self::noRole().' order by p.display_name limit 8'),
            'registrar' => $q('select distinct r.registered_by_person_id as k, p.display_name from event_registrations r join people p on p.id = r.registered_by_person_id where r.reason is null and r.registered_by_person_id <> r.person_id and '.self::noRole().' order by p.display_name limit 8'),
            default => $this->made[$relationship] ?? [],
        }, 0, 8);
    }

    /**
     * The rows a caller stands in a relationship to, by the column that names them.
     *
     * @param  string  $relationship  The relationship.
     * @param  int  $caller  The caller's person, by key.
     * @return array<string, list<int>>
     */
    public function filterOf(string $relationship, int $caller): array
    {
        $q = fn (string $sql): array => array_values(array_map(static fn (object $row): int => (int) ((array) $row)['k'], $this->db->select($sql, [$caller])));
        $people = match ($relationship) {
            'own' => [$caller],
            'payer' => $q('select x.person_id as k from household_members x join households h on h.id = x.household_id where h.payer_person_id = ? and x.person_id <> h.payer_person_id order by x.person_id'),
            'householdAdult', 'householdUnder18' => $q('select x.person_id as k from household_members x join household_members me on me.household_id = x.household_id where me.person_id = ? and x.person_id <> me.person_id order by (x.person_id = (select payer_person_id from households where id = x.household_id)) desc, x.person_id'),
            'guardian' => $q('select person_id as k from guardianships where guardian_person_id = ? order by person_id'),
            'child' => $q('select guardian_person_id as k from guardianships where person_id = ? order by guardian_person_id'),
            'student' => $q('select distinct r.person_id as k from event_registrations r join event_instructors i on i.event_id = r.event_id where i.person_id = ? and r.person_id <> i.person_id and r.canceled_at is null order by r.person_id'),
            default => null,
        };
        if ($people !== null) {
            $households = $people === [] ? [] : array_values(array_map(static fn (object $row): int => (int) ((array) $row)['k'], $this->db->table('household_members')->whereIn('person_id', $people)->select('household_id as k')->distinct()->get()->all()));

            return ['people.id' => $people, 'person_id' => $people, 'households.id' => $households, 'household_id' => $households];
        }
        // An instructor reaches only a class that counts: shown, not canceled, registered for here, with a meeting
        // to come; one long over reaches nothing.
        $events = fn (): array => $q('select i.event_id as k from event_instructors i join events e on e.id = i.event_id where i.person_id = ? and (e.published_at is not null or e.private)'
            ." and e.canceled_at is null and e.registration = 'here' and exists (select 1 from event_meetings m where m.event_id = e.id and m.ends_at > ".self::now().') order by i.event_id');

        return match ($relationship) {
            // Whoever registered another person reaches that registration and the person registered, and nothing
            // else of theirs.
            'registrar' => [
                'event_registrations.id' => $q('select id as k from event_registrations where registered_by_person_id = ? and reason is null and person_id <> registered_by_person_id order by id'),
                'people.id' => $q('select distinct person_id as k from event_registrations where registered_by_person_id = ? and reason is null and person_id <> registered_by_person_id order by person_id'),
            ],
            'instructor' => ['events.id' => $events(), 'event_id' => $events()],
            'courseInstructor' => ['courses.id' => $q('select course_id as k from course_active_instructors where person_id = ? order by course_id'), 'course_id' => $q('select course_id as k from course_active_instructors where person_id = ? order by course_id')],
            'taskListRole' => ['task_lists.id' => $q('select q.task_list_id as k from task_list_roles q join role_grants g on g.role_id = q.role_id where g.person_id = ? order by q.task_list_id')],
            // A manager of agreements reaches a document that must be signed; a steward one that need not be, goes
            // with a certification and with no course, and is not retired. Each holds their permission for every
            // record, so the caller does not narrow it.
            'agreementManager' => $this->documents('d.signing'),
            'certificationSteward' => $this->documents('not d.signing and not d.in_menu and d.retired_at is null and exists (select 1 from certification_documents c where c.document_id = d.id)'
                .' and not exists (select 1 from course_documents c where c.document_id = d.id)'),
            default => [],
        };
    }

    /**
     * The filter of the documents that meet a condition on a document `d`, and of what is under them.
     *
     * @param  string  $condition  The condition.
     * @return array<string, list<int>>
     */
    private function documents(string $condition): array
    {
        $keys = array_values(array_map(static fn (object $row): int => (int) ((array) $row)['k'], $this->db->select('select d.id as k from documents d where '.$condition.' order by d.id')));

        return ['documents.id' => $keys, 'document_id' => $keys];
    }

    /**
     * The people a relationship's caller is asked about, by key: the subject, and the first person each
     * relationship of a person's records reaches from its first caller, so a record made for each of them
     * is reached by every such relationship.
     *
     * @return list<int>
     */
    public function askedAbout(): array
    {
        $people = [$this->subject];
        foreach (['payer', 'householdAdult', 'householdUnder18', 'guardian', 'student'] as $relationship) {
            $caller = $this->callersOf($relationship)[0] ?? null;
            $reached = $caller === null ? null : ($this->filterOf($relationship, $caller)['people.id'][0] ?? null);
            if ($reached !== null) {
                $people[] = $reached;
            }
        }

        return array_values(array_unique($people));
    }

    /**
     * The filter of everyone who is not a relationship's caller: the subject's own records.
     *
     * @return array<string, list<int>>
     */
    public function everyone(): array
    {
        return $this->filterOf('own', $this->subject);
    }

    /**
     * Choose the record of each path parameter, in path order, each under the filter given for it and
     * under the records chosen before it. Where a later parameter has no record under an earlier choice,
     * the earlier parameter's next candidate is tried, so a task list with tasks or an event with purchases
     * is found.
     *
     * @param  list<string>  $parameters  The path's parameters.
     * @param  array<string, array<string, list<int>>>  $filters  The filter of each parameter; one not named takes everyone's.
     * @param  \Closure(string, array<string, string>): list<string>  $listed  Gives a parameter's candidates from the list at the path before it, as All permissions.
     * @param  list<string>  $filtered  Set to the parameters whose record was found under their filter.
     * @return ?array<string, string> The value of each parameter, or null where one has no record.
     */
    public function choose(array $parameters, array $filters, \Closure $listed, array &$filtered = []): ?array
    {
        $found = $this->chooseFrom($parameters, 0, $filters, $listed, [], [], []);
        $filtered = $found[1] ?? [];

        return $found[0] ?? null;
    }

    /**
     * A parameter's candidate other than the first, for a body that names a second record of a type: its
     * value, or null where the world holds fewer.
     *
     * @param  string  $parameter  The parameter.
     * @param  int  $index  Which candidate, from 0.
     * @param  \Closure(string, array<string, string>): list<string>  $listed  Gives a parameter's candidates from the list at the path before it.
     */
    public function nth(string $parameter, int $index, \Closure $listed): ?string
    {
        $table = $this->tableOf($parameter);
        if ($table === null) {
            return $listed($parameter, [])[$index] ?? null;
        }
        $rows = $this->pick($table, $this->everyone(), [], $index + 1);
        $rows = count($rows) > $index ? $rows : $this->pick($table, [], [], $index + 1);

        return isset($rows[$index]) ? (string) ((array) $rows[$index])['public_id'] : null;
    }

    /**
     * Choose the parameters from one on, given the values chosen before it.
     *
     * @param  list<string>  $parameters  The path's parameters.
     * @param  int  $at  The first parameter left to choose.
     * @param  array<string, array<string, list<int>>>  $filters  The filter of each parameter.
     * @param  \Closure(string, array<string, string>): list<string>  $listed  Gives a parameter's candidates.
     * @param  array<string, string>  $values  The values chosen before.
     * @param  array<string, int>  $keys  The records chosen before, by table.
     * @param  list<string>  $filtered  The parameters found under their filter so far.
     * @return ?array{0: array<string, string>, 1: list<string>}
     */
    private function chooseFrom(array $parameters, int $at, array $filters, \Closure $listed, array $values, array $keys, array $filtered): ?array
    {
        if ($at === count($parameters)) {
            return [$values, $filtered];
        }
        $parameter = $parameters[$at];
        if (isset(self::FIXED[$parameter])) {
            return $this->chooseFrom($parameters, $at + 1, $filters, $listed, [...$values, $parameter => self::FIXED[$parameter]], $keys, $filtered);
        }
        $table = $this->tableOf($parameter);
        if ($table === null) {
            foreach (array_slice($listed($parameter, $values), 0, self::LISTED) as $value) {
                $found = $this->chooseFrom($parameters, $at + 1, $filters, $listed, [...$values, $parameter => $value], $keys, $filtered);
                if ($found !== null) {
                    return $found;
                }
            }

            return null;
        }
        // The rows under the filter first, then any other, so a later parameter with no record under the first
        // choice is found under another.
        $under = array_map(static fn (object $row): array => [$row, true], $this->pick($table, $filters[$parameter] ?? $this->everyone(), $keys, self::CANDIDATES));
        $seen = array_map(static fn (array $row): int => (int) ((array) $row[0])['id'], $under);
        $other = array_filter($this->pick($table, [], $keys, self::CANDIDATES), static fn (object $row): bool => ! in_array((int) ((array) $row)['id'], $seen, true));
        foreach ([...$under, ...array_map(static fn (object $row): array => [$row, false], $other)] as [$row, $within]) {
            $within = $within && isset($filters[$parameter]);
            $found = $this->chooseFrom($parameters, $at + 1, $filters, $listed, [...$values, $parameter => (string) ((array) $row)['public_id']], [...$keys, $table => (int) ((array) $row)['id']], $within ? [...$filtered, $parameter] : $filtered);
            if ($found !== null) {
                return $found;
            }
        }

        return null;
    }

    /**
     * The table of a parameter's records, or null where it has none with a public id.
     *
     * @param  string  $parameter  The parameter.
     */
    public function tableOf(string $parameter): ?string
    {
        if (array_key_exists($parameter, $this->tables)) {
            return $this->tables[$parameter];
        }
        $table = null;
        if (isset(self::TABLES[$parameter])) {
            $table = self::TABLES[$parameter];
        } elseif (str_ends_with($parameter, 'Id')) {
            $base = strtolower((string) preg_replace('/(?<!^)[A-Z]/', '_$0', substr($parameter, 0, -2)));
            foreach ([$base.'s', $base.'es', str_ends_with($base, 'y') ? substr($base, 0, -1).'ies' : $base.'s'] as $candidate) {
                if (array_intersect(['id', 'public_id'], $this->columnsOf($candidate)) === ['id', 'public_id']) {
                    $table = $candidate;

                    break;
                }
            }
        }

        return $this->tables[$parameter] = $table;
    }

    /**
     * The person key of a record of people by its public id.
     *
     * @param  string  $publicId  The person's public id.
     */
    public function personKey(string $publicId): ?int
    {
        $key = $this->db->table('people')->where('public_id', $publicId)->value('id');

        return $key === null ? null : (int) $key;
    }

    /**
     * The first certification, in the world's natural order, that a person holds no unrevoked holding of, so a
     * grant to them is judged as a grant and never refused as one they hold already; null where they hold every
     * one, or the person is none.
     *
     * @param  string  $personId  The person's public id.
     */
    public function certificationNotHeldBy(string $personId): ?string
    {
        $key = $this->db->table('people')->where('public_id', $personId)->value('id');
        if ($key === null) {
            return null;
        }
        $query = $this->db->table('certifications as c')->select(['c.public_id'])
            ->whereNotExists(static fn (Builder $held): Builder => $held->from('certification_holdings as h')->whereColumn('h.certification_id', 'c.id')->where('h.person_id', $key)->whereNull('h.revoked_at'));
        $columns = $this->columnsOf('certifications');
        foreach (self::NATURAL as $column) {
            if (in_array($column, $columns, true)) {
                $query->orderBy('c.'.$column);

                break;
            }
        }
        $found = $query->orderBy('c.id')->value('c.public_id');

        return $found === null ? null : (string) $found;
    }

    /**
     * The public id of a person by key.
     *
     * @param  int  $key  The person's key.
     */
    public function personId(int $key): string
    {
        return (string) $this->db->table('people')->where('id', $key)->value('public_id');
    }

    /**
     * The first rows of a table, under a filter and the records chosen before it, by its natural order.
     *
     * @param  string  $table  The table.
     * @param  array<string, list<int>>  $filter  The rows allowed, by column.
     * @param  array<string, int>  $keys  The records chosen before, by table.
     * @param  int  $most  How many rows at most.
     * @return list<object>
     */
    private function pick(string $table, array $filter, array $keys, int $most): array
    {
        $columns = $this->columnsOf($table);
        $query = $this->db->table($table)->select(['id', 'public_id']);
        $under = $this->underColumns($table, $filter);
        $filtered = $under !== [];
        if ($filtered) {
            // A row is under the filter where any column the filter names holds one of its records.
            $query->where(static function (Builder $any) use ($under): void {
                foreach ($under as $one => $allowed) {
                    $any->orWhereIn($one, $allowed === [] ? [0] : $allowed);
                }
            });
        }
        if ($filter !== [] && ! $filtered) {
            return [];
        }
        foreach ($keys as $parent => $key) {
            foreach ($this->foreignColumns($parent) as $column) {
                if (in_array($column, $columns, true)) {
                    $query->where($column, $key);
                }
            }
        }
        if (in_array('merged_into_person_id', $columns, true)) {
            $query->whereNull('merged_into_person_id');
        }
        if (isset(self::UNREACHED[$table])) {
            $query->whereNull(self::UNREACHED[$table]);
        }
        $this->orderNaturally($query, $columns);

        return array_values($query->limit($most)->get()->all());
    }

    /**
     * The columns of a table a filter names, each with the records it allows: a row is under the filter where any
     * of them holds one of its records.
     *
     * @param  string  $table  The table.
     * @param  array<string, list<int>>  $filter  The rows allowed, by column.
     * @return array<string, list<int>>
     */
    private function underColumns(string $table, array $filter): array
    {
        $columns = $this->columnsOf($table);
        $under = [];
        foreach ($filter as $column => $allowed) {
            [$on, $name] = str_contains($column, '.') ? explode('.', $column, 2) : [null, $column];
            $names = $on === null && $table !== 'people' ? array_values(array_intersect(self::SAME[(string) $name] ?? [(string) $name], $columns)) : ($on === $table ? [$name] : []);
            foreach ($names as $one) {
                $under[(string) $one] = $allowed;
            }
        }

        return $under;
    }

    /**
     * Whether a filter can choose a parameter's record: its table has a column the filter names.
     *
     * @param  string  $parameter  The parameter.
     * @param  array<string, list<int>>  $filter  The rows allowed, by column.
     */
    public function reaches(string $parameter, array $filter): bool
    {
        $table = $this->tableOf($parameter);

        return $table !== null && $this->underColumns($table, $filter) !== [];
    }

    /**
     * Whether a parameter's record, by its public id, is under a filter; false where the filter cannot choose it.
     *
     * @param  string  $parameter  The parameter.
     * @param  string  $publicId  The record's public id.
     * @param  array<string, list<int>>  $filter  The rows allowed, by column.
     */
    public function isUnder(string $parameter, string $publicId, array $filter): bool
    {
        $table = $this->tableOf($parameter);
        $under = $table === null ? [] : $this->underColumns($table, $filter);
        if ($table === null || $under === []) {
            return false;
        }

        return $this->db->table($table)->where('public_id', $publicId)->where(static function (Builder $any) use ($under): void {
            foreach ($under as $one => $allowed) {
                $any->orWhereIn($one, $allowed === [] ? [0] : $allowed);
            }
        })->exists();
    }

    /**
     * The columns of another table that name a record of this one.
     *
     * @param  string  $table  The table named.
     * @return list<string>
     */
    private function foreignColumns(string $table): array
    {
        $singular = match (true) {
            $table === 'people' => 'person',
            str_ends_with($table, 'ies') => substr($table, 0, -3).'y',
            str_ends_with($table, 'ses') => substr($table, 0, -2),
            default => rtrim($table, 's'),
        };
        $short = (string) preg_replace('/^event_meeting$/', 'meeting', $singular);

        return array_values(array_unique([$singular.'_id', $short.'_id']));
    }

    /**
     * Order a query by the first natural column its table has, then by its key.
     *
     * @param  Builder  $query  The query.
     * @param  list<string>  $columns  The table's columns.
     */
    private function orderNaturally(Builder $query, array $columns): void
    {
        foreach (self::NATURAL as $column) {
            if (in_array($column, $columns, true)) {
                $query->orderBy($column);

                break;
            }
        }
        $query->orderBy('id');
    }

    /**
     * The columns of a table, none where it is not there.
     *
     * @param  string  $table  The table.
     * @return list<string>
     */
    private function columnsOf(string $table): array
    {
        return $this->columns[$table] ??= array_values(array_map(static fn (object $row): string => (string) ((array) $row)['column_name'], $this->db->select('select column_name from information_schema.columns where table_schema = current_schema() and table_name = ?', [$table])));
    }
}
