<?php

declare(strict_types=1);

namespace Tests\Feature\Permissions;

use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\Permission;
use App\Models\Permissions\Role;
use App\Models\Permissions\RoleGrant;
use Illuminate\Support\Facades\DB;

/**
 * When a given role was last used (docs/design.md PRM-8): each yes the permission function gives because
 * of a role stamps that holding, at most once an hour, and the answers that carry `lastUsedAt` read it.
 */
final class RoleUsesTest extends PermissionsTestCase
{
    public function test_a_yes_a_role_gives_stamps_its_holding_once_an_hour_and_the_list_of_given_roles_reads_it(): void
    {
        $holder = $this->person();
        $viewing = $this->give($holder, $this->role(['members' => 'view']));
        $unused = $this->give($holder, $this->role(['events' => 'view']));
        $start = now()->utc()->startOfSecond();
        $this->travelTo($start);
        $answers = $this->app->make(PermissionAnswer::class);

        $this->assertTrue($answers->forOperation($this->callerOf($holder), Permission::MembersPersonList));
        $this->travelTo($start->copy()->addMinutes(59));
        $this->assertTrue($answers->forOperation($this->callerOf($holder), Permission::MembersPersonList));
        $this->assertSame($start->format('Y-m-d\TH:i:s\Z'), $this->lastUsed($viewing), 'Within the hour the stamp stands.');
        $this->travelTo($start->copy()->addMinutes(61));
        $this->assertTrue($answers->holdsForEveryRecord($this->callerOf($holder), Permission::MembersPersonList));

        $this->assertSame($start->copy()->addMinutes(61)->format('Y-m-d\TH:i:s\Z'), $this->lastUsed($viewing));
        $this->assertNull($this->lastUsed($unused), 'A role that allowed nothing has no stamp.');
        $this->assertSame(1, DB::table('role_grant_uses')->where('role_grant_id', $viewing->id)->count());
    }

    public function test_a_yes_a_relationship_gives_and_a_refusal_stamp_nothing(): void
    {
        $holder = $this->person();
        $grant = $this->give($holder, $this->role(['members' => 'view']));
        $answers = $this->app->make(PermissionAnswer::class);

        $this->assertTrue($answers->forOperation($this->callerOf($holder), Permission::MembersSignInOwn));
        $this->assertNotTrue($answers->forOperation($this->callerOf($holder), Permission::SystemGlobalAdmin));

        $this->assertNull($this->lastUsed($grant));
    }

    /**
     * When a holding was last used, as the list of given roles answers it to an admin.
     *
     * @param  RoleGrant  $grant  The holding.
     */
    private function lastUsed(RoleGrant $grant): ?string
    {
        $role = $this->stored(Role::class)->whereKey($grant->role_id)->value('public_id');
        $response = $this->callOperation('GET', '/api/v1/givenRoles?roleId='.$role, headers: $this->signedIn($this->admin()))->assertStatus(200);
        $this->assertSame([$grant->public_id], $response->json('items.*.id'));
        $lastUsed = $response->json('items.0.lastUsedAt');

        return is_string($lastUsed) ? $lastUsed : null;
    }
}
