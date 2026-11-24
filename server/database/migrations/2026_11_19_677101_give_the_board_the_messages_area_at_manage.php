<?php

/*
 * The starting Board member role of a system already installed holds the messages area at manage, as a fresh
 * install now makes it (docs/design.md CNT-7, PRM-3): the board manages agreements, and an agreement is a
 * document that must be signed, made, read and retired as a document, which managing the messages area gives.
 * The role is found by the key it was made with (roles.starting_key), whatever an admin has since called it,
 * and is changed only where its messages level is still edit, the level it was made with: a role whose level
 * an admin has changed is left as they set it. Where the role was deleted or never made, as on a fresh
 * install, which has no role yet when this runs, nothing changes. The change goes through the roles' own
 * service, audited as the system's doing.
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
