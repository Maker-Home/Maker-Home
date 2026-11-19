<?php

declare(strict_types=1);

namespace Tests\Feature\InstructorPay;

use App\Enums\Catalogue\Permission;
use App\Models\Permissions\Role;
use App\Services\Permissions\RoleHoldings;
use App\Services\Permissions\RoleService;
use App\Support\ActedBy;
use App\Support\Permissions\StartingRoles;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;

/**
 * The starting events and treasurer roles of a system already installed gain setting how the instructors
 * of a class are paid (docs/design.md INS-3, PRM-3): each found by its starting key whatever it is called
 * now, changed through the roles' service and audited as the system's doing, keeping what else it
 * carries; run again, it changes nothing. The run's own starting roles are given back as they were.
 */
final class PayArrangementRoleMigrationTest extends InstructorPayTestCase
{
    /** The migration, by its file. */
    private const string MIGRATION = 'migrations/2026_11_18_458102_give_setting_instructor_pay_to_the_events_and_treasurer_roles.php';

    public function test_the_installed_events_and_treasurer_roles_gain_it_whatever_they_are_called_now_and_again_change_nothing(): void
    {
        $holdings = $this->app->make(RoleHoldings::class);
        $roles = $this->app->make(RoleService::class);
        $asMade = [];
        foreach ([StartingRoles::EVENTS, 'Treasurer'] as $name) {
            $role = $holdings->inUse()->where('starting_key', StartingRoles::keyOf($name))->orderBy('id')->first();
            $this->assertInstanceOf(Role::class, $role);
            $asMade[$name] = [$role, $role->name, $holdings->apartOf([$role])[$role->id] ?? []];
        }
        try {
            foreach ($asMade as $name => [$role]) {
                $this->assertNotInstanceOf(Refusal::class, $roles->change($role, "Renamed {$name}", null, [Permission::MembersSignInAddressChangeForAnother], ActedBy::system()));
            }
            $last = (int) DB::table('audit_entries')->max('id');

            (require database_path(self::MIGRATION))->up();

            foreach ($asMade as $name => [$role]) {
                $carried = $holdings->apartOf([$role])[$role->id];
                $this->assertContains(Permission::MoneyPayArrangementSet, $carried, $name);
                $this->assertContains(Permission::MembersSignInAddressChangeForAnother, $carried, $name);
                $this->assertSame("Renamed {$name}", $holdings->inUse()->whereKey($role->id)->value('name'));
            }
            $entries = DB::table('audit_entries')->where('id', '>', $last)->get(['actor_type', 'cause']);
            $this->assertNotEmpty($entries, 'The change is on the audit path.');
            foreach ($entries as $entry) {
                $this->assertSame(['system', 'install:startingRoles'], [$entry->actor_type, $entry->cause]);
            }
            $last = (int) DB::table('audit_entries')->max('id');
            (require database_path(self::MIGRATION))->up();
            $this->assertSame(0, DB::table('audit_entries')->where('id', '>', $last)->count(), 'Run again, it changes nothing.');
        } finally {
            foreach ($asMade as [$role, $name, $apart]) {
                $roles->change($role, $name, null, $apart, ActedBy::system());
            }
        }
    }
}
