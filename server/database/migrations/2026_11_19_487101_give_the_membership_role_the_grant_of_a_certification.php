<?php

/*
 * The starting Membership role of a system already installed holds certifications at edit, as a fresh
 * install now makes it (docs/design.md PRM-3, MEM-22), so that whoever holds it grants a certification by
 * hand and does every step of bringing a new member on. The role is found by the key it was made with
 * (roles.starting_key), whatever an admin has since called it, and is changed only where its
 * certifications level is still view: a level an admin set to anything else is left alone, and where the
 * role was deleted or never made, as on a fresh install, which has no role yet when this runs, nothing
 * changes. The change goes through the roles' own service, audited as the system's doing.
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
