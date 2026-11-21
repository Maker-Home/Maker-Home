<?php

declare(strict_types=1);

namespace App\Services\Certifications;

use App\Contracts\HookAnnouncer;
use App\Contracts\Permissions\HoldingsCache;
use App\Enums\Catalogue\Area as PermissionArea;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Level;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Certifications\PermissionsWithin;
use App\Enums\Permissions\GivenWithin;
use App\Models\Certifications\Certification;
use App\Models\Certifications\CertificationPermissionApart;
use App\Models\Courses\Course;
use App\Services\IntegrationKeys\ResponsiblePerson;
use App\Services\Permissions\RoleService;
use App\Support\ActedBy;
use App\Support\Api\StandardRefusals;
use App\Support\Certifications\CertificationPermissionSet;
use App\Support\Certifications\CertificationPermissionsPreview;
use App\Support\Permissions\AreaLevels;
use App\Support\Permissions\PermissionGiving;
use App\Support\Permissions\PermissionSetRules;
use App\Support\Refusal;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * What a certification carries, as a system admin sets it (docs/design.md PRM-3, PRM-5, PRM-7, CERT-1):
 * the one place it is written, and the guard on what else of a certification could lengthen what it
 * gives.
 *
 * A set is whole: a level in each area, the permissions that stand apart, and where they reach. It runs
 * under the lock every change of a role or a holding takes ({@see RoleService::LOCK}), and reads again
 * under it that the person or the integration key still holds the global admin permission, then takes the
 * certification's row for update, so a set and a change of the certification take turns. It is refused
 * where it carries the global admin permission, which a certification never carries since it can run out
 * (`globalAdminOnCertification`); where it reaches its course and no course in use names it for its
 * instructors, or its area and it is managed from none (`limitNotAllowed`); and where it raises what a
 * certification gives that the person, or the key's maker, holds now in a state that counts (`ownRoles`).
 * Lowering is allowed. Every set that changes something forgets what callers' holdings gave and
 * announces `certification.permissionsChanged`, of which every system admin is told; a set that changes
 * nothing writes nothing, audits nothing and tells nobody.
 */
