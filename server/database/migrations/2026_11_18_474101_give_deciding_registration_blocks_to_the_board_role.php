<?php

/*
 * The starting board role of a system already installed is given deciding a block from registering for
 * missed classes, events.registrationBlock.decide, as a fresh install now gives it (docs/design.md EVT-21,
 * PRM-3): the permission stands apart from the levels, so no level gives it. A starting role is found by
 * the key it was made with (roles.starting_key), whatever an admin has since called it. The change goes
 * through the roles' own service, audited as the system's doing. A role that carries it already is left as
 * it is. A fresh install has no role yet when this runs, and changes nothing.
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
