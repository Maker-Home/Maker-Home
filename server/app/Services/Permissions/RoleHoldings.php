<?php

declare(strict_types=1);

namespace App\Services\Permissions;

use App\Contracts\Permissions\HeldCertificationSources;
use App\Contracts\Permissions\RoleGivings;
use App\Enums\Catalogue\Permission;
use App\Models\People\Person;
use App\Models\Permissions\Role;
use App\Models\Permissions\RoleGrant;
use App\Models\Permissions\RolePermissionApart;
use App\Support\Permissions\CertificationGiven;
use App\Support\Permissions\Holding;
use App\Support\Permissions\HoldingLimit;
use App\Support\Permissions\HoldingRef;
use App\Support\Permissions\LevelPermissions;
use App\Support\Permissions\LimitedGiving;
use App\Support\Permissions\PermissionGiving;
use App\Support\Permissions\PermissionHolding;
use App\Support\Permissions\PersonHoldings;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\QueryException;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * Who holds which roles and which certifications now, and what they give (docs/design.md PRM-1, PRM-4,
 * PRM-5, PRM-6, PRM-8), read from the rows when asked. A holding of a role counts from when it was given
 * until its end, and a retired role gives nothing. A holding of a certification counts while the
 * certifications part says so ({@see HeldCertificationSources}): current or due for renewal, of a
 * certification in use, with what it gives worked out there. What a role gives is
 * {@see LevelPermissions}'s answer for its levels and its permissions apart, so nothing here decides what
 * a level means. It reads and never writes.
 *
 * One loop reads both: each holding, of a role or of a certification, gives what it carries everywhere or
 * under its limits ({@see PermissionGiving::within()}), so the permission function, the second factor,
 * personal tokens and keys follow both through one answer. A person's role grants and their counting
 * certification holdings are read in one statement, so a person who holds no certification that carries
 * anything is answered in the statements a person with roles alone always was.
 *
 * A stored permission apart that the catalogue no longer holds gives nothing and is logged, so a key
 * renamed or removed in the code never stops the role's other permissions, or every request of its
 * holders; a change of the role clears it. A holding limited to a type of record the catalogue no longer
 * holds gives nothing at all, and is logged, so a rename never widens a limited holding.
 *
 * A limited holding is kept apart from what a person holds everywhere (PRM-5): it gives only the
 * permissions of its source that may be limited to the limit's type, each only under that limit, and
 * nothing else of its source. It never counts as the role held: not as a holder of the role in a set of
 * people, a notice's audience or a queue's workers ({@see wholeHoldings()}), and not as one who keeps the
 * system run ({@see lastingSystemAdmins()}). A holding whose type the catalogue no longer holds carries a
 * type all the same, so it is never counted as the role held either. A certification never counts as a
 * role held, limited or not.
 *
 * A role may need certifications (PRM-7): a holding of it counts only while each one it needs counts for
 * its holder, a condition of {@see current()} itself, so `of()`, `holders()`, {@see wholeHoldings()} and
 * every reader of who holds a role follow at the next call, and nothing is stored or undone when a
 * certification starts or stops counting. A role that carries the global admin permission keeps working
 * past a lapse. A holding in date that a needed certification stops is still the admin's to change or
 * end ({@see inDate()}, {@see stopped()}).
 */
