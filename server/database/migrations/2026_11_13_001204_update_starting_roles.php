<?php

/*
 * The starting roles of a system already installed, brought to what a fresh install now makes
 * (docs/design.md PRM-3, PRM-5, PRM-12, R59). The Instructor and Shop steward roles were made with no
 * limit, so either would reach every person: each is retired where nobody holds it, and where somebody
 * does it is left as it is and reported in the log, for a system admin to end those holdings and retire
 * it. The System admin role is given the permission to state a caller's address, so that a system admin
 * can make a frontend's key. Each role is found as the install made it, by its name and its levels; one
 * an admin has since changed is left alone. Every change goes through the roles' own service, audited as
 * the system's doing. A fresh install has no role yet when this runs, and changes nothing.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /**
     * Nothing now: the overhaul's migration, `2026_11_19_796101_hold_permissions_one_by_one`, gives each starting
     * role its list of permissions.
     */
    public function up(): void {}
};
