<?php

declare(strict_types=1);

namespace Tests\Feature\IntegrationKeys;

use App\Contracts\Hooks\HostResolver;
use App\Contracts\Hooks\OutboundHttp;
use App\Contracts\People\Suspensions;
use App\Contracts\ReauthenticationVerifier;
use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\Level;
use App\Enums\Catalogue\Permission;
use App\Models\Permissions\RoleGrant;
use App\Services\Permissions\RoleGrantService;
use App\Services\Permissions\RoleService;
use App\Services\SignIn\ReauthenticationService;
use App\Support\ActedBy;
use App\Support\Permissions\AreaLevels;
use App\Support\Permissions\RoleDefinition;
use App\Support\Refusal;
use App\Support\System\SystemSettings;
use Database\Fixtures\MembershipFixture;
use Illuminate\Support\Facades\DB;
use Tests\ApiTestCase;
use Tests\Support\Hooks\FakeOutboundHttp;
use Tests\Support\Hooks\FixedHostResolver;

/**
 * An integration key holds what its maker gives it (docs/design.md PRM-12, PRM-14, API-22): no permission is
 * for a person only, so a maker gives a key any permission a role gives that they hold for every record, money
 * and the system's own settings included, and a key given the global admin permission passes every check its
 * maker would (PRM-3). A key alone stands for a reauthentication. What does not change: a maker gives nothing
 * they do not hold, and a permission only a relationship or good standing gives is given by nobody; a key keeps
 * what it was given whatever becomes of its maker, a role ended or a suspension; a key of fixed shape is its
 * shape alone; a key that reads personal data, one given the global admin permission among them, is made
 * only by a holder of the permission to export personal data, with an end; and the twelve operations that change
 * how a person signs in or make a token or a key refuse a key alone and change nothing.
 */
final class KeyHoldsWhatItsMakerGivesTest extends IntegrationKeysTestCase
{
    public function test_a_key_given_permissions_once_kept_for_a_person_sets_a_tax_class_changes_a_setting_and_registers_a_client_recorded_as_the_key(): void
    {
        $admin = $this->admin([Area::System->value => Level::Manage, Area::Money->value => Level::Manage]);
        $made = $this->makeKey($admin['headers'], [Permission::MoneyTaxClassEdit->value, Permission::SystemSettingDelete, Permission::SystemSettingEdit->value, Permission::SystemClientCreate, Permission::SystemClientDelete, Permission::SystemClientEdit->value]);
        $key = $this->withKey($made['key']);
        // Each of the three asks a standing reauthentication, which nobody has given: the key stands for one.
        $this->reauthentications->given = false;
        $taxClass = 'goods'.$this->ids->next()->value;

        $this->callOperation('PUT', "/api/v1/taxClasses/{$taxClass}", ['name' => 'Goods', 'taxed' => false], $key)->assertStatus(200)->assertJsonPath('key', $taxClass);
        $this->callOperation('PUT', '/api/v1/settings/'.SystemSettings::ORGANIZATION_NAME, ['value' => 'Renamed by a script'], $this->withTagOf('/api/v1/settings/'.SystemSettings::ORGANIZATION_NAME, $key))->assertStatus(200)->assertJsonPath('value', 'Renamed by a script');
        $this->callOperation('POST', '/api/v1/clients', ['name' => 'Client '.$this->ids->next()->value, 'returnAddresses' => ['https://client.example.org/back']], $key)->assertStatus(201);

        foreach (['changeTaxClass', 'setSetting', 'registerClient'] as $operationId) {
            $entry = DB::table('audit_entries')->where('operation_id', $operationId)->where('actor_integration_key_id', $made['id'])->first();
            $this->assertNotNull($entry, "{$operationId} is recorded under the key.");
            $this->assertSame('integrationKey', $entry->actor_type);
        }
    }

    public function test_a_maker_gives_nothing_they_do_not_hold_and_nobody_gives_what_only_a_relationship_or_good_standing_gives(): void
    {
        $plain = $this->admin();
        $global = $this->admin(apart: [Permission::SystemGlobalAdmin, Permission::ReportsReportRunExportPersonalData]);
        $before = DB::table('integration_keys')->count();

        $this->callOperation('POST', '/api/v1/integrationKeys', ['name' => 'Taxes', 'permissions' => [Permission::MoneyTaxClassEdit->value]], $plain['headers'])
            ->assertStatus(422)->assertJsonPath('error.code', 'permissionNotHeld');
        foreach ([Permission::EventsRegistrationRegister, Permission::MembersWebsiteDirectoryView, Permission::MembersSignInOwn] as $byNoRole) {
            $this->callOperation('POST', '/api/v1/integrationKeys', ['name' => 'Own', 'permissions' => [$byNoRole->value], 'expiresAt' => now()->addDay()->utc()->format('Y-m-d\TH:i:s\Z')], $global['headers'])
                ->assertStatus(422)->assertJsonPath('error.code', 'permissionNotHeld');
        }

        $this->assertSame($before, DB::table('integration_keys')->count());
    }

