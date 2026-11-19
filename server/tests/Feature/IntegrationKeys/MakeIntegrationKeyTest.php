<?php

declare(strict_types=1);

namespace Tests\Feature\IntegrationKeys;

use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Level;
use App\Enums\Catalogue\Permission;
use App\Enums\IntegrationKeys\IntegrationKeyType;
use App\Models\Permissions\Role;
use App\Models\Permissions\RoleGrant;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\Permissions\RoleGrantService;
use App\Services\Permissions\RoleService;
use App\Support\IntegrationKeys\IntegrationKeyFields;
use App\Support\IntegrationKeys\KeyText;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Psr\Log\LoggerInterface;
use Tests\Support\MemoryLogger;

/**
 * The operation makeIntegrationKey (docs/design.md API-22, API-17, PRM-12, PRM-14, D127, LOG-3): a key is
 * made, audited and announced, and its text is shown in that answer and in nothing else; a permission
 * for a person only, one the maker does not hold, and personal data without the permission to export it
 * or without an end are refused, and nothing is made.
 */
final class MakeIntegrationKeyTest extends IntegrationKeysTestCase
{
    public function test_a_key_is_made_audited_announced_and_its_text_is_shown_once_and_in_nothing_else(): void
    {
        $log = new MemoryLogger;
        $this->app->instance(LoggerInterface::class, $log);
        $admin = $this->admin([Area::System->value => Level::Manage, Area::Members->value => Level::View]);

        $response = $this->callOperation('POST', '/api/v1/integrationKeys', [
            'name' => 'Door program',
            'permissions' => [Permission::SystemIntegrationKeyView->value, Permission::SystemJobView->value, Permission::SystemIntegrationKeyView->value],
            'heartbeatIntervalSeconds' => 3600,
        ], $admin['headers']);

        $response->assertStatus(201);
        $this->assertSame('no-store', $response->headers->get('Cache-Control'));
        $id = (string) $response->json('integrationKey.id');
        $key = (string) $response->json('key');
        $shortId = (string) $response->json('integrationKey.publicId');
        $this->assertMatchesRegularExpression('/^mhk_[0-9A-Za-z]{12}_[0-9A-Za-z]{32}$/', $key);
        $this->assertStringStartsWith(KeyText::PREFIX.$shortId.'_', $key);
        $this->assertSame([
            'Door program', ['system.integrationKey.view', 'system.job.view'], null, ['id' => $admin['personId'], 'name' => $admin['person']->display_name], null, 3600, false, null,
        ], [
            $response->json('integrationKey.name'), $response->json('integrationKey.permissions'), $response->json('integrationKey.expiresAt'),
            $response->json('integrationKey.madeBy'), $response->json('integrationKey.lastUsedAt'),
            $response->json('integrationKey.heartbeatIntervalSeconds'), $response->json('integrationKey.quiet'), $response->json('integrationKey.revokedAt'),
        ]);
        $secret = substr($key, strlen(KeyText::PREFIX) + KeyText::SHORT_ID_LENGTH + 1);
        $this->assertSame(hash('sha256', $secret), DB::table('integration_keys')->where('public_id', $id)->value('secret_hash'), 'The record keeps the SHA-256 of the secret.');
        $this->assertSame(1, $this->entries($id, 'created'));
        $this->assertSame([[
            'integrationKeyId' => $id, 'type' => 'general', 'readsPersonalData' => false, 'firstParty' => false, 'madeByPersonId' => $admin['personId'],
        ]], $this->announced(HookName::IntegrationKeyCreated));

        $read = $this->callOperation('GET', '/api/v1/integrationKeys/'.$id, headers: $admin['headers'])->assertStatus(200);
        $list = $this->callOperation('GET', '/api/v1/integrationKeys?limit=200', headers: $admin['headers'])->assertStatus(200);
        $changed = $this->callOperation('PATCH', '/api/v1/integrationKeys/'.$id, ['name' => 'Door program, renamed'], $admin['headers'])->assertStatus(200);
        $byKey = $this->callOperation('GET', '/api/v1/integrationKeys/'.$id, headers: $this->withKey($key))->assertStatus(200);
        foreach ([$read, $list, $changed, $byKey] as $later) {
            $this->assertStringNotContainsString($secret, (string) $later->getContent(), 'No later answer carries the secret.');
            $this->assertStringNotContainsString(hash('sha256', $secret), (string) $later->getContent(), 'No answer carries its hash.');
        }
        foreach (['audit_entries', 'audit_sensitive_values', 'log_entries', 'hook_outbox', 'key_activity', 'security_events'] as $table) {
            foreach (DB::table($table)->get() as $row) {
                $this->assertStringNotContainsString($secret, (string) json_encode($row), "No row of {$table} holds the secret.");
                $this->assertStringNotContainsString(hash('sha256', $secret), (string) json_encode($row), "No row of {$table} holds its hash.");
            }
        }
        $this->assertNotSame([], $log->entries());
        $this->assertStringNotContainsString($secret, (string) json_encode($log->entries()), 'No log line holds the secret.');
    }

