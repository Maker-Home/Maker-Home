<?php

declare(strict_types=1);

namespace App\Services\Permissions;

use App\Contracts\HookAnnouncer;
use App\Contracts\Permissions\HeldCertificationSources;
use App\Contracts\Permissions\NeededByRoles;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Certifications\CertificationState;
use App\Enums\Permissions\GivenRoleStatus;
use App\Enums\Permissions\UnmetNeedReason;
use App\Enums\WorkingTable;
use App\Models\Certifications\Certification;
use App\Models\People\Person;
use App\Models\Permissions\Role;
use App\Models\Permissions\RoleGrant;
use App\Models\Permissions\RoleNeededCertification;
use App\Models\Permissions\RolePermissionApart;
use App\Services\Audit\WorkingStore;
use App\Services\Memberships\MembershipDays;
use App\Support\Permissions\GrantNeeds;
use App\Support\Permissions\NeededStanding;
use App\Support\Permissions\UnmetNeed;
use App\Support\Refusal;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Query\Builder;

/**
 * The certifications a role needs (docs/design.md PRM-7, PRM-8, CERT-8, CERT-9), read when asked: what each
 * role needs, what each holding of a role lacks of it and when what it has stops, who would stop were a
 * role to need others, and which roles of a holder need a certification. Whether a holding counts is
 * {@see RoleHoldings::current()}'s alone, one condition for every reader; this class decides nothing of
 * it, and is where the answers and the words read what it lacks. What it needs is written by
 * {@see RoleService}, as the role is made or changed.
 *
 * A role that carries the global admin permission keeps working past a lapse, so a lapse never leaves
 * nobody able to act. For each of its holdings with no limit whose needed certification does not count,
 * `role.neededCertificationStopped` is announced at once when the certification is revoked, and by the
 * daily job ({@see announceStoppedSystemAdmins()}) once a day until it counts again: the claim of each
 * day is a row of the working table `role_need_announcements`, written in the transaction that
 * announces it, so a second run on a day announces nothing more.
 */
