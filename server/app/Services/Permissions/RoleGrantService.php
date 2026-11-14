<?php

declare(strict_types=1);

namespace App\Services\Permissions;

use App\Contracts\Permissions\SystemAdmins;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Models\People\Person;
use App\Models\Permissions\Role;
use App\Models\Permissions\RoleGrant;
use App\Services\People\StandingPeople;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Api\StandardRefusals;
use App\Support\Audit\RecordGone;
use App\Support\Permissions\GivenRoleView;
use App\Support\Permissions\StartingRoles;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Psr\Clock\ClockInterface;

/**
 * The given roles (docs/design.md PRM-4, PRM-6, PRM-7, D127, D141): the one place a role is given to a
 * person, its end changed, or ended, and where the holdings are found and listed. Whether the caller may
 * use the operation, which is the global admin permission's alone, is the permission function's, asked
 * before.
 *
 * The rules a holder of that permission still meets are here. Nobody gives, changes or ends a role of
 * their own (`ownRoles`). A change that would leave nobody holding the global admin permission with no
 * end is refused (`lastSystemAdmin`). Every change takes the roles' lock (see {@see RoleService}) and
 * reads what it decides on again once it holds it: the person given a role still stands, held so no
 * merge lands meanwhile; the role is still in use; the holding still counts; and the person making the
 * change still holds the global admin permission. Each change is applied to the row as stored, and takes
 * effect at once: on the person's next request.
 *
 * Giving a role the person already holds answers the holding they have when it ends when asked, and is
 * refused as `roleAlreadyHeld` when it ends otherwise, since the end is changed by changing the holding.
 * A role given and a holding ended are announced in the change's own transaction (`role.granted`,
 * `role.ended`, {@see RoleAnnouncements}); a holding that reaches its end by itself is announced by the
 * part's daily job. Who gave a role is null where the command line gave it.
 */
