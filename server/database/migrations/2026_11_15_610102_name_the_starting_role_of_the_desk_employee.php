<?php

/*
 * The starting role for the people who staff the desk is named Employee (docs/design.md PRM-3, D242),
 * with its levels as they were. On a system already installed the role is found by the key it was made
 * with (roles.starting_key), whatever an admin has since called it, and is renamed only where it still
 * has the name it started with: a role an admin renamed keeps the admin's name. The change goes through
 * the roles' own service, audited as the system's doing. A fresh install has no role yet when this runs,
 * and changes nothing.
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
