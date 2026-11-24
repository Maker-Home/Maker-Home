<?php

/*
 * Recording an identity check, members.identityCheck.record, and reading the checks,
 * members.identityCheck.view, now stand apart from the levels (docs/design.md MEM-18, MEM-22, PRM-2,
 * PRM-3), so that the people who teach the orientation can be given the check without the rest of the
 * members area. Until now the members area gave them: recording at edit or above, reading at view or
 * above. So that nobody loses either, each role in use, and each certification, whose stored level in the
 * members area gave one of them is given it by name, as a fresh install's starting roles now carry it.
 * What each record holds by name otherwise stays. A role changes through the roles' own service, and a
 * certification's permission is written through its audited model, each as the system's doing; what
 * callers' holdings gave is forgotten after. An integration key and a personal token hold what their
 * maker's or their person's roles and certifications give, so they keep it with them. A record that
 * carries one already is left as it is, so a second run changes nothing. A fresh install has no role and
 * no certification yet when this runs, and changes nothing.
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