final readonly class CertificationPermissions
{
    /**
     * @param  ConnectionResolverInterface  $connections  The transaction a set runs in. Its default connection is asked at each call.
     * @param  RoleService  $roles  The lock, and whether the caller still holds the global admin permission.
     * @param  ResponsiblePerson  $responsible  The person a set is made as: the person, or a key's maker.
     * @param  CertificationHoldings  $holdings  Who holds a certification now.
     * @param  CertificationSources  $sources  What a certification gives, now and as it would.
     * @param  PermissionsColumns  $columns  Whether a certification keeps what it carries yet.
     * @param  HoldingsCache  $cache  Forgets what callers' holdings gave, after a set.
     * @param  HookAnnouncer  $hooks  Announces a set.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private RoleService $roles,
        private ResponsiblePerson $responsible,
        private CertificationHoldings $holdings,
        private CertificationSources $sources,
        private PermissionsColumns $columns,
        private HoldingsCache $cache,
        private HookAnnouncer $hooks,
    ) {}

    /**
     * Set what a certification carries, whole. The caller has its actor set.
     *
     * @param  Certification  $certification  The certification the path named.
     * @param  CertificationPermissionSet  $set  What it carries from now.
     * @param  ActedBy  $by  Who sets it.
     * @return Certification|Refusal The certification as it now stands, or a refusal: `permissionMissing`
     *                               when the person or the key no longer holds the global admin permission,
     *                               `notFound` for one deleted, `globalAdminOnCertification`,
     *                               `limitNotAllowed` or `ownRoles`.
     */
    public function set(Certification $certification, CertificationPermissionSet $set, ActedBy $by): Certification|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($certification, $set, $by): Certification|Refusal {
            $this->roles->lock();
            $refused = $this->roles->refusalOfActing($by);
            if ($refused !== null) {
                return $refused;
            }
            $locked = Certification::query()->whereKey($certification->id)->lockForUpdate()->first();
            if ($locked === null || $locked->retired_at !== null) {
                return StandardRefusals::notFound();
            }
            $carried = $this->apartOf($locked);
            $refused = $this->refusalOf($locked, $carried, $set, $by);
            if ($refused !== null) {
                return $refused;
            }
            foreach (PermissionArea::cases() as $area) {
                $locked->setAttribute(Certification::levelColumn($area), $set->levels->of($area)->value);
            }
            $locked->permissions_within = $set->within === GivenWithin::Everywhere ? null : $set->within->value;
            $wanted = array_map(static fn (Permission $permission): string => $permission->value, $set->permissionsApart);
            $apartChanged = false;
            foreach (CertificationPermissionApart::query()->where('certification_id', $locked->id)->orderBy('id')->get() as $row) {
                if (! in_array($row->permission, $wanted, true)) {
                    $row->delete();
                    $apartChanged = true;
                }
            }
            foreach ($set->permissionsApart as $permission) {
                if (! in_array($permission, $carried, true)) {
                    (new CertificationPermissionApart(['certification_id' => $locked->id, 'permission' => $permission->value]))->save();
                    $apartChanged = true;
                }
            }
            if (! $locked->isDirty() && ! $apartChanged) {
                // A set that changes nothing writes nothing and tells nobody.
                return $locked;
            }
            if ($locked->isDirty()) {
                $locked->save();
            } else {
                $locked->touch();
            }
            $this->cache->forget();
            $this->announce($locked, $by);

            return $locked;
        });
    }

    /**
     * What a set would do, before it is saved, writing nothing: how many hold the certification now, and
     * the permissions a holder would gain and lose; or the refusal the set would be given.
     *
     * @param  Certification  $certification  The certification the path named.
     * @param  CertificationPermissionSet  $set  What it would carry.
     * @param  ActedBy  $by  Who would set it.
     * @return CertificationPermissionsPreview|Refusal A refusal as {@see set()} would give it, but for
     *                                                 the global admin permission, which the operation asks.
     */
    public function preview(Certification $certification, CertificationPermissionSet $set, ActedBy $by): CertificationPermissionsPreview|Refusal
    {
        if ($certification->retired_at !== null) {
            return StandardRefusals::notFound();
        }
        $refused = $this->refusalOf($certification, $this->apartOf($certification), $set, $by);
        if ($refused !== null) {
            return $refused;
        }
        $now = $this->sources->givings($certification);
        $would = $this->sources->givingsIf($certification, $set->levels, $set->permissionsApart, self::storedWithin($set->within));

        return new CertificationPermissionsPreview($this->holdersNow($certification), self::beyond($would, $now), self::beyond($now, $would));
    }

    /**
     * Whether a certification carries any permission now: a level above none in some area, or a permission
     * apart. None before the migration that lets it carry them has run.
     *
     * @param  Certification  $certification  The certification, as read.
     */
    public function carries(Certification $certification): bool
    {
        if (! $this->columns->areThere()) {
            return false;
        }
        foreach ($certification->levels()->all() as $level) {
            if ($level !== Level::None) {
                return true;
            }
        }

        return CertificationPermissionApart::query()->where('certification_id', $certification->id)->exists();
    }

    /**
     * How many people hold a certification now in a state that counts, current or due for renewal.
     *
     * @param  Certification  $certification  The certification.
     */
    public function holdersNow(Certification $certification): int
    {
        return $this->holdings->holdersNow($certification->id)->distinct()->count('certification_holdings.person_id');
    }

    /**
     * Announce that what a certification carries, or how one that carries permissions lasts or is earned,
     * changed, inside the transaction that changed it.
     *
     * @param  Certification  $certification  The certification.
     * @param  ActedBy  $by  Who caused it.
     */
    public function announce(Certification $certification, ActedBy $by): void
    {
        $this->hooks->announce(HookName::CertificationPermissionsChanged, [
            'certificationId' => $certification->public_id,
            'changedByPersonId' => $by->person?->public_id,
            'changedByIntegrationKeyId' => $by->key?->public_id,
        ]);
    }

    /**
     * The refusal of a change of how long a certification lasts or how it is earned, by a caller who does
     * not hold the global admin permission, while it carries permissions (PRM-7, CERT-1).
     *
     * @param  Certification  $certification  The certification.
     */
    public static function onlyASystemAdmin(Certification $certification): Refusal
    {
        return new Refusal(
            RefusalCode::PermissionMissing,
            "Only a system admin can change how long {$certification->name} lasts, or how it is earned, because it carries permissions.",
            'The certification carries permissions, so a change of its validity, its renewal, the courses that grant or refresh it, or the area it is managed from requires the permission '.Permission::SystemGlobalAdmin->value.'.',
            permission: Permission::SystemGlobalAdmin,
        );
    }

    /**
     * The refusal of a change of how long a certification a role needs lasts, or how it is earned, by a
     * caller who does not hold the global admin permission (PRM-7), so nobody stops another's role by
     * shortening it.
     *
     * @param  Certification  $certification  The certification.
     */
    public static function onlyASystemAdminForARole(Certification $certification): Refusal
    {
        return new Refusal(
            RefusalCode::PermissionMissing,
            "Only a system admin can change how long {$certification->name} lasts, or how it is earned, because a role needs it.",
            'A role in use needs the certification, so a change of its validity, its renewal, whether it is granted by hand, the courses that grant or refresh it, or the area it is managed from requires the permission '.Permission::SystemGlobalAdmin->value.'.',
            permission: Permission::SystemGlobalAdmin,
        );
    }

    /**
     * The refusal of permissions within a certification's area, where it is managed from none.
     */
    public static function noAreaToReach(): Refusal
    {
        return new Refusal(RefusalCode::LimitNotAllowed, 'Only a certification managed from an area can carry permissions within its area.', 'within is area, and the certification is managed from no area.');
    }

    /**
     * Why a set is refused, if it is: the global admin permission carried, a limit the certification has no
     * record for, or a raise of a certification the person makes it as holds now.
     *
     * @param  Certification  $certification  The certification, as stored.
     * @param  list<Permission>  $carried  The permissions apart it carries now.
     * @param  CertificationPermissionSet  $set  What it would carry.
     * @param  ActedBy  $by  Who sets it.
     */
    private function refusalOf(Certification $certification, array $carried, CertificationPermissionSet $set, ActedBy $by): ?Refusal
    {
        if (in_array(Permission::SystemGlobalAdmin, $set->permissionsApart, true)) {
            return new Refusal(
                RefusalCode::GlobalAdminOnCertification,
                "A certification can't carry the global admin permission, because a certification can run out. Give it with a role.",
                'permissionsApart names '.Permission::SystemGlobalAdmin->value.', which a certification never carries.',
                ['permissionsApart' => 'A certification cannot carry this permission.'],
            );
        }
        if ($set->within === GivenWithin::Course && ! Course::query()->where('instructor_certification_id', $certification->id)->whereNull('retired_at')->exists()) {
            return new Refusal(RefusalCode::LimitNotAllowed, 'Only a course\'s instructor certification can carry permissions within its course.', 'within is course, and no course in use names the certification for its instructors.');
        }
        if ($set->within === GivenWithin::Area && $certification->area_id === null) {
            return self::noAreaToReach();
        }
        $person = $this->responsible->of($by);
        if ($person !== null && $this->raises($certification, $carried, $set)
            && $this->holdings->holdersNow($certification->id)->where('certification_holdings.person_id', $person->id)->exists()) {
            return new Refusal(RefusalCode::OwnRoles, 'Nobody can raise the permissions of a certification they hold. Another system admin can.', 'The set raises a level, adds a permission apart or widens where they reach, on a certification the caller holds now.');
        }

        return null;
    }

    /**
     * Whether a set raises what a certification gives: a higher level in any area, one more permission
     * apart, or a reach that is wider or reaches other records: everywhere from a limit, or one limit for
     * the other. Narrowing to a limit from everywhere is lowering.
     *
     * @param  Certification  $certification  The certification, as stored.
     * @param  list<Permission>  $carried  The permissions apart it carries now.
     * @param  CertificationPermissionSet  $set  What it would carry.
     */
    private function raises(Certification $certification, array $carried, CertificationPermissionSet $set): bool
    {
        $now = $this->columns->areThere() ? $certification->levels() : AreaLevels::everywhere(Level::None);
        if (PermissionSetRules::raises($now, $carried, $set->levels, $set->permissionsApart)) {
            return true;
        }
        $within = $this->columns->areThere() ? $certification->permissionsWithin() : null;
        $wanted = self::storedWithin($set->within);

        return $within !== null && $within !== $wanted;
    }

    /**
     * The permissions apart a certification carries now, those the catalogue still holds.
     *
     * @param  Certification  $certification  The certification.
     * @return list<Permission>
     */
    private function apartOf(Certification $certification): array
    {
        $carried = [];
        foreach (CertificationPermissionApart::query()->where('certification_id', $certification->id)->orderBy('id')->get() as $row) {
            $permission = $row->catalogued();
            if ($permission !== null) {
                $carried[] = $permission;
            }
        }

        return $carried;
    }

    /**
     * Where a set reaches, as the certification stores it: null for everywhere.
     *
     * @param  GivenWithin  $within  Where it reaches.
     */
    private static function storedWithin(GivenWithin $within): ?PermissionsWithin
    {
        return match ($within) {
            GivenWithin::Everywhere => null,
            GivenWithin::Area => PermissionsWithin::Area,
            GivenWithin::Course => PermissionsWithin::Course,
        };
    }

    /**
     * The permissions some givings give beyond others, in the catalogue's order: each given somewhere the
     * others do not reach, everywhere where they give it only under a limit, or under a limit they do not
     * give it under.
     *
     * @param  list<PermissionGiving>  $these  The givings.
     * @param  list<PermissionGiving>  $others  What they are measured against.
     * @return list<Permission>
     */
    private static function beyond(array $these, array $others): array
    {
        $beyond = [];
        foreach ($these as $giving) {
            $covered = false;
            foreach ($others as $other) {
                if ($other->permission === $giving->permission && ($other->limit === null || ($giving->limit !== null && $other->limit->equals($giving->limit)))) {
                    $covered = true;

                    break;
                }
            }
            if (! $covered) {
                $beyond[] = $giving->permission;
            }
        }

        return array_values(array_filter(Permission::cases(), static fn (Permission $permission): bool => in_array($permission, $beyond, true)));
    }
}
