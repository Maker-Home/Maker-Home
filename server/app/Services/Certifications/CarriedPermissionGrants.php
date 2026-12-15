<?php

declare(strict_types=1);

namespace App\Services\Certifications;

use App\Contracts\Permissions\KeyPermissions;
use App\Contracts\Permissions\RoleGrants;
use App\Enums\Catalogue\HoldingLimitType;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\IntegrationKeys\IntegrationKeyType;
use App\Models\Areas\Area;
use App\Models\Certifications\Certification;
use App\Models\People\Person;
use App\Services\IntegrationKeys\ResponsiblePerson;
use App\Support\ActedBy;
use App\Support\Permissions\GrantLimit;
use App\Support\Permissions\PermissionGrant;
use App\Support\Refusal;

/**
 * Who may make a new holder of a certification that carries permissions (docs/design.md PRM-7, CERT-4,
 * CERT-11, EVT-41): every such power traces back to a person appointed to a role, so no chain of holders
 * forms. {@see CertificationHoldings::grant()} asks it of every grant, before it writes anything, so a
 * grant by hand, adding a program's instructor, accepting an instructor application and a completion that
 * takes effect in a class all meet it. Revoking never does.
 *
 * Whether a certification is guarded is read from what it carries as stored, never from what it gives at
 * this moment, so one whose area or program is retired, or whose permissions cannot be limited to its
 * type, is guarded all the same: a later change would give every holder its powers. One that carries
 * nothing asks nothing, nor does the system's own act (the samples and the command line). Nobody grants
 * one to themselves, a renewal included, and a key never grants one to its maker. A renewal of a holding
 * that still stands asks nothing more. A first grant, or one after a lapse or a revocation, of one that
 * carries something and gives nothing now is refused until a system admin changes what it carries. A person
 * grants one only where their roles alone cover each permission it gives, under each limit it gives it:
 * a role held everywhere; for a limit to a program, a role held limited to that program; for a limit to an
 * area, a role held limited to that area or to an area it sits inside. Holding a permission through a
 * certification never counts, and anything else fails closed. A personal token is its person. A key
 * grants one where it holds each such permission itself, given to it or through the global admin
 * permission, since a key never holds within a limit: what becomes of its maker is not read, as a key
 * keeps what it was given whatever becomes of them (PRM-12).
 */
