<?php

/*
 * The starting System admin role of a system already installed is given the mark of a first-party
 * frontend, system.signIn.pass, as a fresh install now gives it (docs/design.md PRM-3, PRM-12, API-17,
 * API-13): no person uses the mark, and a system admin holds it only so as to give it to a frontend's
 * key, under the rule that a key never holds more than its maker. The role is found by the key it was
 * made with (roles.starting_key), whatever an admin has since called it, and is changed only where it
 * still carries the global admin permission and stating a caller's address, the permission a frontend's
 * key is made with: a role an admin has taken that power away from is left alone. The change goes
 * through the roles' own service, audited as the system's doing. A fresh install has no role yet when
 * this runs, and changes nothing.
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