    public function test_a_frontends_key_holds_its_one_permission_and_never_beside_another(): void
    {
        $admin = $this->admin(apart: [Permission::SystemCallerAddressState]);

        $this->callOperation('POST', '/api/v1/integrationKeys', ['name' => 'Frontend', 'permissions' => ['system.callerAddress.state', 'system.job.view']], $admin['headers'])
            ->assertStatus(400)->assertJsonPath('error.code', 'malformed')->assertJsonStructure(['error' => ['fields' => ['permissions']]]);
        $made = $this->makeKey($admin['headers'], ['system.callerAddress.state']);

        $this->assertSame(IntegrationKeyType::Frontend, $this->app->make(IntegrationKeyService::class)->find($made['id'])?->type());
        $this->assertNotContains('type', Schema::getColumnListing('integration_keys'), 'The type follows from the permissions and is not stored.');
        $this->assertSame('frontend', $this->announced(HookName::IntegrationKeyCreated)[0]['type']);
    }

    public function test_a_permission_for_a_person_only_is_refused_whoever_makes_the_key(): void
    {
        $admin = $this->admin(apart: [Permission::SystemGlobalAdmin, Permission::ReportsPersonalDataExport]);
        $before = DB::table('integration_keys')->count();

        foreach ([Permission::SystemIntegrationKeyManage, Permission::SystemGlobalAdmin, Permission::SystemSettingManage] as $personOnly) {
            $this->callOperation('POST', '/api/v1/integrationKeys', ['name' => 'Too much', 'permissions' => ['system.job.view', $personOnly->value]], $admin['headers'])
                ->assertStatus(422)->assertJsonPath('error.code', 'personOnlyPermission')->assertJsonStructure(['error' => ['fields' => ['permissions']]]);
        }

        $this->assertSame($before, DB::table('integration_keys')->count());
        $this->assertSame([], $this->announced(HookName::IntegrationKeyCreated));
    }

    public function test_changing_a_person_s_saved_payment_method_is_for_a_person_only_and_never_a_key(): void
    {
        $admin = $this->admin();
        $before = DB::table('integration_keys')->count();

        $this->callOperation('POST', '/api/v1/integrationKeys', ['name' => 'Cards', 'permissions' => ['system.job.view', Permission::MoneyPaymentMethodChange->value]], $admin['headers'])
            ->assertStatus(422)->assertJsonPath('error.code', 'personOnlyPermission')->assertJsonStructure(['error' => ['fields' => ['permissions']]]);

        $this->assertSame($before, DB::table('integration_keys')->count());
    }

    public function test_a_key_is_never_given_a_permission_its_maker_does_not_hold(): void
    {
        $admin = $this->admin();
        $before = DB::table('integration_keys')->count();

        $this->callOperation('POST', '/api/v1/integrationKeys', ['name' => 'More than mine', 'permissions' => ['members.plan.view']], $admin['headers'])
            ->assertStatus(422)->assertJsonPath('error.code', 'permissionNotHeld');
        $this->callOperation('POST', '/api/v1/integrationKeys', ['name' => 'Frontend', 'permissions' => ['system.callerAddress.state']], $admin['headers'])
            ->assertStatus(422)->assertJsonPath('error.code', 'permissionNotHeld');

        $this->assertSame($before, DB::table('integration_keys')->count());
    }