final readonly class RoleHoldings implements RoleGivings
{
    /**
     * @param  ClockInterface  $clock  The time now, which decides which holdings have ended.
     * @param  LoggerInterface  $log  Where a stored permission the catalogue no longer holds is reported.
     * @param  HeldCertificationSources  $certifications  The holdings of certifications that count, and what each gives.
     * @param  ConnectionResolverInterface  $connections  The savepoint the read of both runs under inside a transaction. Its default connection is asked at each call.
     */
    public function __construct(
        private ClockInterface $clock,
        private LoggerInterface $log,
        private HeldCertificationSources $certifications,
        private ConnectionResolverInterface $connections,
    ) {}

    /**
     * What a person's roles and certifications give them now, a limited source kept apart
     * ({@see PersonHoldings}).
     *
     * @param  int  $personKey  The person's row key.
     *
     * @throws QueryException When the read fails for any reason but a pending migration of the certifications.
     */
    public function of(int $personKey): PersonHoldings
    {
        [$grants, $certified] = $this->rowsOf($personKey);
        $roles = $this->inUse()->whereIn('id', array_map(static fn (RoleGrant $grant): int => $grant->role_id, $grants))->orderBy('id')->get()->keyBy('id');
        $apart = $this->apartOf(array_values($roles->all()));
        $feed = [];
        foreach ($grants as $grant) {
            $role = $roles->get($grant->role_id);
            $limit = $this->limitOf($grant);
            if (! $role instanceof Role || $limit === false) {
                continue;
            }
            $carried = LevelPermissions::givenBy($role->levels(), $apart[$role->id] ?? []);
            $feed[] = new Holding($role, HoldingRef::roleGrant($grant->id), PermissionGiving::within($carried, $limit === null ? null : [$limit]), $limit === null);
        }
        foreach ($certified === [] ? [] : $this->certifications->sources($personKey, $certified) as $source) {
            $feed[] = new Holding($source->certification, $source->ref(), $source->givings, false);
        }

        return self::gathered($feed);
    }

    /**
     * What some holdings give together, the one loop over both sources: each permission given everywhere
     * with its roles and its certifications, each given only under limits with its limited sources, and
     * the sources held.
     *
     * @param  list<Holding>  $feed  The holdings, of roles first, each in the order of its rows.
     */
    private static function gathered(array $feed): PersonHoldings
    {
        $given = [];
        $certified = [];
        $limited = [];
        $held = [];
        $whole = [];
        $certifications = [];
        $certifiedHoldings = [];
        foreach ($feed as $holding) {
            $source = $holding->source;
            $everywhere = false;
            foreach ($holding->givings as $giving) {
                $key = $giving->permission->value;
                if ($giving->limit !== null) {
                    $limited[$key][] = new LimitedGiving($giving->limit, $source, $holding->ref);
                } elseif ($source instanceof Role) {
                    $everywhere = true;
                    if (! in_array($source, $given[$key] ?? [], true)) {
                        $given[$key][] = $source;
                    }
                } else {
                    $everywhere = true;
                    if (! in_array($source, $certified[$key] ?? [], true)) {
                        $certified[$key][] = $source;
                    }
                }
            }
            if ($source instanceof Role) {
                if ($holding->countsAsRoleHeld) {
                    $whole[$source->id][] = $holding->ref->key;
                }
                if ($holding->countsAsRoleHeld || $holding->givings !== []) {
                    $held[$source->id] = $source;
                }
            } elseif ($holding->givings !== []) {
                $certifications[$source->id] ??= $source;
                if ($everywhere) {
                    $certifiedHoldings[$source->id][] = $holding->ref->key;
                }
            }
        }
        $ordered = [];
        $orderedCertified = [];
        $orderedLimited = [];
        foreach (Permission::cases() as $permission) {
            $key = $permission->value;
            if (isset($given[$key]) || isset($certified[$key])) {
                if (isset($given[$key])) {
                    $ordered[$key] = $given[$key];
                }
                if (isset($certified[$key])) {
                    $orderedCertified[$key] = $certified[$key];
                }
            } elseif (isset($limited[$key])) {
                $orderedLimited[$key] = $limited[$key];
            }
        }

        ksort($held);

        return new PersonHoldings($ordered, array_values($held), $orderedLimited, $whole, $orderedCertified, array_values($certifications), $certifiedHoldings);
    }

    /**
     * A person's role grants that count now, and their holdings that count now of certifications that
     * carry anything, in one statement; the grants alone, read again, while the certifications' migration
     * is pending.
     *
     * @param  int  $personKey  The person's row key.
     * @return array{0: list<RoleGrant>, 1: array<int, int>} The grants by row key, and each counting
     *                                                       certification holding's row key to its certification's.
     *
     * @throws QueryException When the read fails for any reason but a pending migration of the certifications.
     */
    private function rowsOf(int $personKey): array
    {
        $grants = $this->current()->where('person_id', $personKey)->toBase()->select(['id', 'public_id', 'role_id', 'limit_type', 'limit_record']);
        $probe = $this->certifications->countingHoldingsOf($personKey);
        $rows = null;
        if ($probe !== null) {
            $both = (clone $grants)->selectRaw('NULL::bigint AS holding_key, NULL::bigint AS certification_key')
                ->unionAll($this->connections->connection()->table($probe, 'held')->selectRaw('NULL, NULL, NULL, NULL, NULL, held.holding_key, held.certification_key'));
            $read = static fn (): array => $both->get()->all();
            try {
                // Inside a transaction a failed statement would abort it, so the read has a savepoint.
                $rows = $this->connections->connection()->transactionLevel() > 0 ? $this->connections->connection()->transaction($read) : $read();
            } catch (QueryException $exception) {
                if (! $this->certifications->isPendingMigration($exception)) {
                    throw $exception;
                }
            }
        }
        $rows ??= $grants->get()->all();
        $grantRows = [];
        $certified = [];
        foreach ($rows as $row) {
            $values = (array) $row;
            if (isset($values['holding_key'])) {
                $certified[(int) $values['holding_key']] = (int) $values['certification_key'];

                continue;
            }
            unset($values['holding_key'], $values['certification_key']);
            $grantRows[(int) $values['id']] = $values;
        }
        ksort($grantRows);

        return [array_values(RoleGrant::hydrate(array_values($grantRows))->all()), $certified];
    }

    /**
     * What a person's roles alone give them now, each holding's permissions everywhere or under its
     * limit, as {@see of()} reads the roles: three statements at most, and one for a person who holds no
     * role.
     *
     * @param  int  $personKey  The person's row key.
     * @return list<PermissionGiving>
     */
    #[\Override]
    public function givenByRoles(int $personKey): array
    {
        $grants = $this->current()->where('person_id', $personKey)->orderBy('id')->get()->all();
        if ($grants === []) {
            return [];
        }
        $roles = $this->inUse()->whereIn('id', array_map(static fn (RoleGrant $grant): int => $grant->role_id, $grants))->orderBy('id')->get()->keyBy('id');
        $apart = $this->apartOf(array_values($roles->all()));
        $givings = [];
        foreach ($grants as $grant) {
            $role = $roles->get($grant->role_id);
            $limit = $this->limitOf($grant);
            if (! $role instanceof Role || $limit === false) {
                continue;
            }
            $givings = [...$givings, ...PermissionGiving::within(LevelPermissions::givenBy($role->levels(), $apart[$role->id] ?? []), $limit === null ? null : [$limit])];
        }

        return $givings;
    }

    /**
     * The permissions a role gives, in the catalogue's order.
     *
     * @param  Role  $role  The role.
     * @return list<Permission>
     */
    public function gives(Role $role): array
    {
        return LevelPermissions::givenBy($role->levels(), $this->apartOf([$role])[$role->id] ?? []);
    }

    /**
     * The permissions apart each role carries, in the catalogue's order.
     *
     * @param  list<Role>  $roles  The roles.
     * @return array<int, list<Permission>> Role row key to its permissions apart.
     */
    public function apartOf(array $roles): array
    {
        $carried = [];
        $rows = RolePermissionApart::query()->whereIn('role_id', array_map(static fn (Role $role): int => $role->id, $roles))->get();
        foreach ($rows as $row) {
            $permission = $row->catalogued();
            if ($permission === null) {
                $this->log->warning('A role carries a permission the catalogue no longer holds', ['rolePermissionApartId' => $row->public_id, 'permission' => $row->permission]);

                continue;
            }
            $carried[$row->role_id][] = $permission;
        }
        $ordered = [];
        foreach ($carried as $roleKey => $permissions) {
            $ordered[$roleKey] = array_values(array_filter(Permission::cases(), static fn (Permission $permission): bool => in_array($permission, $permissions, true)));
        }

        return $ordered;
    }

    /**
     * Everyone who holds a permission through their roles or their certifications now, with the roles and
     * the certifications that give it, in the order the people were first recorded. A person who holds it
     * only under limits is listed with those limits ({@see PermissionHolding}); a limited holding that
     * cannot give it is no holding of it.
     *
     * @param  Permission  $permission  The permission.
     * @return list<PermissionHolding>
     */
    public function holders(Permission $permission): array
    {
        $roles = array_values($this->inUse()->orderBy('id')->get()->all());
        $apart = $this->apartOf($roles);
        $giving = [];
        foreach ($roles as $role) {
            if (in_array($permission, LevelPermissions::givenBy($role->levels(), $apart[$role->id] ?? []), true)) {
                $giving[$role->id] = $role;
            }
        }
        $byPerson = [];
        $certifiedBy = [];
        $everywhere = [];
        $limits = [];
        foreach ($giving === [] ? [] : $this->current()->whereIn('role_id', array_keys($giving))->orderBy('person_id')->orderBy('role_id')->orderBy('id')->get() as $grant) {
            $limit = $this->limitOf($grant);
            if ($limit === false || ($limit !== null && ! $limit->limits($permission))) {
                continue;
            }
            $already = $byPerson[$grant->person_id] ?? [];
            if (! in_array($giving[$grant->role_id], $already, true)) {
                $byPerson[$grant->person_id] = [...$already, $giving[$grant->role_id]];
            }
            if ($limit !== null) {
                $limits[$grant->person_id][] = $limit;
            } else {
                $everywhere[$grant->person_id] = true;
            }
        }
        foreach ($this->certifications->holdersOf($permission) as $source) {
            foreach ($source->givings as $given) {
                if ($given->permission !== $permission) {
                    continue;
                }
                $certifiedBy[$source->personKey][] = [$source->certification, $source->holdingKey, $given->limit];
                if ($given->limit !== null) {
                    $limits[$source->personKey][] = $given->limit;
                } else {
                    $everywhere[$source->personKey] = true;
                }
            }
        }
        $personKeys = array_values(array_unique([...array_keys($byPerson), ...array_keys($certifiedBy)]));
        if ($personKeys === []) {
            return [];
        }
        sort($personKeys);
        $people = Person::query()->whereIn('id', $personKeys)->get()->keyBy('id');
        $holdings = [];
        foreach ($personKeys as $personKey) {
            $person = $people->get($personKey);
            if ($person instanceof Person) {
                $holdings[] = new PermissionHolding($person, $byPerson[$personKey] ?? [], isset($everywhere[$personKey]) ? [] : self::distinct($limits[$personKey] ?? []), CertificationGiven::gathered($certifiedBy[$personKey] ?? []));
            }
        }

        return $holdings;
    }

    /**
     * The people who hold the global admin permission through a holding with no end and no limit, leaving
     * out one holding or one role: whoever is left to keep the system run (PRM-7). A limited holding never
     * counts as the role held, whatever its type.
     *
     * @param  ?int  $exceptGrantKey  A holding to leave out, as though it had ended.
     * @param  ?int  $exceptRoleKey  A role to leave out, as though it no longer carried the permission.
     * @return list<int> The people's row keys.
     */
    public function lastingSystemAdmins(?int $exceptGrantKey = null, ?int $exceptRoleKey = null): array
    {
        $roleKeys = RolePermissionApart::query()->where('permission', Permission::SystemGlobalAdmin->value)
            ->whereIn('role_id', $this->inUse()->select('id'))->pluck('role_id')->all();
        $roleKeys = array_values(array_filter($roleKeys, static fn (int $roleKey): bool => $roleKey !== $exceptRoleKey));
        if ($roleKeys === []) {
            return [];
        }
        $query = $this->wholeHoldings()->whereNull('ends_at')->whereIn('role_id', $roleKeys);
        if ($exceptGrantKey !== null) {
            $query->where('id', '!=', $exceptGrantKey);
        }

        return array_values(array_unique(array_map('intval', $query->pluck('person_id')->all())));
    }

    /**
     * A holding's limit; false for one whose type the catalogue no longer holds, which gives nothing and
     * is logged, as a permission apart the catalogue no longer holds is.
     *
     * @param  RoleGrant  $grant  The holding.
     */
    private function limitOf(RoleGrant $grant): HoldingLimit|false|null
    {
        $limit = $grant->limit();
        if ($limit === false) {
            $this->log->warning('A holding carries a limit of a type the catalogue no longer holds', ['roleGrantId' => $grant->public_id, 'limitType' => $grant->limit_type]);
        }

        return $limit;
    }

    /**
     * Limits with each one once, in the order first met.
     *
     * @param  list<HoldingLimit>  $limits  The limits.
     * @return list<HoldingLimit>
     */
    private static function distinct(array $limits): array
    {
        $kept = [];
        foreach ($limits as $limit) {
            if (array_filter($kept, static fn (HoldingLimit $held): bool => $held->equals($limit)) === []) {
                $kept[] = $limit;
            }
        }

        return $kept;
    }

    /**
     * The holdings that count now: given, not yet at their end, of a role still in use, and of a role
     * whose needed certifications each count for the holder today (PRM-7, {@see meetingNeeds()}). The one
     * condition of a role held: what a person may do, and every reader of who holds a role, follow it at
     * the next call, and nothing is stored when a certification starts or stops counting.
     *
     * @return Builder<RoleGrant>
     */
    public function current(): Builder
    {
        return $this->meetingNeeds($this->inDate());
    }

    /**
     * The holdings in date: given, not yet at their end, of a role still in use, whether or not a
     * certification their role needs counts. What an admin gives, changes and ends, and what the list of
     * holdings shows with what each lacks; never what a holder may do, which is {@see current()}.
     *
     * @return Builder<RoleGrant>
     */
    public function inDate(): Builder
    {
        $now = CarbonImmutable::instance($this->clock->now())->utc()->format(Role::MOMENT_FORMAT);

        return RoleGrant::query()
            ->where(static function (Builder $query) use ($now): void {
                $query->whereNull('ends_at')->orWhere('ends_at', '>', $now);
            })
            ->whereIn('role_id', $this->inUse()->select('id'));
    }

    /**
     * The holdings in date that a certification their role needs stops: those of {@see inDate()} that
     * {@see current()} leaves out.
     *
     * @return Builder<RoleGrant>
     */
    public function stopped(): Builder
    {
        return $this->inDate()->whereExists(fn (QueryBuilder $needed): QueryBuilder => $this->unmetNeed($needed, null));
    }

    /**
     * Keep a query of holdings to those whose role's needed certifications each count for the holder on a
     * day (PRM-7): a `NOT EXISTS` over the role's needed certifications that lack a holding of the holder's
     * that counts, as the certifications part answers it ({@see HeldCertificationSources::countingHoldingOf()}).
     * A role that carries the global admin permission is left out of the condition, so a lapse never leaves
     * nobody able to act ({@see lastingSystemAdmins()}); its holders and the board are told instead. A role
     * that needs nothing is not touched by it.
     *
     * @param  Builder<RoleGrant>  $grants  A query of `role_grants`.
     * @param  ?string  $day  The day asked about, `Y-m-d`; null for the organization's today.
     * @return Builder<RoleGrant>
     */
    public function meetingNeeds(Builder $grants, ?string $day = null): Builder
    {
        return $grants->whereNotExists(fn (QueryBuilder $needed): QueryBuilder => $this->unmetNeed($needed, $day));
    }

    /**
     * The needed certifications of a holding's role, carried by no role that carries the global admin
     * permission, that the holder holds not counting on a day: the condition {@see meetingNeeds()} asks
     * there is none of, correlated to `role_grants`.
     *
     * @param  QueryBuilder  $needed  The subquery to fill.
     * @param  ?string  $day  The day asked about, `Y-m-d`; null for the organization's today.
     */
    private function unmetNeed(QueryBuilder $needed, ?string $day): QueryBuilder
    {
        return $needed->selectRaw('1')
            ->from('role_needed_certifications')
            ->whereColumn('role_needed_certifications.role_id', 'role_grants.role_id')
            ->whereNotExists(static fn (QueryBuilder $admin): QueryBuilder => $admin->selectRaw('1')->from('role_permissions_apart')
                ->whereColumn('role_permissions_apart.role_id', 'role_needed_certifications.role_id')
                ->where('role_permissions_apart.permission', Permission::SystemGlobalAdmin->value))
            ->whereNotExists($this->certifications->countingHoldingOf('role_grants.person_id', 'role_needed_certifications.certification_id', $day));
    }

    /**
     * The holdings that count now as their role held: those of {@see current()} that carry no limit. The
     * one condition every reader of who holds a role shares: the holders of a role as a set of people, a
     * notice's audience, a queue's workers, and those who keep the system run.
     *
     * @return Builder<RoleGrant>
     */
    public function wholeHoldings(): Builder
    {
        return $this->current()->whereNull('limit_type');
    }

    /**
     * The roles still in use.
     *
     * @return Builder<Role>
     */
    public function inUse(): Builder
    {
        return Role::query()->whereNull('retired_at');
    }
}
