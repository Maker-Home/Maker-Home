<?php

declare(strict_types=1);

namespace Tests\Feature\Permissions;

use App\Contracts\ActorContext;
use App\Contracts\ReauthenticationVerifier;
use App\Contracts\SignIn\SignInSessions;
use App\Enums\Catalogue\Permission;
use App\Enums\SignIn\SignInFactor;
use App\Http\Requests\PermissionListFields;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\Permissions\Role;
use Database\Fixtures\CallerFixture;
use Tests\ApiTestCase;
use Tests\Support\Api\ScriptedReauthentications;
use Tests\Support\FakeActorContext;
use Tests\Support\Roles\GivesPermissions;

/**
 * A list of permissions given whole names each permission once (docs/design.md PRM-1, API-22): a role's and an
 * integration key's list that names one twice is refused as malformed, naming the field, and nothing is made. A
 * certification's carried permissions are read by the same rule ({@see PermissionListFields}).
 */
final class PermissionListTwiceTest extends ApiTestCase
{
    use GivesPermissions;

    public function test_a_role_and_a_key_that_name_a_permission_twice_are_refused_naming_the_field(): void
    {
        $reauthentications = new ScriptedReauthentications;
        $reauthentications->given = true;
        $this->app->instance(ReauthenticationVerifier::class, $reauthentications);
        $this->app->make(ActorContext::class)->actAs(FakeActorContext::person());
        $made = $this->app->make(CallerFixture::class)->signedIn();
        $this->app->make(SignInSessions::class)->prove($made['session'], SignInFactor::AuthenticatorCode);
        $this->givePermissions($made['person'], [Permission::SystemGlobalAdmin]);
        $twice = ['members.person.view', 'members.person.edit', 'members.person.view'];
        $roles = Role::query()->count();
        $keys = IntegrationKey::query()->count();

        $this->callOperation('POST', '/api/v1/roles', ['name' => 'Twice', 'permissions' => $twice], $made['headers'])
            ->assertStatus(400)->assertJsonPath('error.code', 'malformed')->assertJsonStructure(['error' => ['fields' => ['permissions.2']]]);
        $this->callOperation('POST', '/api/v1/integrationKeys', ['name' => 'Twice', 'permissions' => $twice], $made['headers'])
            ->assertStatus(400)->assertJsonPath('error.code', 'malformed')->assertJsonStructure(['error' => ['fields' => ['permissions.2']]]);

        $this->assertSame([$roles, $keys], [Role::query()->count(), IntegrationKey::query()->count()]);
    }
}