final readonly class RoleGrantService implements SystemAdmins
{
    /**
     * @param  ConnectionInterface  $database  The transaction every change runs in.
     * @param  RoleService  $roles  The roles, the lock, and whether the person acting may.
     * @param  RoleHoldings  $holdings  Who holds what now.
     * @param  HoldingsMemo  $memo  Forgets what callers' roles gave, after a change.
     * @param  CursorPager  $pager  Pages the lists.
     * @param  ClockInterface  $clock  The time a holding is ended at.
     * @param  RoleUses  $uses  When each holding was last used.
     * @param  StandingPeople  $standing  Holds the person given a role, who must still stand.
     * @param  RoleAnnouncements  $announcements  Announces a role given and a holding ended.
     */
    public function __construct(
        private ConnectionInterface $database,
        private RoleService $roles,
        private RoleHoldings $holdings,
        private HoldingsMemo $memo,
        private CursorPager $pager,
        private ClockInterface $clock,
        private RoleUses $uses,
        private StandingPeople $standing,
        private RoleAnnouncements $announcements,
    ) {}

    /**
     * Give a person a role.
     *
     * @param  Person  $person  Who is given it, who stands.
     * @param  Role  $role  A role in use.
     * @param  ?\DateTimeImmutable  $endsAt  When it ends by itself; null to hold until ended.
     * @param  ?Person  $by  Who gives it; null for the command line or the system.
     * @return RoleGrant|Refusal The holding, or a refusal: `ownRoles` when the giver is the person,
     *                           `malformed` for an end that is not later than now, which would give a
     *                           role that is over already, `unknownReference` for a role retired
     *                           meanwhile, `permissionMissing` when
     *                           the giver no longer holds the global admin permission, or
     *                           `roleAlreadyHeld` when the person holds the role with another end.
     *
     * @throws RecordGone When the person was merged into another meanwhile, which is answered as not found.
     */
    public function give(Person $person, Role $role, ?\DateTimeImmutable $endsAt, ?Person $by): RoleGrant|Refusal
    {
        if ($by !== null && $by->id === $person->id) {
            return self::ownRoles();
        }
        $end = $endsAt === null ? null : CarbonImmutable::instance($endsAt)->utc();
        if ($end !== null && ! $end->greaterThan($this->clock->now())) {
            return StandardRefusals::malformed(['endsAt' => 'A role ends later than now.'], 'endsAt is not later than now, so the role would be over before it was given.');
        }

        return $this->database->transaction(function () use ($person, $role, $end, $by): RoleGrant|Refusal {
            // The person's row before the roles' lock, the order a merge takes them in.
            $this->standing->hold($person);
            $this->roles->lock();
            $refused = $this->roles->refusalOfActing($by);
            if ($refused !== null) {
                return $refused;
            }
            if (! $this->holdings->inUse()->whereKey($role->id)->exists()) {
                return new Refusal(RefusalCode::UnknownReference, 'There is no such role.', 'roleId names no role in use.', ['roleId' => 'There is no such role.']);
            }
            $held = $this->holdings->current()->where('person_id', $person->id)->where('role_id', $role->id)->orderBy('id')->first();
            if ($held !== null) {
                return self::sameEnd($held->ends_at, $end) ? $held : new Refusal(
                    RefusalCode::RoleAlreadyHeld,
                    'This person holds this role already, until another time. Change when it ends instead.',
                    'The person holds the role with another end; changeGivenRole changes it.',
                );
            }
            $grant = new RoleGrant([
                'person_id' => $person->id,
                'role_id' => $role->id,
                'given_by_person_id' => $by?->id,
                'ends_at' => $end,
            ]);
            $grant->save();
            $this->memo->forget();
            $this->announcements->granted($grant);

            return $grant;
        });
    }

    /**
     * Change when a holding ends. An end at or before now ends the holding now, as {@see end()} does, and
     * announces it, so no holding is ended in the past without its `role.ended`.
     *
     * @param  RoleGrant  $grant  A holding that counts now.
     * @param  ?\DateTimeImmutable  $endsAt  Its new end; null to hold until ended.
     * @param  ?Person  $by  Who changes it; null for the command line or the system.
     * @return RoleGrant|Refusal The holding as stored now, or a refusal: `ownRoles` for one's own
     *                           holding, `notFound` for one that ended or moved meanwhile,
     *                           `permissionMissing` when the person changing it no longer holds the
     *                           global admin permission, or `lastSystemAdmin` when an end would leave
     *                           nobody holding that permission with no end.
     */
    public function changeEnd(RoleGrant $grant, ?\DateTimeImmutable $endsAt, ?Person $by): RoleGrant|Refusal
    {
        return $this->database->transaction(function () use ($grant, $endsAt, $by): RoleGrant|Refusal {
            $stored = $this->storedUnderLock($grant, $by);
            if ($stored instanceof Refusal) {
                return $stored;
            }
            if ($endsAt !== null && $this->roles->wouldLeaveNoSystemAdmin($stored->id, null)) {
                return RoleService::lastSystemAdmin();
            }
            $now = CarbonImmutable::instance($this->clock->now())->utc();
            $end = $endsAt === null ? null : CarbonImmutable::instance($endsAt)->utc();
            $endsNow = $end !== null && ! $end->greaterThan($now);
            $stored->ends_at = $endsNow ? $now : $end;
            $stored->save();
            $this->memo->forget();
            if ($endsNow) {
                $this->announcements->ended($stored);
            }

            return $stored;
        });
    }

    /**
     * End a holding now.
     *
     * @param  RoleGrant  $grant  A holding that counts now.
     * @param  ?Person  $by  Who ends it; null for the command line or the system.
     * @return true|Refusal A refusal: `ownRoles` for one's own holding, `notFound` for one that ended or
     *                      moved meanwhile, `permissionMissing` when the person ending it no longer holds
     *                      the global admin permission, or `lastSystemAdmin` when it would leave nobody
     *                      holding that permission with no end.
     */
    public function end(RoleGrant $grant, ?Person $by): true|Refusal
    {
        return $this->database->transaction(function () use ($grant, $by): true|Refusal {
            $stored = $this->storedUnderLock($grant, $by);
            if ($stored instanceof Refusal) {
                return $stored;
            }
            if ($this->roles->wouldLeaveNoSystemAdmin($stored->id, null)) {
                return RoleService::lastSystemAdmin();
            }
            $stored->ends_at = CarbonImmutable::instance($this->clock->now())->utc();
            $stored->save();
            $this->memo->forget();
            $this->announcements->ended($stored);

            return true;
        });
    }

    /**
     * Make a person a system admin from the server (OPS-31): a holding of the first role that carries the
     * global admin permission, with no end. A holding of it they have with an end has the end taken away.
     *
     * @param  Person  $person  The person.
     */
    #[\Override]
    public function make(Person $person): RoleGrant
    {
        return $this->database->transaction(function () use ($person): RoleGrant {
            $this->standing->hold($person);
            $this->roles->lock();
            $role = $this->roles->firstCarrying(Permission::SystemGlobalAdmin) ?? $this->roles->create(StartingRoles::systemAdmin());
            $held = $this->holdings->current()->where('person_id', $person->id)->where('role_id', $role->id)->orderBy('id')->first();
            $grant = $held === null ? $this->give($person, $role, null, null) : $this->changeEnd($held, null, null);
            if ($grant instanceof Refusal) {
                throw new \LogicException("A system admin made from the server is never refused: {$grant->devMessage}");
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
     * One page of the holdings that count now, oldest first: of one role, of one person, or every one,
     * and of the people a caller may be told of, before the page is cut (R129), so the pages and their
     * cursors count nobody else.
     *
     * @param  PageRequest  $page  The page asked for.
     * @param  ?Role  $role  Only holdings of this role.
     * @param  ?Person  $person  Only this person's holdings.
     * @param  ?\Closure(Person): bool  $shown  Whether a holder is one the caller may be told of; null for every one.
     * @return Page<GivenRoleView>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function page(PageRequest $page, ?Role $role = null, ?Person $person = null, ?\Closure $shown = null): Page|Refusal
    {
        $query = $this->holdings->current()->orderBy('id');
        if ($role !== null) {
            $query->where('role_id', $role->id);
        }
        if ($person !== null) {
            $query->where('person_id', $person->id);
        }
        if ($shown !== null) {
            $holders = Person::query()->whereIn('id', (clone $query)->reorder()->distinct()->pluck('person_id')->all())->get()->all();
            $query->whereIn('person_id', array_map(static fn (Person $holder): int => $holder->id, array_values(array_filter($holders, $shown))));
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
     * Take the roles' lock and read a holding again as it is stored: still counting and still the same
     * person's, the person acting still able to change it, and not their own.
     *
     * @param  RoleGrant  $grant  The holding as the request found it.
     * @param  ?Person  $by  Who changes it.
     * @return RoleGrant|Refusal The stored holding, or a refusal with code `permissionMissing`, `notFound`
     *                           or `ownRoles`.
     */
    private function storedUnderLock(RoleGrant $grant, ?Person $by): RoleGrant|Refusal
    {
        $this->roles->lock();
        $refused = $this->roles->refusalOfActing($by);
        if ($refused !== null) {
            return $refused;
        }
        $stored = $this->holdings->current()->whereKey($grant->id)->where('person_id', $grant->person_id)->first();
        if ($stored === null) {
            return StandardRefusals::notFound();
        }
        if ($by !== null && $by->id === $stored->person_id) {
            return self::ownRoles();
        }

        return $stored;
    }

    /**
     * Whether two ends are the same moment, no end included.
     *
     * @param  ?\DateTimeInterface  $held  The end the holding has.
     * @param  ?\DateTimeInterface  $asked  The end asked for.
     */
    private static function sameEnd(?\DateTimeInterface $held, ?\DateTimeInterface $asked): bool
    {
        if ($held === null || $asked === null) {
            return $held === $asked;
        }

        return CarbonImmutable::instance($held)->equalTo(CarbonImmutable::instance($asked));
    }

    /**
     * The refusal of a change to one's own roles.
     */
    private static function ownRoles(): Refusal
    {
        return new Refusal(RefusalCode::OwnRoles, 'Nobody changes their own roles. Another system admin can.', 'The person whose role it is is the caller.');
    }
}
