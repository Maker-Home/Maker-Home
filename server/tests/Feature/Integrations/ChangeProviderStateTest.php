<?php

declare(strict_types=1);

namespace Tests\Feature\Integrations;

use App\Contracts\SettingsReader;
use App\Enums\Catalogue\Permission;
use App\Enums\Integrations\ProviderState;
use App\Services\Integrations\ProviderDependents;
use App\Support\SettingDeclarations;
use Illuminate\Support\Facades\DB;
use Tests\Support\Integrations\FakeSettingDependency;
use Tests\Support\Integrations\ScriptedProvider;
use Tests\Support\StaticSettings;

/**
 * The operation changeProviderState (docs/design.md INT-12, INT-15, SEC-25): a provider is enabled, wound
 * down and switched off; one built for another version is refused anything but off; one that something
 * still depends on is not switched off, a provider a part's setting names for its work among them;
 * enabling one is in the audit trail.
 */
final class ChangeProviderStateTest extends IntegrationsTestCase
{
    private StaticSettings $settings;

    public function test_a_provider_is_enabled_and_wound_down_and_each_change_is_audited(): void
    {
        $provider = $this->provider($this->placeProvider());
        [$adminId, $as] = $this->person([Permission::SystemProviderManage]);
        $this->permissions->reach($adminId, $provider->id);

        $inUse = $this->callOperation('PUT', '/api/v1/providers/'.$provider->id->value.'/state', ['state' => 'inUse'], $as);
        $closing = $this->callOperation('PUT', '/api/v1/providers/'.$provider->id->value.'/state', ['state' => 'closing'], $as);
        $off = $this->callOperation('PUT', '/api/v1/providers/'.$provider->id->value.'/state', ['state' => 'off'], $as);

        $inUse->assertStatus(200)->assertJsonPath('state', 'inUse')->assertJsonPath('id', $provider->id->value);
        $closing->assertStatus(200)->assertJsonPath('state', 'closing');
        $off->assertStatus(200)->assertJsonPath('state', 'off')->assertJsonPath('incomingWebhookAddress', null);
        $this->assertSame('no-store', $inUse->headers->get('Cache-Control'));
        $this->assertSame(['created', 'updated', 'updated', 'updated'], DB::table('audit_entries')->where('record_kind', 'providerRecord')
            ->where('record_public_id', $provider->id->value)->orderBy('sequence')->pluck('action')->all());
    }

    public function test_a_provider_built_for_another_version_is_refused_anything_but_off(): void
    {
        $provider = $this->provider($this->placeProvider(['contractVersion' => '9']));
        [$adminId, $as] = $this->person([Permission::SystemProviderManage]);
        $this->permissions->reach($adminId, $provider->id);

        $this->callOperation('PUT', '/api/v1/providers/'.$provider->id->value.'/state', ['state' => 'inUse'], $as)
            ->assertStatus(422)->assertJsonPath('error.code', 'interfaceVersionMismatch');
        $this->callOperation('PUT', '/api/v1/providers/'.$provider->id->value.'/state', ['state' => 'off'], $as)->assertStatus(200);
    }

    public function test_a_provider_with_calls_still_waiting_is_not_switched_off(): void
    {
        $provider = $this->enable($this->placeProvider(), settings: ['signingSecret' => 'state-secret']);
        // Another transport in use carries email, so email does not depend on this one (INT-13).
        $this->enable($this->placeProvider());
        $body = (string) json_encode(['record' => 'r1', 'id' => 'c1']);
        $this->sendCall($provider->id, $body, [ScriptedProvider::SIGNATURE => ScriptedProvider::signature($body, 'state-secret')])->assertStatus(204);
        [$adminId, $as] = $this->person([Permission::SystemProviderManage]);
        $this->permissions->reach($adminId, $provider->id);

        $this->callOperation('PUT', '/api/v1/providers/'.$provider->id->value.'/state', ['state' => 'off'], $as)
            ->assertStatus(409)->assertJsonPath('error.code', 'stillDependedOn');
        $this->workCalls($provider->id);
        $this->callOperation('PUT', '/api/v1/providers/'.$provider->id->value.'/state', ['state' => 'off'], $as)->assertStatus(200);
    }

