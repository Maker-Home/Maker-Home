<?php

declare(strict_types=1);

namespace Tests\Feature\AccessCards;

use App\Enums\Catalogue\Permission;
use App\Models\Permissions\Role;
use App\Services\Permissions\RoleHoldings;
use App\Services\Permissions\RoleService;
use App\Support\ActedBy;
use App\Support\Permissions\StartingRoles;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;

/**
 * The starting Membership role of a system already installed gains assigning and unassigning an access
 * card (docs/design.md ACC-18, PRM-3): found by its starting key whatever it is called now, changed
 * through the roles' service and audited as the system's doing, keeping what else it carries; run again,
 * it changes nothing. The run's own starting role is given back as it was.
 */
final class AccessCardRoleMigrationTest extends AccessCardsTestCase
{
    /** The migration, by its file. */
    private const string MIGRATION = 'migrations/2026_11_18_100102_let_the_membership_role_assign_access_cards.php';

    public function test_an_installed_membership_role_gains_both_whatever_it_is_called_now_and_again_changes_nothing(): void
    {
        $holdings = $this->app->make(RoleHoldings::class);
        $role = $holdings->inUse()->where('starting_key', StartingRoles::keyOf('Membership'))->orderBy('id')->first();
        $this->assertInstanceOf(Role::class, $role);
        $asMade = [$role->name, $holdings->apartOf([$role])[$role->id] ?? []];
        try {
            $installed = $this->app->make(RoleService::class)->change($role, 'Renamed by an admin', null, [Permission::MembersSignInAddressChangeForAnother], ActedBy::system());
            $this->assertNotInstanceOf(Refusal::class, $installed);
            $this->assertSame([Permission::MembersSignInAddressChangeForAnother], $holdings->apartOf([$role])[$role->id] ?? []);
            $last = (int) DB::table('audit_entries')->max('id');

            (require database_path(self::MIGRATION))->up();

            $carried = $holdings->apartOf([$role])[$role->id];
            foreach ([Permission::MembersSignInAddressChangeForAnother, Permission::AccessAccessCardAssign, Permission::AccessAccessCardUnassign] as $permission) {
                $this->assertContains($permission, $carried, $permission->value);
            }
            $entries = DB::table('audit_entries')->where('id', '>', $last)->get(['actor_type', 'cause']);
            $this->assertNotEmpty($entries, 'The change is on the audit path.');
            foreach ($entries as $entry) {
                $this->assertSame(['system', 'install:startingRoles'], [$entry->actor_type, $entry->cause]);
            }
            $this->assertSame('Renamed by an admin', $holdings->inUse()->whereKey($role->id)->value('name'));
            $last = (int) DB::table('audit_entries')->max('id');
            (require database_path(self::MIGRATION))->up();
            $this->assertSame(0, DB::table('audit_entries')->where('id', '>', $last)->count(), 'Run again, it changes nothing.');
        } finally {
            $this->app->make(RoleService::class)->change($role, $asMade[0], null, $asMade[1], ActedBy::system());
        }
    }
}