final readonly class RoleNeeds implements NeededByRoles
{
    /**
     * @param  ConnectionResolverInterface  $connections  The transaction of each announcement the job makes. Its default connection is asked at each call.
     * @param  RoleHoldings  $holdings  The holdings in date and those that count, and what a role gives.
     * @param  HeldCertificationSources  $certifications  Where each holder's holding of a needed certification stands.
     * @param  HookAnnouncer  $hooks  Announces a system admin's role kept working.
     * @param  WorkingStore  $store  Writes the claims of each day's announcement.
     * @param  MembershipDays  $days  The organization's today.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private RoleHoldings $holdings,
        private HeldCertificationSources $certifications,
        private HookAnnouncer $hooks,
        private WorkingStore $store,
        private MembershipDays $days,
    ) {}

    /**
     * The certifications each role needs, in the order they were made: two statements however many roles.
     *
     * @param  list<Role>  $roles  The roles.
     * @return array<int, list<Certification>> By the role's row key; one that needs none is left out.
     */
    public function of(array $roles): array
    {
        if ($roles === []) {
            return [];
        }
        $needed = $this->neededKeys(array_map(static fn (Role $role): int => $role->id, $roles));
        $certifications = $needed === [] ? [] : self::certifications(array_merge(...array_values($needed)));
        $of = [];
        foreach ($needed as $roleKey => $certificationKeys) {
            foreach ($certificationKeys as $certificationKey) {
                if (isset($certifications[$certificationKey])) {
                    $of[$roleKey][] = $certifications[$certificationKey];
                }
            }
        }

        return $of;
    }

    /**
     * The certifications some ids name, each in use, in the order they were sent: for a role to need, or a
     * preview of it. Held for share where asked, inside the change's transaction, so a deletion of one
     * waits for the change, and one that waited behind a deletion finds it deleted.
     *
     * @param  list<string>  $ids  The public ids sent, each once.
     * @param  bool  $hold  Whether to hold them for share.
     * @return list<Certification>|Refusal A refusal with code `unknownReference` naming the first field
     *                                     whose certification is deleted or was never made.
     */
    public function inUse(array $ids, bool $hold): array|Refusal
    {
        if ($ids === []) {
            return [];
        }
        $query = Certification::query()->whereIn('public_id', $ids)->whereNull('retired_at')->orderBy('id');
        $found = ($hold ? $query->sharedLock() : $query)->get()->keyBy('public_id');
        $certifications = [];
        foreach ($ids as $index => $id) {
            $certification = $found->get($id);
            if (! $certification instanceof Certification) {
                return new Refusal(RefusalCode::UnknownReference, 'There is no such certification.', "needsCertifications.{$index} names no certification in use.", ["needsCertifications.{$index}" => 'There is no such certification.']);
            }
            $certifications[] = $certification;
        }

        return $certifications;
    }

    /**
     * What each holding lacks of what its role needs, and the day what it has stops counting where that is
     * due (PRM-8, CERT-8): one statement where their roles need nothing, five at most however many
     * holdings. A holding of a role that carries the global admin permission answers what it lacks as any
     * other, and counts, since it keeps working.
     *
     * @param  list<RoleGrant>  $grants  The holdings.
     * @return array<int, GrantNeeds> By the holding's row key; every holding given is there.
     */
    public function lackingOf(array $grants): array
    {
        $needed = $grants === [] ? [] : $this->neededKeys(array_values(array_unique(array_map(static fn (RoleGrant $grant): int => $grant->role_id, $grants))));
        $lacking = [];
        if ($needed === []) {
            foreach ($grants as $grant) {
                $lacking[$grant->id] = GrantNeeds::none();
            }

            return $lacking;
        }
        $certificationKeys = array_values(array_unique(array_merge(...array_values($needed))));
        $certifications = self::certifications($certificationKeys);
        $standings = $this->certifications->neededStandings(array_values(array_unique(array_map(static fn (RoleGrant $grant): int => $grant->person_id, $grants))), $certificationKeys);
        $working = RolePermissionApart::query()->whereIn('role_id', array_keys($needed))->where('permission', Permission::SystemGlobalAdmin->value)->pluck('role_id')->all();
        foreach ($grants as $grant) {
            $unmet = [];
            $stopsOn = null;
            $stopping = [];
            foreach ($needed[$grant->role_id] ?? [] as $certificationKey) {
                $certification = $certifications[$certificationKey] ?? null;
                if ($certification === null) {
                    continue;
                }
                $standing = $standings[$grant->person_id][$certificationKey] ?? null;
                if ($standing === null || ! $standing->counts) {
                    $unmet[] = new UnmetNeed($certification, $standing?->stoppedOn, self::reason($certification, $standing));
                } elseif ($standing->stopsOn !== null && ($stopsOn === null || $standing->stopsOn <= $stopsOn)) {
                    $stopping = $standing->stopsOn === $stopsOn ? [...$stopping, $certification] : [$certification];
                    $stopsOn = $standing->stopsOn;
                }
            }
            $stopped = $unmet !== [] && ! in_array($grant->role_id, $working, true);
            $lacking[$grant->id] = new GrantNeeds($unmet, $stopsOn, $stopped ? GivenRoleStatus::Stopped : GivenRoleStatus::Counting, $stopping);
        }

        return $lacking;
    }

    /**
     * The need named when a person is refused a permission that a holding of theirs in date would give,
     * were a certification its role needs counting, with whether it was revoked: the first, in the order the certifications were
     * made, of the first such holding. Null where none would, so the refusal keeps its other words. Read
     * only on that refusal.
     *
     * @param  int  $personKey  The person's row key.
     * @param  Permission  $permission  The permission refused.
     */
    public function stoppedNaming(int $personKey, Permission $permission): ?UnmetNeed
    {
        foreach ($this->holdings->stopped()->where('person_id', $personKey)->orderBy('id')->get()->all() as $grant) {
            $role = $this->holdings->inUse()->whereKey($grant->role_id)->first();
            if (! $role instanceof Role || ! in_array($permission, $this->holdings->gives($role), true)) {
                continue;
            }
            $limit = $grant->limit();
            if ($limit === false || ($limit !== null && ! $limit->limits($permission))) {
                continue;
            }
            $unmet = $this->lackingOf([$grant])[$grant->id]->unmet[0] ?? null;
            if ($unmet !== null) {
                return $unmet;
            }
        }

        return null;
    }

    /**
     * Who holds a role in a way that counts now and would stop counting at once were the role to need
     * these certifications in place of what it needs: each person once, in the order they were recorded.
     * None for a role that carries the global admin permission, which keeps working. It writes nothing.
     *
     * @param  Role  $role  The role, in use.
     * @param  list<Certification>  $needs  The certifications it would need, each in use.
     * @return list<Person>
     */
    public function wouldStop(Role $role, array $needs): array
    {
        if ($needs === [] || self::carriesGlobalAdmin($role->id)) {
            return [];
        }
        $grants = $this->holdings->current()->where('role_id', $role->id)->orderBy('id')->get()->all();
        $personKeys = array_values(array_unique(array_map(static fn (RoleGrant $grant): int => $grant->person_id, $grants)));
        if ($personKeys === []) {
            return [];
        }
        $certificationKeys = array_map(static fn (Certification $certification): int => $certification->id, $needs);
        $standings = $this->certifications->neededStandings($personKeys, $certificationKeys);
        $stopping = [];
        foreach ($personKeys as $personKey) {
            foreach ($certificationKeys as $certificationKey) {
                if (! ($standings[$personKey][$certificationKey] ?? null)?->counts) {
                    $stopping[] = $personKey;

                    break;
                }
            }
        }
        if ($stopping === []) {
            return [];
        }

        return array_values(Person::query()->whereIn('id', $stopping)->orderBy('id')->get()->all());
    }

    /**
     * The roles in use that need each certification of each person and that the person holds in date:
     * three statements however many.
     *
     * @param  list<int>  $personKeys  The people's row keys.
     * @param  list<int>  $certificationKeys  The certifications' row keys.
     * @return array<int, array<int, list<Role>>>
     */
    #[\Override]
    public function rolesNeeding(array $personKeys, array $certificationKeys): array
    {
        if ($personKeys === [] || $certificationKeys === []) {
            return [];
        }
        $needs = RoleNeededCertification::query()->whereIn('certification_id', array_values(array_unique($certificationKeys)))
            ->whereIn('role_id', $this->holdings->inUse()->select('id'))->orderBy('id')->get(['role_id', 'certification_id'])->all();
        if ($needs === []) {
            return [];
        }
        $byRole = [];
        foreach ($needs as $need) {
            $byRole[$need->role_id][] = $need->certification_id;
        }
        $held = $this->holdings->inDate()->whereIn('person_id', array_values(array_unique($personKeys)))->whereIn('role_id', array_keys($byRole))->get(['person_id', 'role_id'])->all();
        $roles = $this->holdings->inUse()->whereIn('id', array_keys($byRole))->orderBy('id')->get()->all();
        $holding = [];
        foreach ($held as $grant) {
            $holding[$grant->person_id][$grant->role_id] = true;
        }
        $needing = [];
        foreach ($holding as $personKey => $roleKeys) {
            foreach ($roles as $role) {
                if (! isset($roleKeys[$role->id])) {
                    continue;
                }
                foreach ($byRole[$role->id] as $certificationKey) {
                    $needing[$personKey][$certificationKey][] = $role;
                }
            }
        }

        return $needing;
    }

    /**
     * The first role in use that needs a certification.
     *
     * @param  int  $certificationKey  The certification's row key.
     */
    #[\Override]
    public function roleNeeding(int $certificationKey): ?Role
    {
        return $this->holdings->inUse()
            ->whereIn('id', RoleNeededCertification::query()->where('certification_id', $certificationKey)->select('role_id'))
            ->orderBy('id')->first();
    }

    /**
     * Announce, inside the revocation's transaction, each holding of the person's with no limit, of a role
     * that carries the global admin permission and needs the certification, as kept working; each claimed
     * for today, so the daily job does not announce it again the same day.
     *
     * @param  int  $personKey  The holder's row key.
     * @param  int  $certificationKey  The certification's row key.
     */
    #[\Override]
    public function revoked(int $personKey, int $certificationKey): void
    {
        $grants = $this->systemAdminGrants()->where('person_id', $personKey)
            ->whereIn('role_id', RoleNeededCertification::query()->where('certification_id', $certificationKey)->select('role_id'))
            ->orderBy('id')->get()->all();
        foreach ($grants as $grant) {
            $this->announceOnce($grant, $certificationKey, true);
        }
    }

    /**
     * Announce every holding with no limit of a role that carries the global admin permission, for each
     * certification it needs that does not count for its holder now, that was not announced today: each
     * in a transaction of its own (PRM-7).
     *
     * @return int How many were announced now.
     */
    public function announceStoppedSystemAdmins(): int
    {
        $grants = array_values($this->systemAdminGrants()
            ->whereIn('role_id', RoleNeededCertification::query()->select('role_id'))
            ->orderBy('id')->get()->all());
        $byKey = [];
        foreach ($grants as $grant) {
            $byKey[$grant->id] = $grant;
        }
        $announced = 0;
        foreach ($this->lackingOf($grants) as $grantKey => $needs) {
            $grant = $byKey[$grantKey];
            foreach ($needs->unmet as $unmet) {
                if ($this->connections->connection()->transaction(fn (): bool => $this->announceOnce($grant, $unmet->certification->id, false))) {
                    $announced++;
                }
            }
        }

        return $announced;
    }

    /**
     * Claim today for a holding and a certification, and announce it where the claim is new, or always
     * where asked to.
     *
     * @param  RoleGrant  $grant  The holding.
     * @param  int  $certificationKey  The certification it lacks.
     * @param  bool  $always  Whether to announce it though it was announced today, as a revocation does.
     * @return bool Whether it was announced now.
     *
     * @throws \LogicException When the holding names a person or a role that is not there, or the
     *                         certification is not there, which the foreign keys forbid.
     */
    private function announceOnce(RoleGrant $grant, int $certificationKey, bool $always): bool
    {
        $today = $this->days->today();
        $claimed = $this->store->write(WorkingTable::RoleNeedAnnouncements, static fn (Builder $table): int => $table->insertOrIgnore([
            'role_grant_id' => $grant->id,
            'certification_id' => $certificationKey,
            'announced_on' => $today,
        ]));
        if ($claimed !== 1 && ! $always) {
            return false;
        }
        $person = Person::query()->whereKey($grant->person_id)->first();
        $role = Role::query()->whereKey($grant->role_id)->first();
        $certification = Certification::query()->whereKey($certificationKey)->first();
        if ($person === null || $role === null || $certification === null) {
            throw new \LogicException('A holding names its person and its role, and a need its certification.');
        }
        $this->hooks->announce(HookName::RoleNeededCertificationStopped, [
            'personId' => $person->public_id,
            'roleId' => $role->public_id,
            'certificationId' => $certification->public_id,
        ]);

        return true;
    }

    /**
     * The holdings in date with no limit of the roles in use that carry the global admin permission: those
     * that keep the system run, whatever they need.
     *
     * @return \Illuminate\Database\Eloquent\Builder<RoleGrant>
     */
    private function systemAdminGrants(): \Illuminate\Database\Eloquent\Builder
    {
        return $this->holdings->inDate()->whereNull('limit_type')
            ->whereIn('role_id', RolePermissionApart::query()->where('permission', Permission::SystemGlobalAdmin->value)->select('role_id'));
    }

    /**
     * Whether a role keeps working while a certification it needs does not count for its holder: one that
     * carries the global admin permission.
     *
     * @param  Role  $role  The role.
     */
    #[\Override]
    public function keepsWorking(Role $role): bool
    {
        return self::carriesGlobalAdmin($role->id);
    }

    /**
     * Why a needed certification does not count for a holder: deleted where the certification is, whatever
     * the holding, and where it was deleted between the two reads, so its holding was read with no state;
     * never held where they have no holding of it with a grant; otherwise the holding's state.
     *
     * @param  Certification  $certification  The certification, deleted or not.
     * @param  ?NeededStanding  $standing  Where the holder's holding of it stands; null where they have none with a grant.
     *
     * @throws \LogicException When the holding counts, which the caller rules out.
     */
    private static function reason(Certification $certification, ?NeededStanding $standing): UnmetNeedReason
    {
        if ($certification->retired_at !== null) {
            return UnmetNeedReason::Deleted;
        }
        if ($standing === null) {
            return UnmetNeedReason::NeverHeld;
        }

        return match ($standing->state) {
            CertificationState::Expired => UnmetNeedReason::Expired,
            CertificationState::Lapsed => UnmetNeedReason::Lapsed,
            CertificationState::Revoked => UnmetNeedReason::Revoked,
            // A holding read with no state is of a certification deleted since it was read here.
            null => UnmetNeedReason::Deleted,
            CertificationState::Current, CertificationState::DueForRenewal => throw new \LogicException('Only a holding that does not count has a reason.'),
        };
    }

    /**
     * Whether a role carries the global admin permission.
     *
     * @param  int  $roleKey  The role's row key.
     */
    private static function carriesGlobalAdmin(int $roleKey): bool
    {
        return RolePermissionApart::query()->where('role_id', $roleKey)->where('permission', Permission::SystemGlobalAdmin->value)->exists();
    }

    /**
     * The certifications some roles need, by row key, in the order they were made.
     *
     * @param  list<int>  $roleKeys  The roles' row keys.
     * @return array<int, list<int>> By the role's row key; one that needs none is left out.
     */
    private function neededKeys(array $roleKeys): array
    {
        $needed = [];
        foreach (RoleNeededCertification::query()->whereIn('role_id', $roleKeys)->orderBy('certification_id')->get(['role_id', 'certification_id']) as $need) {
            $needed[$need->role_id][] = $need->certification_id;
        }

        return $needed;
    }

    /**
     * Some certifications by row key, whether or not they are deleted.
     *
     * @param  list<int>  $keys  The row keys.
     * @return array<int, Certification>
     */
    private static function certifications(array $keys): array
    {
        if ($keys === []) {
            return [];
        }

        return Certification::query()->whereIn('id', array_values(array_unique($keys)))->get()->keyBy('id')->all();
    }
}