final readonly class CarriedPermissionGrants
{
    /**
     * @param  CertificationSources  $sources  What a certification carries as stored, and what it gives its holders now.
     * @param  RoleGrants  $roles  What a person holds through their roles alone.
     * @param  KeyPermissions  $keys  What a key holds now.
     * @param  ResponsiblePerson  $responsible  The person a key acts for, its maker, read only so that a key never grants one to its maker.
     */
    public function __construct(
        private CertificationSources $sources,
        private RoleGrants $roles,
        private KeyPermissions $keys,
        private ResponsiblePerson $responsible,
    ) {}

    /**
     * Whether a certification carries any permission as stored, whether or not a holding would give it now.
     *
     * @param  Certification  $certification  The certification, as read.
     */
    public function carries(Certification $certification): bool
    {
        return $this->sources->carriesAsStored($certification);
    }

    /**
     * The refusal of a grant of a certification, or none where the actor may.
     *
     * @param  ActedBy  $by  Who grants it: a person, a key, or the system.
     * @param  Person  $person  Who would hold it.
     * @param  Certification  $certification  What, as read inside the grant's transaction.
     * @param  bool  $renewal  Whether the grant renews a holding that still stands, due for renewal or expired.
     * @return ?Refusal A refusal with code `ownRecord` for a grant to oneself, or to a key's maker, or
     *                  `permissionNotHeld` for a new holder where a person's roles, or a key's own
     *                  permissions, do not cover what it gives, or where it carries something and gives
     *                  nothing now.
     */
    public function refusal(ActedBy $by, Person $person, Certification $certification, bool $renewal): ?Refusal
    {
        if ($by->isSystem() || ! $this->sources->carriesAsStored($certification)) {
            return null;
        }
        $actor = $this->responsible->of($by);
        if ($actor !== null && $actor->id === $person->id) {
            return new Refusal(
                RefusalCode::OwnRecord,
                "You can't grant yourself {$certification->name}: it carries permissions. Another person who may grant it can.",
                'The certification carries permissions, and nobody grants it to themselves, nor a key to its maker.',
            );
        }
        if ($renewal) {
            return null;
        }
        $grants = $this->sources->listGrants($certification);
        if ($grants === []) {
            return new Refusal(
                RefusalCode::PermissionNotHeld,
                "You can't grant {$certification->name} now: the permissions it carries don't reach anything at the moment. A system admin changes what it carries first.",
                'The certification carries permissions as stored and gives none now: its area or program is not in use, or what it carries cannot be limited to its type.',
            );
        }
        $covered = $by->key === null
            ? $actor !== null && $this->coveredByRoles($grants, $this->roles->listGrantedByRoles($actor->id))
            : $this->coveredForKey($grants, $this->keys->listGranted($by->key->publicId()));

        return $covered ? null : self::refuseNotGranted($certification);
    }

    /**
     * The refusal of an import's grant of a certification that carries permissions, which no person stands
     * behind, so it is never made: the words list the person for an admin to grant it by hand.
     *
     * @param  Certification  $certification  The certification.
     */
    public static function notImported(Certification $certification): Refusal
    {
        return new Refusal(
            RefusalCode::PermissionNotHeld,
            "Not granted: {$certification->name} carries permissions. Grant it by hand.",
            'An import grants no certification that carries permissions.',
        );
    }

    /**
     * Whether a key holds a permission itself: given to it, or through the global admin permission, which
     * gives a key every permission but those kept to a key of a fixed shape. Its maker is not read.
     *
     * @param  Permission  $permission  The permission.
     * @param  list<Permission>  $held  What the key holds now.
     */
    public static function isKeyGranted(Permission $permission, array $held): bool
    {
        return in_array($permission, $held, true) || (in_array(Permission::SystemGlobalAdmin, $held, true) && ! IntegrationKeyType::ownToAFixedShape($permission));
    }

    /**
     * Whether some roles' givings cover each of a certification's givings.
     *
     * @param  list<PermissionGrant>  $grants  What the certification gives.
     * @param  list<PermissionGrant>  $byRole  What the actor's roles give.
     */
    private function coveredByRoles(array $grants, array $byRole): bool
    {
        /** @var array<string, list<string>> $chains Each area's chain of public ids, itself first, by its public id. */
        $chains = [];
        foreach ($grants as $grant) {
            if (! $this->covers($grant, $byRole, $chains)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether one of a certification's givings is covered by the actor's roles: one held everywhere; or,
     * for a giving under a limit, one held under the same limit or, for an area, under an area above it.
     *
     * @param  PermissionGrant  $grant  The certification's giving.
     * @param  list<PermissionGrant>  $byRole  What the actor's roles give.
     * @param  array<string, list<string>>  $chains  The chains of areas read already, added to.
     */
    private function covers(PermissionGrant $grant, array $byRole, array &$chains): bool
    {
        $limits = [];
        foreach ($byRole as $held) {
            if ($held->permission !== $grant->permission) {
                continue;
            }
            if ($held->limit === null) {
                return true;
            }
            $limits[] = $held->limit;
        }
        $limit = $grant->limit;
        if ($limit === null || $limits === []) {
            return false;
        }
        $within = [$limit->recordId];
        if ($limit->type === HoldingLimitType::Area) {
            $chains[$limit->recordId] ??= self::chainOf($limit->recordId);
            $within = $chains[$limit->recordId];
        }
        foreach ($limits as $held) {
            foreach ($within as $recordId) {
                if ($held->equals(new GrantLimit($limit->type, $recordId))) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Whether a key covers each of a certification's givings: it holds the permission now, given to it or
     * through the global admin permission. Its maker is not read.
     *
     * @param  list<PermissionGrant>  $grants  What the certification gives.
     * @param  list<Permission>  $held  What the key holds now.
     */
    private function coveredForKey(array $grants, array $held): bool
    {
        foreach ($grants as $grant) {
            if (! self::isKeyGranted($grant->permission, $held)) {
                return false;
            }
        }

        return true;
    }

    /**
     * An area's chain by public id, itself and each area above it; none for an area not on record.
     *
     * @param  string  $areaId  The area's public id.
     * @return list<string>
     */
    private static function chainOf(string $areaId): array
    {
        $area = Area::query()->where('public_id', $areaId)->first();

        return $area === null ? [] : $area->chain()->publicIds();
    }

    /**
     * The refusal of a grant by an actor whose roles do not cover what a certification gives.
     *
     * @param  Certification  $certification  The certification.
     */
    private static function refuseNotGranted(Certification $certification): Refusal
    {
        return new Refusal(
            RefusalCode::PermissionNotHeld,
            "You can't grant {$certification->name}: it carries permissions you don't hold by a role. A person who holds them by a role, or a system admin, can grant it.",
            'The certification carries permissions the caller does not hold through a role at every record its limit reaches.',
        );
    }
}