    public function test_a_key_keeps_a_permission_once_its_makers_role_ends_and_keeps_all_while_its_maker_is_suspended(): void
    {
        $maker = $this->admin();
        $levels = [];
        foreach (Area::cases() as $area) {
            $levels[$area->value] = $area === Area::Money ? Level::Manage : Level::None;
        }
        $money = $this->app->make(RoleService::class)->create(new RoleDefinition('Taxes '.$this->ids->next()->value, new AreaLevels($levels), []));
        $taxes = $this->app->make(RoleGrantService::class)->give($maker['person'], $money, null, ActedBy::system());
        $this->assertInstanceOf(RoleGrant::class, $taxes);
        $key = $this->withKey($this->makeKey($maker['headers'], [Permission::MoneyTaxClassEdit->value, Permission::SystemSettingDelete, Permission::SystemSettingEdit->value])['key']);
        $setting = '/api/v1/settings/'.SystemSettings::ORGANIZATION_NAME;
        $this->callOperation('PUT', '/api/v1/taxClasses/goods'.$this->ids->next()->value, ['name' => 'Goods', 'taxed' => false], $key)->assertStatus(200);

        $this->assertTrue($this->app->make(RoleGrantService::class)->end($taxes, ActedBy::system()));
        $this->callOperation('PUT', '/api/v1/taxClasses/goods'.$this->ids->next()->value, ['name' => 'Goods', 'taxed' => false], $key)->assertStatus(200);
        $this->callOperation('PUT', $setting, ['value' => 'Still held'], $this->withTagOf($setting, $key))->assertStatus(200);

        $other = $this->admin();
        $suspensions = $this->app->make(Suspensions::class);
        $this->assertNotInstanceOf(Refusal::class, $suspensions->suspend($maker['person'], 'A test of suspension', ActedBy::person($other['person'])));
        $this->callOperation('PUT', $setting, ['value' => 'While suspended'], $this->withTagOf($setting, $key))->assertStatus(200);
        $this->callOperation('PUT', '/api/v1/taxClasses/goods'.$this->ids->next()->value, ['name' => 'Goods', 'taxed' => false], $key)->assertStatus(200);
        $this->assertTrue($suspensions->reinstate($maker['person'], ActedBy::person($other['person'])));
    }

    public function test_a_key_given_global_admin_passes_every_check_its_maker_would_and_reads_personal_data_so_it_carries_an_end(): void
    {
        $reader = $this->admin([Area::System->value => Level::Manage, Area::Members->value => Level::View]);
        $global = $this->admin(apart: [Permission::SystemGlobalAdmin]);
        $all = [Permission::SystemGlobalAdmin->value];
        $end = now()->addDay()->utc()->format('Y-m-d\TH:i:s\Z');

        $this->callOperation('POST', '/api/v1/integrationKeys', ['name' => 'People', 'permissions' => [Permission::MembersPersonIdentify, Permission::MembersPersonListView->value], 'expiresAt' => $end], $reader['headers'])
            ->assertStatus(422)->assertJsonPath('error.code', 'exportPermissionNeeded');

        $this->callOperation('POST', '/api/v1/integrationKeys', ['name' => 'All', 'permissions' => $all], $global['headers'])
            ->assertStatus(422)->assertJsonPath('error.code', 'endDateNeeded');
        $made = $this->makeKey($global['headers'], $all, ['expiresAt' => $end]);
        $this->callOperation('GET', '/api/v1/integrationKeys/'.$made['id'], headers: $global['headers'])->assertStatus(200)->assertJsonPath('readsPersonalData', true);
        $key = $this->withKey($made['key']);

        $this->callOperation('GET', '/api/v1/roles', headers: $key)->assertStatus(200);
        $this->callOperation('GET', '/api/v1/people', headers: $key)->assertStatus(200);
        $this->callOperation('PUT', '/api/v1/taxClasses/goods'.$this->ids->next()->value, ['name' => 'Goods', 'taxed' => false], $key)->assertStatus(200);
    }

