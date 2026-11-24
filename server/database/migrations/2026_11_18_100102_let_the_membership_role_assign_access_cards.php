<?php

/*
 * The starting Membership role of a system already installed carries assigning and unassigning an access
 * card, as a fresh install now makes it (docs/design.md ACC-18, PRM-3). The role is found by the key it
 * was made with (roles.starting_key), whatever an admin has since called it, and only a role still in use
 * is changed; one that carries either already keeps what it has and gains the other. Where the role was
 * retired or never made, as on a fresh install, which has no role yet when this runs, nothing changes.
 * The change goes through the roles' own service, audited as the system's doing.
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
