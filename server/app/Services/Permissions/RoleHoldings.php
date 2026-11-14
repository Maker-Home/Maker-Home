<?php

declare(strict_types=1);

namespace App\Services\Permissions;

use App\Enums\Catalogue\Permission;
use App\Models\People\Person;
use App\Models\Permissions\Role;
use App\Models\Permissions\RoleGrant;
use App\Models\Permissions\RolePermissionApart;
use App\Support\Permissions\HoldingLimit;
use App\Support\Permissions\LevelPermissions;
use App\Support\Permissions\LimitedGiving;
use App\Support\Permissions\PermissionHolding;
use App\Support\Permissions\PersonHoldings;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * Who holds which roles now, and what those roles give (docs/design.md PRM-4, PRM-6, PRM-8), read from
 * the rows when asked: a holding counts from when it was given until its end, and a retired role gives
 * nothing. What a role gives is {@see LevelPermissions}'s answer for its levels and its permissions
 * apart, so nothing here decides what a level means. It reads and never writes.
 *
 * A stored permission apart that the catalogue no longer holds gives nothing and is logged, so a key
 * renamed or removed in the code never stops the role's other permissions, or every request of its
 * holders; a change of the role clears it. A holding limited to a kind of record the catalogue no longer
 * holds gives nothing at all, and is logged, so a rename never widens a limited holding.
 *
 * A limited holding is kept apart from what a person holds everywhere (PRM-5): it gives only the
 * permissions of its role that may be limited to the limit's kind, each only under that limit, and
 * nothing else of its role. It never counts as the role held: not as a holder of the role in a set of
 * people, a notice's audience or a queue's workers ({@see wholeHoldings()}), and not as one who keeps the
 * system run ({@see lastingSystemAdmins()}). A holding whose kind the catalogue no longer holds carries a
 * kind all the same, so it is never counted as the role held either.
 */
final readonly class RoleHoldings
{
    /**
     * @param  ClockInterface  $clock  The time now, which decides which holdings have ended.
     * @param  LoggerInterface  $log  Where a stored permission the catalogue no longer holds is reported.
     */
    public function __construct(
        private ClockInterface $clock,
        private LoggerInterface $log,
    ) {}

    /**
     * What a person's roles give them now, a limited holding kept apart ({@see PersonHoldings}).
     *
     * @param  int  $personKey  The person's row key.
     */
    public function of(int $personKey): PersonHoldings
    {
        $grants = array_values($this->current()->where('person_id', $personKey)->orderBy('id')->get()->all());
        $roles = $this->inUse()->whereIn('id', array_map(static fn (RoleGrant $grant): int => $grant->role_id, $grants))->orderBy('id')->get()->keyBy('id');
        $apart = $this->apartOf(array_values($roles->all()));
        $given = [];
        $limited = [];
        $held = [];
        $whole = [];
        foreach ($grants as $grant) {
            $role = $roles->get($grant->role_id);
            $limit = $this->limitOf($grant);
            if (! $role instanceof Role || $limit === false) {
                continue;
            }
            $gives = false;
            foreach (LevelPermissions::givenBy($role->levels(), $apart[$role->id] ?? []) as $permission) {
                if ($limit === null) {
                    $gives = true;
                    if (! in_array($role, $given[$permission->value] ?? [], true)) {
                        $given[$permission->value][] = $role;
                    }
                } elseif ($limit->limits($permission)) {
                    $gives = true;
                    $limited[$permission->value][] = new LimitedGiving($limit, $role, $grant->id);
                }
            }
            if ($limit === null) {
                $whole[$role->id][] = $grant->id;
                $held[$role->id] = $role;
            } elseif ($gives) {
                $held[$role->id] = $role;
            }
        }
        $ordered = [];
        $orderedLimited = [];
        foreach (Permission::cases() as $permission) {
            if (isset($given[$permission->value])) {
                $ordered[$permission->value] = $given[$permission->value];
            } elseif (isset($limited[$permission->value])) {
                $orderedLimited[$permission->value] = $limited[$permission->value];
            }
        }

        ksort($held);

        return new PersonHoldings($ordered, array_values($held), $orderedLimited, $whole);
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
     * Everyone who holds a permission through their roles now, with the roles that give it, in the order
     * the people were first recorded. A person who holds it only through limited holdings is listed with
     * those limits ({@see PermissionHolding}); a limited holding that cannot give it is no holding of it.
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
        if ($giving === []) {
            return [];
        }
        $byPerson = [];
        $everywhere = [];
        $limits = [];
        foreach ($this->current()->whereIn('role_id', array_keys($giving))->orderBy('person_id')->orderBy('role_id')->orderBy('id')->get() as $grant) {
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
        $people = Person::query()->whereIn('id', array_keys($byPerson))->get()->keyBy('id');
        $holdings = [];
        foreach ($byPerson as $personKey => $personRoles) {
            $person = $people->get($personKey);
            if ($person instanceof Person) {
                $holdings[] = new PermissionHolding($person, $personRoles, isset($everywhere[$personKey]) ? [] : self::distinct($limits[$personKey] ?? []));
            }
        }

        return $holdings;
    }

    /**
     * The people who hold the global admin permission through a holding with no end and no limit, leaving
     * out one holding or one role: whoever is left to keep the system run (PRM-7). A limited holding never
     * counts as the role held, whatever its kind.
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
     * A holding's limit; false for one whose kind the catalogue no longer holds, which gives nothing and
     * is logged, as a permission apart the catalogue no longer holds is.
     *
     * @param  RoleGrant  $grant  The holding.
     */
    private function limitOf(RoleGrant $grant): HoldingLimit|false|null
    {
        $limit = $grant->limit();
        if ($limit === false) {
            $this->log->warning('A holding carries a limit of a kind the catalogue no longer holds', ['roleGrantId' => $grant->public_id, 'limitKind' => $grant->limit_kind]);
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
     * The holdings that count now: given, not yet at their end, of a role still in use.
     *
     * @return Builder<RoleGrant>
     */
    public function current(): Builder
    {
        $now = CarbonImmutable::instance($this->clock->now())->utc()->format(Role::MOMENT_FORMAT);

        return RoleGrant::query()
            ->where(static function (Builder $query) use ($now): void {
                $query->whereNull('ends_at')->orWhere('ends_at', '>', $now);
            })
            ->whereIn('role_id', $this->inUse()->select('id'));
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
        return $this->current()->whereNull('limit_kind');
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