    public function test_a_key_that_reads_personal_data_needs_the_export_permission_and_an_end(): void
    {
        $withoutExport = $this->admin([Area::System->value => Level::Manage, Area::Members->value => Level::View]);
        $withExport = $this->admin([Area::System->value => Level::Manage, Area::Members->value => Level::View], [Permission::ReportsPersonalDataExport]);
        $expiresAt = now()->addDays(30)->startOfSecond()->utc();
        $body = ['name' => 'Roster export', 'permissions' => ['members.person.list']];

        $this->callOperation('POST', '/api/v1/integrationKeys', [...$body, 'expiresAt' => $expiresAt->format('Y-m-d\TH:i:s\Z')], $withoutExport['headers'])
            ->assertStatus(422)->assertJsonPath('error.code', 'exportPermissionNeeded');
        $this->callOperation('POST', '/api/v1/integrationKeys', $body, $withExport['headers'])
            ->assertStatus(422)->assertJsonPath('error.code', 'endDateNeeded')->assertJsonStructure(['error' => ['fields' => ['expiresAt']]]);
        $this->callOperation('POST', '/api/v1/integrationKeys', [...$body, 'expiresAt' => now()->subMinute()->format('Y-m-d\TH:i:sP')], $withExport['headers'])
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['expiresAt']]]);
        $made = $this->callOperation('POST', '/api/v1/integrationKeys', [...$body, 'expiresAt' => $expiresAt->format('Y-m-d\TH:i:s\Z')], $withExport['headers']);

        $made->assertStatus(201)->assertJsonPath('integrationKey.expiresAt', $expiresAt->format('Y-m-d\TH:i:s\Z'));
        $this->assertSame([true], array_column($this->announced(HookName::IntegrationKeyCreated), 'readsPersonalData'));
    }

    public function test_the_starting_system_admin_role_makes_a_frontends_key(): void
    {
        $role = $this->app->make(RoleService::class)->firstCarrying(Permission::SystemGlobalAdmin);
        $this->assertInstanceOf(Role::class, $role);
        $signedIn = $this->callers->admin();
        $this->assertInstanceOf(RoleGrant::class, $this->app->make(RoleGrantService::class)->give($signedIn['person'], $role, null, null));

        $this->makeKey($signedIn['headers'], ['system.callerAddress.state']);
    }

    public function test_a_key_that_reads_the_webhook_delivery_log_needs_the_export_permission(): void
    {
        $admin = $this->admin();

        foreach (['system.webhookDelivery.view', 'system.webhookDelivery.replay'] as $permission) {
            $this->callOperation('POST', '/api/v1/integrationKeys', ['name' => 'Deliveries', 'permissions' => [$permission], 'expiresAt' => now()->addDay()->utc()->format('Y-m-d\TH:i:s\Z')], $admin['headers'])
                ->assertStatus(422)->assertJsonPath('error.code', 'exportPermissionNeeded');
        }
    }

    public function test_an_expectation_longer_than_a_year_is_refused_on_make_and_on_change(): void
    {
        $admin = $this->admin();
        $tooLong = IntegrationKeyFields::MOST_EXPECTED_SECONDS + 1;

        $this->callOperation('POST', '/api/v1/integrationKeys', ['name' => 'Slow', 'permissions' => ['system.job.view'], 'heartbeatIntervalSeconds' => 3_000_000_000], $admin['headers'])
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['heartbeatIntervalSeconds']]]);
        $this->callOperation('POST', '/api/v1/integrationKeys', ['name' => 'Slow', 'permissions' => ['system.job.view'], 'heartbeatIntervalSeconds' => $tooLong], $admin['headers'])
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['heartbeatIntervalSeconds']]]);
        $made = $this->makeKey($admin['headers'], ['system.job.view'], ['heartbeatIntervalSeconds' => IntegrationKeyFields::MOST_EXPECTED_SECONDS]);
        $this->callOperation('PATCH', '/api/v1/integrationKeys/'.$made['id'], ['heartbeatIntervalSeconds' => 3_000_000_000], $admin['headers'])
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['heartbeatIntervalSeconds']]]);
    }

    public function test_an_undeclared_input_field_and_a_bad_value_are_refused(): void
    {
        $admin = $this->admin();

        $this->callOperation('POST', '/api/v1/integrationKeys', ['name' => 'Key', 'permissions' => ['system.job.view'], 'type' => 'frontend'], $admin['headers'])
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['type']]]);
        $this->callOperation('POST', '/api/v1/integrationKeys', ['name' => 'Key', 'permissions' => ['system.noSuchThing']], $admin['headers'])
            ->assertStatus(400)->assertJsonPath('error.code', 'malformed');
        $this->callOperation('POST', '/api/v1/integrationKeys', ['name' => 'Key', 'permissions' => []], $admin['headers'])
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['permissions']]]);
        $this->callOperation('POST', '/api/v1/integrationKeys', ['name' => 'Key', 'permissions' => ['system.job.view'], 'heartbeatIntervalSeconds' => 59], $admin['headers'])
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['heartbeatIntervalSeconds']]]);
    }

    public function test_the_operation_refuses_what_its_declarations_refuse(): void
    {
        $admin = $this->admin();
        $member = $this->callers->signedIn();
        $personal = $this->callers->withPersonalToken();
        $body = ['name' => 'Key', 'permissions' => ['system.job.view']];

        $this->callOperation('POST', '/api/v1/integrationKeys', $body)->assertStatus(401)->assertJsonPath('error.code', 'noCredential');
        $this->callOperation('POST', '/api/v1/integrationKeys', $body, $member['headers'])->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('POST', '/api/v1/integrationKeys', $body, $personal['headers'])->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');
        $this->reauthentications->given = false;
        $this->callOperation('POST', '/api/v1/integrationKeys', $body, $admin['headers'])->assertStatus(403)->assertJsonPath('error.code', 'reauthenticationNeeded');
        $this->assertSame('recent', $this->reauthentications->asked[0][0]->value);
    }
}
