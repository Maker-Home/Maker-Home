<?php

/*
 * Each starting role of a system already installed that may record an identity check is given keeping a
 * person's orientation photo, members.orientationPhoto.set, as a fresh install now gives it (docs/design.md
 * MEM-13, MEM-18, PRM-3): the check and the photo are one step of bringing a member on at orientation, and
 * the photo's permission stands apart from the levels, so no level gives it. A starting role is found by
 * the key it was made with (roles.starting_key), whatever an admin has since called it, and is given it
 * where what it gives now holds recording an identity check. The change goes through the roles' own
 * service, audited as the system's doing. A role that carries it already is left as it is. A fresh
 * install has no role yet when this runs, and changes nothing.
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
