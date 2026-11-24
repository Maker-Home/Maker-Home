<?php

declare(strict_types=1);

namespace Tests\Feature\NoShows;

use App\Enums\Catalogue\Permission;
use App\Models\Permissions\Role;
use App\Services\Permissions\RoleHoldings;
use App\Services\Permissions\RoleService;
use App\Support\ActedBy;
use App\Support\Permissions\StartingRoles;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;

/**
 * The starting board role of a system already installed gains deciding a block from registering
 * (docs/design.md EVT-21, PRM-3): found by its starting key whatever it is called now, changed through the
 * roles' service and audited as the system's doing, keeping what else it carries; run again, it changes
 * nothing. The run's own board role is given back as it was.
 */
final class RegistrationBlockRoleMigrationTest extends NoShowsTestCase
{
    /** The migration, by its file. */
    private const string MIGRATION = 'migrations/2026_11_18_474101_give_deciding_registration_blocks_to_the_board_role.php';

    public function test_the_installed_board_role_gains_it_whatever_it_is_called_now_and_again_changes_nothing(): void
    {
        $holdings = $this->app->make(RoleHoldings::class);
        $roles = $this->app->make(RoleService::class);
        $role = $holdings->inUse()->where('starting_key', StartingRoles::keyOf(StartingRoles::BOARD))->orderBy('id')->first();
        $this->assertInstanceOf(Role::class, $role);
        [$name, $apart] = [$role->name, $holdings->apartOf([$role])[$role->id] ?? []];
        try {
            $this->assertNotInstanceOf(Refusal::class, $roles->change($role, 'Renamed board', null, [Permission::MembersPersonSuspend, Permission::MembersPersonReinstate], ActedBy::system()));
            $last = (int) DB::table('audit_entries')->max('id');

            (require database_path(self::MIGRATION))->up();

            $carried = $holdings->apartOf([$role])[$role->id];
            $this->assertContains(Permission::EventsRegistrationBlockDecide, $carried);
            $this->assertContains(Permission::MembersPersonSuspend, $carried);
            $this->assertSame('Renamed board', $holdings->inUse()->whereKey($role->id)->value('name'));
            $entries = DB::table('audit_entries')->where('id', '>', $last)->get(['actor_type', 'cause']);
            $this->assertNotEmpty($entries, 'The change is on the audit path.');
            foreach ($entries as $entry) {
                $this->assertSame(['system', 'install:startingRoles'], [$entry->actor_type, $entry->cause]);
            }
            $last = (int) DB::table('audit_entries')->max('id');
            (require database_path(self::MIGRATION))->up();
            $this->assertSame(0, DB::table('audit_entries')->where('id', '>', $last)->count(), 'Run again, it changes nothing.');
        } finally {
            $roles->change($role, $name, null, $apart, ActedBy::system());
        }
    }
}
