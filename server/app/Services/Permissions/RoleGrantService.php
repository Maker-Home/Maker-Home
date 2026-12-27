<?php

declare(strict_types=1);

namespace App\Services\Permissions;

use App\Contracts\Permissions\SystemAdmins;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Permissions\GrantType;
use App\Enums\Permissions\RoleGrantState;
use App\Models\People\Person;
use App\Models\Permissions\Role;
use App\Models\Permissions\RoleGrant;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\IntegrationKeys\KeyColumns;
use App\Services\IntegrationKeys\ResponsiblePerson;
use App\Services\People\UnmergedPeople;
use App\Support\ActedBy;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Api\StandardRefusals;
use App\Support\Audit\RecordGone;
use App\Support\Contract\AtMost;
use App\Support\Permissions\GrantLimit;
use App\Support\Permissions\GrantLimitRecords;
use App\Support\Permissions\RoleGrantView;
use App\Support\Permissions\StartingRoles;
use App\Support\PublicId;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Psr\Clock\ClockInterface;

/**
 * The one place a role is given to a person, its end or its limit changed, or ended, and where the holdings
 * are found and listed (PRM-4, PRM-5, PRM-6, PRM-7); whether the caller may use the operation, which is the
 * global admin permission's alone, is the permission function's, asked before.
 *
 * Nobody gives, changes or ends a role of their own, and an integration key is refused a holding of its
 * maker's as its maker would be (`ownRoles`). A change that would leave nobody holding the global admin
 * permission with no end is refused (`lastSystemAdmin`). Every change takes the roles' lock
 * ({@see RoleService}) and reads what it decides on again once it holds it: the person given a role still
 * stands, held so no merge lands meanwhile; the role is still in use; the holding still counts; and the
 * person making the change holds the global admin permission now. Each change is applied to the row as
 * stored and takes effect on the person's next request. A holding may carry a limit, one record of one type:
 * refused `limitNotAllowed` for a role that gives no permission that may be limited to that type, so a limit
 * never reads as limiting a holding it does not, and `unknownReference` for a record the part owning the type
 * does not answer for, both read under the lock; a person may hold one role under several limits, a holding
 * for each. Giving a role the person already holds under the same limit answers the holding they have where
 * it ends when asked, and is refused `roleAlreadyHeld` where it ends otherwise. A role given and a holding
 * ended are announced in the change's own transaction (`role.granted`, `role.ended`); a holding that reaches
 * its end by itself is announced by the part's daily job. Who gave a role is a person or an integration key,
 * and neither where the command line gave it.
 */