    public function test_a_provider_a_setting_names_for_its_work_is_not_switched_off_until_the_setting_names_another(): void
    {
        $dependency = $this->settingDependency();
        $named = $this->enable($this->placeProvider(['abilities' => ['carriesText']]));
        $other = $this->enable($this->placeProvider(['abilities' => ['carriesText']]));
        $this->settings->set($dependency->setting, $named->id->value);
        [$adminId, $as] = $this->person([Permission::SystemProviderManage]);
        $this->permissions->reach($adminId, $named->id);
        $this->permissions->reach($adminId, $other->id);

        $refused = $this->callOperation('PUT', '/api/v1/providers/'.$named->id->value.'/state', ['state' => 'off'], $as);

        $refused->assertStatus(409)->assertJsonPath('error.code', 'stillDependedOn');
        $this->assertStringContainsString("The setting {$dependency->setting} names it", (string) $refused->json('error.message'));
        $this->callOperation('PUT', '/api/v1/providers/'.$other->id->value.'/state', ['state' => 'off'], $as)->assertStatus(200);
        $this->settings->set($dependency->setting, $other->id->value);
        $this->callOperation('PUT', '/api/v1/providers/'.$named->id->value.'/state', ['state' => 'off'], $as)->assertStatus(200);
    }

    public function test_with_the_setting_empty_the_only_provider_in_use_that_does_the_work_is_not_switched_off(): void
    {
        $dependency = $this->settingDependency();
        $only = $this->enable($this->placeProvider(['abilities' => ['carriesText']]));
        $emailOnly = $this->enable($this->placeProvider(['abilities' => ['carriesEmail']]));
        // A second transport that carries email, so the notifications part's own setting holds neither.
        $this->enable($this->placeProvider(['abilities' => ['carriesEmail']]));
        [$adminId, $as] = $this->person([Permission::SystemProviderManage]);
        $this->permissions->reach($adminId, $only->id);
        $this->permissions->reach($adminId, $emailOnly->id);

        $refused = $this->callOperation('PUT', '/api/v1/providers/'.$only->id->value.'/state', ['state' => 'off'], $as);

        $refused->assertStatus(409)->assertJsonPath('error.code', 'stillDependedOn');
        $this->assertStringContainsString("the setting {$dependency->setting} is empty", (string) $refused->json('error.message'));
        $this->callOperation('PUT', '/api/v1/providers/'.$emailOnly->id->value.'/state', ['state' => 'off'], $as)->assertStatus(200);
        $this->enable($this->placeProvider(['abilities' => ['carriesText']]));
        $this->callOperation('PUT', '/api/v1/providers/'.$only->id->value.'/state', ['state' => 'off'], $as)->assertStatus(200);
    }

    public function test_a_state_there_is_not_an_undeclared_field_and_another_persons_provider_are_refused(): void
    {
        $provider = $this->provider($this->placeProvider());
        [$adminId, $as] = $this->person([Permission::SystemProviderManage]);
        [, $other] = $this->person([Permission::SystemProviderManage]);
        $this->permissions->reach($adminId, $provider->id);

        $this->callOperation('PUT', '/api/v1/providers/'.$provider->id->value.'/state', ['state' => 'removed'], $as)->assertStatus(400);
        $this->callOperation('PUT', '/api/v1/providers/'.$provider->id->value.'/state', ['state' => 'inUse', 'why' => 'x'], $as)
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['why']]]);
        $this->callOperation('PUT', '/api/v1/providers/'.$provider->id->value.'/state', ['state' => 'inUse'], $other)->assertStatus(404);
        $this->assertSame(ProviderState::Off, $this->provider($provider->name())->state);
    }

    /**
     * A setting of the test's own that names the provider text messages go by, declared through the seam
     * a part uses, with every setting read from values the test sets.
     */
    private function settingDependency(): FakeSettingDependency
    {
        $dependency = new FakeSettingDependency($this->app->make(SettingDeclarations::class), $this->app->make(ProviderDependents::class));
        $values = [];
        foreach ($this->app->make(SettingDeclarations::class)->all() as $name => $declaration) {
            $values[$name] = $declaration->default;
        }
        $this->settings = new StaticSettings($values);
        $this->app->instance(SettingsReader::class, $this->settings);

        return $dependency;
    }
}
