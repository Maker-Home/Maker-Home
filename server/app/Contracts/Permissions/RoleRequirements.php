<?php

declare(strict_types=1);

namespace App\Contracts\Permissions;

use App\Models\Permissions\Role;

/**
 * What the certifications part asks of the roles that need a certification (docs/design.md PRM-7, CERT-8,
 * CERT-9): which roles of a holder need it, for the warnings, a holding's answer and the refusal of a grant
 * to oneself, and which of them keep working without it; which role in use
 * needs it, so it is not deleted and only a system admin changes how long it lasts or how it is earned;
 * and the word that a revocation of one a system admin's role needs leaves that role working. The
 * permissions part answers it, so the certifications part reads none of the roles' tables.
 */
interface RoleRequirements
{
    /**
     * The roles in use that need each certification of each person and that the person holds in date,
     * whether or not the holding counts now, in a fixed number of statements however many: by the
     * person's row key, then the certification's, each list in the order the roles were made.
     *
     * @param  list<int>  $personKeys  The people's row keys.
     * @param  list<int>  $certificationKeys  The certifications' row keys.
     * @return array<int, array<int, list<Role>>>
     */
    public function listRolesRequiring(array $personKeys, array $certificationKeys): array;

    /**
     * Whether a role keeps working while a certification it needs does not count for its holder: one that
     * carries the global admin permission (PRM-7).
     *
     * @param  Role  $role  The role.
     */
    public function isStillWorking(Role $role): bool;

    /**
     * The first role in use, in the order the roles were made, that needs a certification; null for none.
     *
     * @param  int  $certificationKey  The certification's row key.
     */
    public function getRoleRequiring(int $certificationKey): ?Role;

    /**
     * Announce, inside the transaction that revoked a person's holding of a certification, that each
     * holding of theirs of a role that carries the global admin permission and needs it keeps working
     * (`role.neededCertificationStopped`), once for each that day.
     *
     * @param  int  $personKey  The holder's row key.
     * @param  int  $certificationKey  The certification's row key.
     */
    public function handleCertificationRevoked(int $personKey, int $certificationKey): void;
}
