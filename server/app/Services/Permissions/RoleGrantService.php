<?php

declare(strict_types=1);

namespace App\Services\Permissions;

use App\Contracts\Permissions\SystemAdmins;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Models\People\Person;
use App\Models\Permissions\Role;
use App\Models\Permissions\RoleGrant;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Permissions\GivenRoleView;
use App\Support\Permissions\StartingRoles;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Psr\Clock\ClockInterface;

/**
 * The given roles (docs/design.md PRM-4, PRM-6, PRM-7, D141): the one place a role is given to a person,
 * its end changed, or ended, and where the holdings are found and listed. Whether the caller may do any
 * of it, which is the global admin permission's alone, is the permission function's, asked before.
 *
 * The rules a holder of that permission still meets are here. Nobody gives, changes or ends a role of
 * their own (`ownRoles`). A change that would leave nobody holding the global admin permission with no
 * end is refused (`lastSystemAdmin`). Every change takes the roles' lock (see {@see RoleService}) and
 * takes effect at once: on the person's next request. Giving a role the person already holds changes
 * nothing and answers the holding they have. Who gave a role is null where the command line gave it.
 */
final readonly class RoleGrantService implements SystemAdmins
{
    /**
     * @param  ConnectionInterface  $database  The transaction every change runs in.
     * @param  RoleService  $roles  The roles, and the lock.
     * @param  RoleHoldings  $holdings  Who holds what now.
     * @param  HoldingsMemo  $memo  Forgets what callers' roles gave, after a change.
     * @param  CursorPager  $pager  Pages the lists.
     * @param  ClockInterface  $clock  The time a holding is ended at.
     * @param  RoleUses  $uses  When each holding was last used.
     */
    public function __construct(
        private ConnectionInterface $database,
        private RoleService $roles,
        private RoleHoldings $holdings,
        private HoldingsMemo $memo,
        private CursorPager $pager,
        private ClockInterface $clock,
        private RoleUses $uses,
    ) {}

    /**
     * Give a person a role.
     *
     * @param  Person  $person  Who is given it, who stands.
     * @param  Role  $role  A role in use.
     * @param  ?\DateTimeImmutable  $endsAt  When it ends by itself; null to hold until ended.
     * @param  ?Person  $by  Who gives it; null for the command line or the system.
     * @return RoleGrant|Refusal A refusal with code `ownRoles` when the giver is the person.
     */
    public function give(Person $person, Role $role, ?\DateTimeImmutable $endsAt, ?Person $by): RoleGrant|Refusal
    {
        if ($by !== null && $by->id === $person->id) {
            return self::ownRoles();
        }

        return $this->database->transaction(function () use ($person, $role, $endsAt, $by): RoleGrant {
            $this->roles->lock();
            $held = $this->holdings->current()->where('person_id', $person->id)->where('role_id', $role->id)->orderBy('id')->first();
            if ($held !== null) {
                return $held;
            }
            $grant = new RoleGrant([
                'person_id' => $person->id,
                'role_id' => $role->id,
                'given_by_person_id' => $by?->id,
                'ends_at' => $endsAt === null ? null : CarbonImmutable::instance($endsAt)->utc(),
            ]);
            $grant->save();
            $this->memo->forget();

            return $grant;
        });
    }

    /**
     * Change when a holding ends.
     *
     * @param  RoleGrant  $grant  A holding that counts now.
     * @param  ?\DateTimeImmutable  $endsAt  Its new end; null to hold until ended.
     * @param  ?Person  $by  Who changes it.
     * @return RoleGrant|Refusal A refusal with code `ownRoles` for one's own holding, or `lastSystemAdmin`
     *                           when an end would leave nobody holding the global admin permission with
     *                           no end.
     */
    public function changeEnd(RoleGrant $grant, ?\DateTimeImmutable $endsAt, ?Person $by): RoleGrant|Refusal
    {
        if ($by !== null && $by->id === $grant->person_id) {
            return self::ownRoles();
        }

        return $this->database->transaction(function () use ($grant, $endsAt): RoleGrant|Refusal {
            $this->roles->lock();
            if ($endsAt !== null && $this->roles->wouldLeaveNoSystemAdmin($grant->id, null)) {
                return RoleService::lastSystemAdmin();
            }
            $grant->ends_at = $endsAt === null ? null : CarbonImmutable::instance($endsAt)->utc();
            $grant->save();
            $this->memo->forget();

            return $grant;
        });
    }

    /**
     * End a holding now.
     *
     * @param  RoleGrant  $grant  A holding that counts now.
     * @param  ?Person  $by  Who ends it.
     * @return true|Refusal A refusal with code `ownRoles` for one's own holding, or `lastSystemAdmin` when
     *                      it would leave nobody holding the global admin permission with no end.
     */
    public function end(RoleGrant $grant, ?Person $by): true|Refusal
    {
        if ($by !== null && $by->id === $grant->person_id) {
            return self::ownRoles();
        }

        return $this->database->transaction(function () use ($grant): true|Refusal {
            $this->roles->lock();
            if ($this->roles->wouldLeaveNoSystemAdmin($grant->id, null)) {
                return RoleService::lastSystemAdmin();
            }
            $grant->ends_at = CarbonImmutable::instance($this->clock->now())->utc();
            $grant->save();
            $this->memo->forget();

            return true;
        });
    }

    /**
     * Make a person a system admin from the server (OPS-31).
     *
     * @param  Person  $person  The person.
     */
    #[\Override]
    public function make(Person $person): RoleGrant
    {
        return $this->database->transaction(function () use ($person): RoleGrant {
            $this->roles->lock();
            $role = $this->roles->firstCarrying(Permission::SystemGlobalAdmin) ?? $this->roles->create(StartingRoles::systemAdmin());
            $grant = $this->give($person, $role, null, null);
            if ($grant instanceof Refusal) {
                throw new \LogicException('A role given by nobody is never refused as one\'s own.');
            }

            return $grant;
        });
    }

    /**
     * A person's holding that counts now, by its public id: null for one ended, another person's, or an
     * id of the wrong shape.
     *
     * @param  Person  $person  The person the path named.
     * @param  string  $publicId  The id as it arrived.
     */
    public function findCurrent(Person $person, string $publicId): ?RoleGrant
    {
        if (preg_match('/^[0-9A-Za-z]{22}$/', $publicId) !== 1) {
            return null;
        }

        return $this->holdings->current()->where('person_id', $person->id)->where('public_id', $publicId)->first();
    }

    /**
     * One page of the holdings that count now, oldest first: of one role, of one person, or every one.
     *
     * @param  PageRequest  $page  The page asked for.
     * @param  ?Role  $role  Only holdings of this role.
     * @param  ?Person  $person  Only this person's holdings.
     * @return Page<GivenRoleView>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function page(PageRequest $page, ?Role $role = null, ?Person $person = null): Page|Refusal
    {
        $query = $this->holdings->current()->orderBy('id');
        if ($role !== null) {
            $query->where('role_id', $role->id);
        }
        if ($person !== null) {
            $query->where('person_id', $person->id);
        }
        /** @var Builder<Model> $query The pager takes any model's query. */
        $found = $this->pager->page($query, $page);
        if ($found instanceof Refusal) {
            return $found;
        }
        /** @var list<RoleGrant> $grants */
        $grants = $found->items;

        return new Page($this->views($grants), $found->nextCursor);
    }

    /**
     * Holdings with what their answers name, and when each was last used.
     *
     * @param  list<RoleGrant>  $grants  The holdings.
     * @return list<GivenRoleView>
     *
     * @throws \LogicException When a holding names a role or a person that is not there, which the
     *                         foreign keys forbid.
     */
    public function views(array $grants): array
    {
        $roles = Role::query()->whereIn('id', array_map(static fn (RoleGrant $grant): int => $grant->role_id, $grants))->get()->keyBy('id');
        $personKeys = [];
        foreach ($grants as $grant) {
            $personKeys[] = $grant->person_id;
            if ($grant->given_by_person_id !== null) {
                $personKeys[] = $grant->given_by_person_id;
            }
        }
        $people = Person::query()->whereIn('id', array_values(array_unique($personKeys)))->get()->keyBy('id');
        $lastUsed = $this->uses->lastUsedAt(array_map(static fn (RoleGrant $grant): int => $grant->id, $grants));
        $views = [];
        foreach ($grants as $grant) {
            $role = $roles->get($grant->role_id);
            $person = $people->get($grant->person_id);
            $givenBy = $grant->given_by_person_id === null ? null : $people->get($grant->given_by_person_id);
            if (! $role instanceof Role || ! $person instanceof Person) {
                throw new \LogicException('A holding names its role and its person.');
            }
            $views[] = new GivenRoleView($grant, $role, $person, $givenBy instanceof Person ? $givenBy : null, ($lastUsed[$grant->id] ?? null)?->toDateTimeImmutable());
        }

        return $views;
    }

    /**
     * The refusal of a change to one's own roles.
     */
    private static function ownRoles(): Refusal
    {
        return new Refusal(RefusalCode::OwnRoles, 'Nobody changes their own roles. Another system admin can.', 'The person whose role it is is the caller.');
    }
}