    public function test_a_global_admin_key_is_never_believed_stating_a_callers_address_and_calls_no_first_party_operation_as_a_frontends_key_does(): void
    {
        $admin = $this->admin(apart: [Permission::SystemGlobalAdmin]);
        $global = $this->makeKey($admin['headers'], [Permission::SystemGlobalAdmin->value], ['expiresAt' => now()->addDay()->utc()->format('Y-m-d\TH:i:s\Z')]);
        $frontend = $this->makeKey($admin['headers'], [Permission::SystemCallerAddressState->value]);
        $target = $this->makeKey($admin['headers'], [Permission::SystemJobView, Permission::SystemScheduledJobView->value]);
        $stated = ['MH-Caller-Address' => '198.51.100.77'];

        $this->callOperation('PATCH', '/api/v1/integrationKeys/'.$target['id'], ['name' => 'By the key alone'], $this->withTagOf('/api/v1/integrationKeys/'.$target['id'], [...$this->withKey($global['key']), ...$stated]))->assertStatus(200);
        $this->callOperation('PATCH', '/api/v1/integrationKeys/'.$target['id'], ['name' => 'By the key beside a token'], $this->withTagOf('/api/v1/integrationKeys/'.$target['id'], [...$admin['headers'], ...$this->withKey($global['key']), ...$stated]))->assertStatus(200);
        $this->callOperation('PATCH', '/api/v1/integrationKeys/'.$target['id'], ['name' => 'Through the frontend'], $this->withTagOf('/api/v1/integrationKeys/'.$target['id'], [...$admin['headers'], ...$this->withKey($frontend['key']), ...$stated]))->assertStatus(200);

        $vouched = DB::table('audit_entries')->where('record_type', 'integrationKey')->where('record_public_id', $target['id'])->where('action', 'updated')
            ->orderBy('sequence')->get(['stated_address', 'address_vouched_by', 'vouching_integration_key_id'])->map(static fn (object $row): array => (array) $row)->all();
        $this->assertSame([
            ['stated_address' => null, 'address_vouched_by' => 'none', 'vouching_integration_key_id' => null],
            ['stated_address' => null, 'address_vouched_by' => 'none', 'vouching_integration_key_id' => null],
            ['stated_address' => '198.51.100.77', 'address_vouched_by' => 'frontendKey', 'vouching_integration_key_id' => $frontend['id']],
        ], ApiTestCase::withoutTags($vouched));
        $this->callOperation('POST', '/api/v1/frontendSignIns/passwords', null, [...$this->withKey($global['key']), ...$stated])
            ->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'system.signIn.pass');
    }

    public function test_a_key_given_the_permission_to_export_personal_data_carries_an_end_and_a_key_without_it_sends_no_personal_data_to_a_webhook(): void
    {
        $this->app->instance(HostResolver::class, new FixedHostResolver(['listener.example.org' => ['93.184.215.14']]));
        $this->app->instance(OutboundHttp::class, new FakeOutboundHttp);
        $exporter = $this->admin([Area::System->value => Level::Manage], [Permission::ReportsReportRunExportPersonalData]);
        $both = [Permission::SystemWebhookSubscriptionCreate, Permission::SystemWebhookSubscriptionDelete, Permission::SystemWebhookSubscriptionEdit->value, Permission::ReportsReportRunExportPersonalData->value];

        $this->callOperation('POST', '/api/v1/integrationKeys', ['name' => 'Hooks', 'permissions' => $both], $exporter['headers'])
            ->assertStatus(422)->assertJsonPath('error.code', 'endDateNeeded');
        $made = $this->makeKey($exporter['headers'], $both, ['expiresAt' => now()->addDay()->utc()->format('Y-m-d\TH:i:s\Z')]);
        $this->callOperation('GET', '/api/v1/integrationKeys/'.$made['id'], headers: $exporter['headers'])->assertStatus(200)->assertJsonPath('readsPersonalData', true);
        $manager = $this->withKey($this->makeKey($exporter['headers'], [Permission::SystemWebhookSubscriptionCreate, Permission::SystemWebhookSubscriptionDelete, Permission::SystemWebhookSubscriptionEdit->value])['key']);
        $before = DB::table('webhook_subscriptions')->count();

        $this->callOperation('POST', '/api/v1/webhookSubscriptions', ['address' => 'https://listener.example.org/hooks/'.$this->ids->next()->value, 'hooks' => ['membership.lapsed'], 'carriesPersonalData' => true], $manager)
            ->assertStatus(422)->assertJsonPath('error.code', 'exportPermissionNeeded');
        $this->assertSame($before, DB::table('webhook_subscriptions')->count());
    }

    public function test_a_maker_who_holds_a_permission_only_by_good_standing_gives_it_to_no_key(): void
    {
        $maker = $this->admin();
        $this->app->make(MembershipFixture::class)->inGoodStanding(holder: $maker['person']);

        $this->callOperation('POST', '/api/v1/integrationKeys', ['name' => 'Tools', 'permissions' => [Permission::AccessToolView->value]], $maker['headers'])
            ->assertStatus(422)->assertJsonPath('error.code', 'permissionNotHeld');
    }

    public function test_a_key_alone_stands_for_a_reauthentication_and_a_persons_token_is_asked_one_as_before(): void
    {
        $admin = $this->admin();
        $key = $this->withKey($this->makeKey($admin['headers'], [Permission::SystemSettingDelete, Permission::SystemSettingEdit->value])['key']);
        // The real records of reauthentications, in which this admin has given none.
        $this->app->instance(ReauthenticationVerifier::class, $this->app->make(ReauthenticationService::class));
        $setting = '/api/v1/settings/'.SystemSettings::ORGANIZATION_NAME;

        $this->callOperation('PUT', $setting, ['value' => 'By the person'], $this->withTagOf($setting, $admin['headers']))->assertStatus(403)->assertJsonPath('error.code', 'reauthenticationNeeded');
        $this->callOperation('PUT', $setting, ['value' => 'By the key'], $this->withTagOf($setting, $key))->assertStatus(200)->assertJsonPath('value', 'By the key');
    }

    public function test_a_key_alone_is_refused_each_of_the_twelve_operations_that_change_how_a_person_signs_in_or_make_a_credential_and_changes_nothing(): void
    {
        $maker = $this->admin(apart: [Permission::SystemGlobalAdmin, Permission::ReportsReportRunExportPersonalData]);
        $made = $this->makeKey($maker['headers'], [Permission::SystemGlobalAdmin->value, Permission::SystemIntegrationKeyCreate, Permission::SystemIntegrationKeyDelete, Permission::SystemIntegrationKeyEdit, Permission::SystemIntegrationKeyReplace->value], ['expiresAt' => now()->addDay()->utc()->format('Y-m-d\TH:i:s\Z')]);
        $key = $this->withKey($made['key']);
        $person = '/api/v1/people/'.$maker['personId'];
        $before = $this->credentialsOnFile($maker['person']->id);

        foreach ([
            ['POST', $person.'/personalTokens', ['name' => 'A script'], 'scopeExcludes'],
            ['POST', '/api/v1/integrationKeys', ['name' => 'Another', 'permissions' => [Permission::SystemJobView, Permission::SystemScheduledJobView->value]], 'scopeExcludes'],
            ['POST', '/api/v1/integrationKeys/'.$made['id'].'/replace', null, 'scopeExcludes'],
            ['PUT', $person.'/password', ['password' => 'a new password for the test'], 'permissionMissing'],
            ['POST', $person.'/ownSignInAddressChanges', ['email' => 'changed@example.org'], 'permissionMissing'],
            ['POST', $person.'/authenticatorSetUps', null, 'permissionMissing'],
            ['POST', $person.'/authenticators', ['code' => '123456'], 'permissionMissing'],
            ['DELETE', $person.'/authenticators/'.$this->ids->next()->value, null, 'permissionMissing'],
            ['POST', $person.'/recoveryCodeSets', null, 'permissionMissing'],
            ['POST', $person.'/passkeySetUps', null, 'permissionMissing'],
            ['POST', $person.'/passkeys', ['credential' => 'x'], 'permissionMissing'],
            ['DELETE', $person.'/passkeys/'.$this->ids->next()->value, null, 'permissionMissing'],
        ] as [$method, $path, $body, $code]) {
            $this->callOperation($method, $path, $body, $key)->assertStatus(403)->assertJsonPath('error.code', $code);
        }

        $this->assertSame($before, $this->credentialsOnFile($maker['person']->id));
        $this->callOperation('GET', '/api/v1/integrationKeys/current', headers: $key)->assertStatus(200)->assertJsonPath('permissionsHeld', [Permission::SystemGlobalAdmin->value, Permission::SystemIntegrationKeyCreate, Permission::SystemIntegrationKeyDelete, Permission::SystemIntegrationKeyEdit, Permission::SystemIntegrationKeyReplace->value]);
    }

    public function test_a_key_of_fixed_shape_gains_nothing_from_a_maker_who_holds_everything(): void
    {
        $global = $this->admin(apart: [Permission::SystemGlobalAdmin]);
        $frontend = $this->withKey($this->makeKey($global['headers'], [Permission::SystemCallerAddressState->value])['key']);

        $this->callOperation('GET', '/api/v1/roles', headers: $frontend)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
    }

    /**
     * What a person signs in by and the credentials on file, to show a refused call changed none of them.
     *
     * @param  int  $personId  The person's row key.
     * @return array<string, mixed>
     */
    private function credentialsOnFile(int $personId): array
    {
        return [
            'keys' => DB::table('integration_keys')->orderBy('id')->get(['id', 'secret_hash', 'revoked_at'])->map(static fn (object $row): array => (array) $row)->all(),
            'sessions' => DB::table('sign_in_sessions')->count(),
            'password' => DB::table('passwords')->where('person_id', $personId)->value('hash'),
            'factors' => [DB::table('authenticators')->count(), DB::table('passkeys')->count(), DB::table('recovery_codes')->count()],
        ];
    }
}
