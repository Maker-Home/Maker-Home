<?php

declare(strict_types=1);

namespace Tests\Feature\Permissions;

use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\Permission;
use App\Support\Api\RefusingPermissionAnswer;
use Tests\Support\Api\ScriptedPermissionAnswer;

/**
 * The permission function the server binds gives way to a fake a test binds, as the other parts' tests
 * bind theirs: the API layer asks whatever is bound, so those tests behave as they did before the real
 * function arrived.
 */
final class FakePermissionAnswersTest extends PermissionsTestCase
{
    public function test_the_layer_asks_a_scripted_fake_in_place_of_the_permission_function(): void
    {
        $admin = $this->admin();
        $person = $this->person();
        $this->give($person, $this->role());
        $as = $this->signedIn($admin);
        $fake = new ScriptedPermissionAnswer;
        $this->app->instance(PermissionAnswer::class, $fake);

        $this->callOperation('GET', '/api/v1/people/'.$person->public_id.'/permissions', headers: $as)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');

        $fake->hold($admin->publicId(), Permission::SystemRoleView);
        $this->callOperation('GET', '/api/v1/people/'.$person->public_id.'/permissions', headers: $as)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');

    }

    public function test_the_refusing_stand_in_still_refuses_everything_where_it_is_bound(): void
    {
        $admin = $this->admin();
        $as = $this->signedIn($admin);
        $this->app->instance(PermissionAnswer::class, new RefusingPermissionAnswer);

        $this->callOperation('GET', '/api/v1/people/'.$admin->public_id.'/permissions', headers: $as)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
    }
}
