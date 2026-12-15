<?php

declare(strict_types=1);

namespace App\Services\Certifications;

use App\Contracts\Permissions\KeyPermissions;
use App\Contracts\Permissions\RoleGrants;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Models\Certifications\Certification;
use App\Support\ActedBy;
use App\Support\Refusal;

/**
 * Who may grant a certification by hand to a person who does not meet every requirement of its joined list
 * (docs/design.md CERT-15, PRM-5, PRM-7): a person whose roles alone give the permission to grant it, held
 * everywhere or under a limit the certification is under, and a key that holds the permission itself, given
 * to it or through the global admin permission. Holding the permission through a certification never counts,
 * so an instructor who grants through their program's certification grants only to a person who meets every
 * requirement. A personal token is its person. A key's maker is not read, as a key keeps what it was given
 * whatever becomes of them (PRM-12). {@see CertificationHoldings::grant()} asks it whenever a grant is sent
 * past the requirements, before anything else, whether or not anything is unmet.
 */
final readonly class RequirementOverrides
{
    /**
     * @param  RoleGrants  $roles  What a person holds through their roles alone.
     * @param  KeyPermissions  $keys  What a key holds now.
     */
    public function __construct(
        private RoleGrants $roles,
        private KeyPermissions $keys,
    ) {}

    /**
     * The refusal of a grant sent past the requirements, or none where the actor may send it.
     *
     * @param  ActedBy  $by  Who grants it: a person, a key, or the system, which never may.
     * @param  Certification  $certification  What, as read inside the grant's transaction.
     * @return ?Refusal A refusal with code `permissionNotHeld` for an actor who does not hold the permission
     *                  to grant it through a role, or a key through its own permissions.
     */
    public function refusal(ActedBy $by, Certification $certification): ?Refusal
    {
        if ($by->key !== null) {
            return CarriedPermissionGrants::isKeyGranted(Permission::CertificationsCertificationHoldingCreate, $this->keys->listGranted($by->key->publicId())) ? null : self::notHeld();
        }
        if ($by->person === null) {
            return self::notHeld();
        }
        foreach ($this->roles->listGrantedByRoles($by->person->id) as $grant) {
            if ($grant->permission === Permission::CertificationsCertificationHoldingCreate && ($grant->limit === null || $certification->isUnderLimits([$grant->limit]))) {
                return null;
            }
        }

        return self::notHeld();
    }

    /**
     * The refusal of a grant past the requirements by an actor who may not send it.
     */
    private static function notHeld(): Refusal
    {
        return new Refusal(
            RefusalCode::PermissionNotHeld,
            'You can\'t grant past missing requirements. An admin who grants certifications through their role can.',
            'Only a caller who holds the permission to grant the certification through a role, or a key through its own permissions, grants it past the requirements the person does not meet.',
        );
    }
}
