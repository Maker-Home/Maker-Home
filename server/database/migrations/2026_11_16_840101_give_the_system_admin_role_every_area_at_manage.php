<?php

/*
 * The starting System admin role of a system already installed is stored with every area at manage, as a
 * fresh install now makes it (docs/design.md D295, PRM-3). A role that carries the global admin
 * permission gives every permission whatever its stored levels, so this changes nothing anyone may do:
 * it makes the role as stored agree with what it gives, so no list or page shows it at a lower level.
 * The role is found by the key it was made with (roles.starting_key), whatever an admin has since called
 * it, and is changed only where it still carries the global admin permission: a role an admin has taken
 * that permission away from is left alone, and where the role was deleted or never made, as on a fresh
 * install, which has no role yet when this runs, nothing changes. The change goes through the roles' own
 * service, audited as the system's doing.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /**
     * Nothing now: the overhaul's migration, `2026_11_19_799701_hold_permissions_one_by_one`, gives each starting
     * role its list of permissions.
     */
    public function up(): void {}
};