final readonly class RoleGrantService implements SystemAdmins
{
    /**
     * @param  ConnectionResolverInterface  $connections  The transaction every change runs in. Its default connection is asked at each call.
     * @param  RoleService  $roles  The roles, the lock, and whether the person acting may.
     * @param  RoleGrantReader  $roleGrants  Who holds what now.
     * @param  GrantsMemo  $memo  Forgets what callers' roles gave, after a change.
     * @param  CursorPager  $pager  Pages the lists.
     * @param  ClockInterface  $clock  The time a holding is ended at.
     * @param  GrantUses  $uses  When each holding was last used.
     * @param  UnmergedPeople  $standing  Holds the person given a role, who must still stand.
     * @param  RoleAnnouncements  $announcements  Announces a role given and a holding ended.
     * @param  GrantLimitRecords  $limitRecords  Whether a limit names a record that is there.
     * @param  ResponsiblePerson  $responsible  The person a change is made as: the person, or a key's maker.
     * @param  KeyColumns  $keyColumns  Writes who gave a role.
     * @param  IntegrationKeyService  $keys  The public id of the key that gave a role.
     * @param  RoleNeeds  $needs  What each holding lacks of the certifications its role needs.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private RoleService $roles,
        private RoleGrantReader $roleGrants,
        private GrantsMemo $memo,
        private CursorPager $pager,
        private ClockInterface $clock,
        private GrantUses $uses,
        private UnmergedPeople $standing,
        private RoleAnnouncements $announcements,
        private GrantLimitRecords $limitRecords,
        private ResponsiblePerson $responsible,
        private KeyColumns $keyColumns,
        private IntegrationKeyService $keys,
        private RoleNeeds $needs,
    ) {}

    /**
     * Give a person a role.
     *
     * @param  Person  $person  Who is given it, who stands.
     * @param  Role  $role  A role in use.
     * @param  ?\DateTimeImmutable  $endsAt  When it ends by itself; null to hold until ended.
     * @param  ActedBy  $by  Who gives it, a person or an integration key; the system for the command line.
     * @param  ?GrantLimit  $limit  The limit it carries; null for none.
     * @return RoleGrant|Refusal The holding, or a refusal: `ownRoles` when the giver, or the key's maker, is the person,
     *                           `invalidArgument` for an end that is not later than now, which would give a
     *                           role that is over already, `unknownReference` for a role retired
     *                           meanwhile or a limit's record that is not there, `permissionMissing` when
     *                           the giver does not hold the global admin permission now, `limitNotAllowed`
     *                           for a limit the role gives nothing under, or `roleAlreadyHeld` when the
     *                           person holds the role under the same limit with another end, or
     *                           `invalidArgument` for a new holding of a person who holds
     *                           {@see AtMost::MOST_IN_RECORD} roles now.
     *
     * @throws RecordGone When the person was merged into another meanwhile, which is answered as not found.
     */
    public function grantRole(Person $person, Role $role, ?\DateTimeImmutable $endsAt, ActedBy $by, ?GrantLimit $limit = null): RoleGrant|Refusal
    {
        if ($this->responsible->is($by, $person->id)) {
            return self::ownRoles();
        }
        $end = $endsAt === null ? null : CarbonImmutable::instance($endsAt)->utc();
        if ($end !== null && ! $end->greaterThan($this->clock->now())) {
            return StandardRefusals::invalidArgument(['endsAt' => 'The end time must be in the future.'], 'endsAt is not later than now, so the role would be over before it was given.');
        }

        return $this->connections->connection()->transaction(function () use ($person, $role, $end, $by, $limit): RoleGrant|Refusal {
            // The person's row before the roles' lock, the order a merge takes them in.
            $this->standing->hold($person);
            $this->roles->lock();
            $refused = $this->roles->refusalOfActing($by);
            if ($refused !== null) {
                return $refused;
            }
            if (! $this->roleGrants->inUse()->whereKey($role->id)->exists()) {
                return new Refusal(RefusalCode::UnknownReference, 'There is no such role.', 'roleId names no role in use.', ['roleId' => 'There is no such role.']);
            }
            $refused = $limit === null ? null : $this->refusalOfLimit($role, $limit);
            if ($refused !== null) {
                return $refused;
            }
            $held = $this->findGrantUnder($person, $role, $limit);
            if ($held === null && $this->roleGrants->inDate()->where('person_id', $person->id)->count() >= AtMost::MOST_IN_RECORD) {
                return new Refusal(RefusalCode::InvalidArgument, 'A person can hold at most '.AtMost::MOST_IN_RECORD.' roles at once. End one before you give another.', 'The person holds '.AtMost::MOST_IN_RECORD.' roles now, the most a person holds.');
            }
            if ($held !== null) {
                return self::sameEnd($held->ends_at, $end) ? $held : new Refusal(
                    RefusalCode::RoleAlreadyHeld,
                    'This person already has this role, until another time. Change when it ends instead.',
                    'The person holds the role under the same limit with another end; changeRoleGrant changes it.',
                );
            }
            $grant = new RoleGrant([
                'person_id' => $person->id,
                'role_id' => $role->id,
                ...$this->keyColumns->columns($by, 'role_grants', 'granted'),
                'ends_at' => $end,
                'limit_type' => $limit?->type->value,
                'limit_record' => $limit?->recordId,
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
     * @param  ActedBy  $by  Who changes it; the system for the command line.
     * @return RoleGrant|Refusal The holding as stored now, or a refusal as {@see change()} answers.
     */
    public function changeEnd(RoleGrant $grant, ?\DateTimeImmutable $endsAt, ActedBy $by): RoleGrant|Refusal
    {
        return $this->change($grant, $endsAt, $by);
    }

    /**
     * Change when a holding ends and, where asked, the limit it carries. An end at or before now ends the
     * holding now, as {@see end()} does, and announces it, so no holding is ended in the past without its
     * `role.ended`. A limit taken away gives the role's permissions everywhere, as giving it so would.
     *
     * @param  RoleGrant  $grant  A holding that counts now.
     * @param  ?\DateTimeImmutable  $endsAt  Its new end; null to hold until ended.
     * @param  ActedBy  $by  Who changes it; the system for the command line.
     * @param  bool  $changesLimit  Whether the limit is changed; when false the limit it has is kept.
     * @param  ?GrantLimit  $limit  The limit it carries from now on, where it is changed; null for none.
     * @return RoleGrant|Refusal The holding as stored now, or a refusal: `ownRoles` for one's own
     *                           holding, `notFound` for one that ended or moved meanwhile,
     *                           `permissionMissing` when the person changing it does not hold the
     *                           global admin permission now, `lastSystemAdmin` when an end would leave
     *                           nobody holding that permission with no end, `limitNotAllowed` for a limit
     *                           the role gives nothing under, `unknownReference` for a limit's record that
     *                           is not there, or `roleAlreadyHeld` when the person holds the role under
     *                           that limit already in another holding.
     */
    public function change(RoleGrant $grant, ?\DateTimeImmutable $endsAt, ActedBy $by, bool $changesLimit = false, ?GrantLimit $limit = null): RoleGrant|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($grant, $endsAt, $by, $changesLimit, $limit): RoleGrant|Refusal {
            $stored = $this->storedUnderLock($grant, $by);
            if ($stored instanceof Refusal) {
                return $stored;
            }
            if ($endsAt !== null && $this->roles->wouldLeaveNoSystemAdmin($stored->id, null)) {
                return RoleService::lastSystemAdmin();
            }
            if ($changesLimit) {
                $refused = $this->refusalOfLimitChange($stored, $limit);
                if ($refused !== null) {
                    return $refused;
                }
                $stored->limit_type = $limit?->type->value;
                $stored->limit_record = $limit?->recordId;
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
     * @param  ActedBy  $by  Who ends it; the system for the command line.
     * @return true|Refusal A refusal: `ownRoles` for one's own holding, `notFound` for one that ended or
     *                      moved meanwhile, `permissionMissing` when the person ending it does not hold
     *                      the global admin permission now, or `lastSystemAdmin` when it would leave nobody
     *                      holding that permission with no end.
     */
    public function end(RoleGrant $grant, ActedBy $by): true|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($grant, $by): true|Refusal {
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
     * global admin permission, with no end and no limit. A holding of it they have with no limit and an
     * end has the end taken away.
     *
     * @param  Person  $person  The person.
     */
    #[\Override]
    public function grant(Person $person): RoleGrant
    {
        return $this->connections->connection()->transaction(function () use ($person): RoleGrant {
            $this->standing->hold($person);
            $this->roles->lock();
            $role = $this->roles->firstCarrying(Permission::SystemGlobalAdmin) ?? $this->roles->create(StartingRoles::systemAdmin());
            $held = $this->findGrantUnder($person, $role, null);
            $grant = $held === null ? $this->grantRole($person, $role, null, ActedBy::system()) : $this->changeEnd($held, null, ActedBy::system());
            if ($grant instanceof Refusal) {
                throw new \LogicException("A system admin made from the server is never refused: {$grant->devMessage}");
            }

            return $grant;
        });
    }

    /**
     * A person's holding in date, by its public id, one a certification its role needs stops included, so
     * an admin still changes or ends it: null for one ended, another person's, or an id of the wrong shape.
     *
     * @param  Person  $person  The person the path named.
     * @param  string  $publicId  The id as it arrived.
     */
    public function findCurrent(Person $person, string $publicId): ?RoleGrant
    {
        if (! PublicId::isWellFormed($publicId)) {
            return null;
        }

        return $this->roleGrants->inDate()->where('person_id', $person->id)->where('public_id', $publicId)->first();
    }

    /**
     * One page of the holdings that count now, or of those in date that a certification their role needs
     * stops (PRM-7), oldest first: of one role, of one person, or every one,
     * and of the holders whose mention a caller is given ({@see PersonMentions}), before the page is cut, so
     * the pages and their cursors count nobody else.
     *
     * @param  PageRequest  $page  The page asked for.
     * @param  ?Role  $role  Only holdings of this role.
     * @param  ?Person  $person  Only this person's holdings.
     * @param  ?\Closure(Person): bool  $shown  Whether the caller is given a mention of a holder; null for every one.
     * @param  RoleGrantState  $status  The holdings that count, or those in date that a certification their role needs stops (PRM-7).
     * @return Page<RoleGrantView>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function page(PageRequest $page, ?Role $role = null, ?Person $person = null, ?\Closure $shown = null, RoleGrantState $status = RoleGrantState::Counting): Page|Refusal
    {
        $query = ($status === RoleGrantState::Stopped ? $this->roleGrants->stopped() : $this->roleGrants->current())->orderBy('id');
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

        return $found->withItems($this->views($grants));
    }

    /**
     * Every holding of a person in date, oldest first, one a certification its role needs stops included,
     * which its answer says, with what its answer names: the roles they
     * hold, which no rule lets grow past the roles there are, read in the same few statements however many.
     *
     * @param  Person  $person  The person.
     * @return list<RoleGrantView>
     */
    public function listGrantedRoles(Person $person): array
    {
        /** @var list<RoleGrant> $grants */
        $grants = array_values($this->roleGrants->inDate()->where('person_id', $person->id)->orderBy('id')->get()->all());

        return $grants === [] ? [] : $this->views($grants);
    }

    /**
     * Holdings with what their answers name, when each was last used, and what each lacks of the
     * certifications its role needs.
     *
     * @param  list<RoleGrant>  $grants  The holdings.
     * @return list<RoleGrantView>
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
            if ($grant->granted_by_person_id !== null) {
                $personKeys[] = $grant->granted_by_person_id;
            }
        }
        $people = Person::query()->whereIn('id', array_values(array_unique($personKeys)))->get()->keyBy('id');
        $lastUsed = $this->uses->lastUsedAt(GrantType::RoleGrant, array_map(static fn (RoleGrant $grant): int => $grant->id, $grants));
        $keyIds = $this->keys->referencesOf(array_map(static fn (RoleGrant $grant): ?int => $grant->granted_by_integration_key_id, $grants));
        $lacking = $this->needs->lackingOf($grants);
        $views = [];
        foreach ($grants as $grant) {
            $role = $roles->get($grant->role_id);
            $person = $people->get($grant->person_id);
            $grantedBy = $grant->granted_by_person_id === null ? null : $people->get($grant->granted_by_person_id);
            if (! $role instanceof Role || ! $person instanceof Person) {
                throw new \LogicException('A holding names its role and its person.');
            }
            $views[] = new RoleGrantView($grant, $role, $person, $grantedBy instanceof Person ? $grantedBy : null, ($lastUsed[$grant->id] ?? null)?->toDateTimeImmutable(), $grant->granted_by_integration_key_id === null ? null : ($keyIds[$grant->granted_by_integration_key_id] ?? null), $lacking[$grant->id] ?? null);
        }

        return $views;
    }

    /**
     * Take the roles' lock and read a holding again as it is stored: still counting and still the same
     * person's, the person acting still able to change it, and not their own.
     *
     * @param  RoleGrant  $grant  The holding as the request found it.
     * @param  ActedBy  $by  Who changes it.
     * @return RoleGrant|Refusal The stored holding, or a refusal with code `permissionMissing`, `notFound`
     *                           or `ownRoles`.
     */
    private function storedUnderLock(RoleGrant $grant, ActedBy $by): RoleGrant|Refusal
    {
        $this->roles->lock();
        $refused = $this->roles->refusalOfActing($by);
        if ($refused !== null) {
            return $refused;
        }
        $stored = $this->roleGrants->inDate()->whereKey($grant->id)->where('person_id', $grant->person_id)->first();
        if ($stored === null) {
            return StandardRefusals::notFound();
        }
        if ($this->responsible->is($by, $stored->person_id)) {
            return self::ownRoles();
        }

        return $stored;
    }

    /**
     * The person's holding of a role that counts now under exactly this limit, or with none where none is
     * asked; null for none.
     *
     * @param  Person  $person  The person.
     * @param  Role  $role  The role.
     * @param  ?GrantLimit  $limit  The limit; null for a holding with none.
     * @param  ?int  $exceptKey  A holding to leave out.
     */
    private function findGrantUnder(Person $person, Role $role, ?GrantLimit $limit, ?int $exceptKey = null): ?RoleGrant
    {
        $query = $this->roleGrants->inDate()->where('person_id', $person->id)->where('role_id', $role->id)->orderBy('id');
        if ($exceptKey !== null) {
            $query->whereKeyNot($exceptKey);
        }
        foreach ($query->get() as $held) {
            $heldLimit = $held->limit();
            if ($heldLimit === false) {
                continue;
            }
            if ($limit === null ? $heldLimit === null : $limit->equals($heldLimit)) {
                return $held;
            }
        }

        return null;
    }

    /**
     * Why a role cannot be held under a limit: it gives no permission that may be limited to the limit's
     * type, or the limit's record is not there; null where it can.
     *
     * @param  Role  $role  The role.
     * @param  GrantLimit  $limit  The limit.
     */
    private function refusalOfLimit(Role $role, GrantLimit $limit): ?Refusal
    {
        if (array_filter($this->roleGrants->listGrantedPermissions($role), $limit->limits(...)) === []) {
            return new Refusal(
                RefusalCode::LimitNotAllowed,
                'This role gives nothing that can be limited to one record of that type.',
                "The role gives no permission that may be limited to {$limit->type->value}.",
                ['limit.type' => 'This role cannot be limited to that type of record.'],
            );
        }
        if (! $this->limitRecords->exists($limit)) {
            return new Refusal(RefusalCode::UnknownReference, 'There is no such record to limit the role to.', 'limit.recordId names no record of that type.', ['limit.recordId' => 'There is no such record.']);
        }

        return null;
    }

    /**
     * Why a holding cannot be changed to carry a limit, or none: as {@see refusalOfLimit()} answers, or
     * the person holds its role under that limit in another holding already.
     *
     * @param  RoleGrant  $grant  The holding, as stored and locked.
     * @param  ?GrantLimit  $limit  The limit it is to carry; null for none.
     */
    private function refusalOfLimitChange(RoleGrant $grant, ?GrantLimit $limit): ?Refusal
    {
        $role = Role::query()->whereKey($grant->role_id)->first();
        $person = Person::query()->whereKey($grant->person_id)->first();
        if (! $role instanceof Role || ! $person instanceof Person) {
            throw new \LogicException('A holding names its role and its person.');
        }
        $refused = $limit === null ? null : $this->refusalOfLimit($role, $limit);
        if ($refused !== null) {
            return $refused;
        }
        if ($this->findGrantUnder($person, $role, $limit, $grant->id) !== null) {
            return new Refusal(RefusalCode::RoleAlreadyHeld, 'This person already has this role under that limit.', 'Another holding of the role carries that limit.');
        }

        return null;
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
