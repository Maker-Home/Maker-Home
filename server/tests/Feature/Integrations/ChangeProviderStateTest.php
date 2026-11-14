<?php

declare(strict_types=1);

namespace Tests\Feature\Integrations;

use App\Contracts\ActorContext;
use App\Contracts\NamedLock;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\ProviderState;
use App\Services\Integrations\ProviderAdministration;
use App\Services\Integrations\ProviderDependents;
use App\Support\Database\PostgresNamedLock;
use App\Support\Integrations\InstalledProvider;
use App\Support\Notifications\NotificationSettings;
use App\Support\Refusal;
use App\Support\SettingDeclarations;
use Illuminate\Support\Facades\DB;
use Tests\Support\FakeActorContext;
use Tests\Support\Integrations\FakeSettingDependency;
use Tests\Support\Integrations\ScriptedProvider;
use Tests\Support\SecondFactor\ShortWaitLock;
use Tests\Support\StaticSettings;

/**
 * The operation changeProviderState (docs/design.md INT-12, INT-15, SEC-25, R213): a provider is enabled,
 * wound down and switched off; one that does not fit is refused in use and nothing else, whatever waits on
 * it, since it is handed to nothing; one a part's setting names for its work is neither wound down nor
 * switched off; one that still serves what it has is wound down and not switched off; enabling one is in
 * the audit trail; and two changes of state go one after the other.
 */
final class ChangeProviderStateTest extends IntegrationsTestCase
{
    private StaticSettings $settings;

    public function test_a_provider_is_enabled_and_wound_down_and_each_change_is_audited(): void
    {
        $provider = $this->provider($this->placeProvider());
        // Another transport in use carries email, so email does not depend on this one (INT-13).
        $this->enable($this->placeProvider());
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

    public function test_a_provider_built_for_another_version_is_refused_in_use_and_nothing_else(): void
    {
        $provider = $this->provider($this->placeProvider(['contractVersion' => '9']));
        [$adminId, $as] = $this->person([Permission::SystemProviderManage]);
        $this->permissions->reach($adminId, $provider->id);

        $this->callOperation('PUT', '/api/v1/providers/'.$provider->id->value.'/state', ['state' => 'inUse'], $as)
            ->assertStatus(422)->assertJsonPath('error.code', 'interfaceVersionMismatch');
        $this->callOperation('PUT', '/api/v1/providers/'.$provider->id->value.'/state', ['state' => 'closing'], $as)->assertStatus(200)->assertJsonPath('state', 'closing');
        $this->callOperation('PUT', '/api/v1/providers/'.$provider->id->value.'/state', ['state' => 'off'], $as)->assertStatus(200);
    }

    public function test_a_provider_in_use_that_stops_fitting_is_wound_down_and_switched_off_whatever_waits_on_it(): void
    {
        $provider = $this->enable($this->placeProvider(), settings: ['signingSecret' => 'state-secret']);
        $body = (string) json_encode(['record' => 'r1', 'id' => 'stranded']);
        $this->sendCall($provider->id, $body, [ScriptedProvider::SIGNATURE => ScriptedProvider::signature($body, 'state-secret')])->assertStatus(204);
        $manifest = $this->folders->root.'/'.$provider->name().'/manifest.json';
        $fields = (array) json_decode((string) file_get_contents($manifest), true);
        file_put_contents($manifest, (string) json_encode([...$fields, 'contractVersion' => '9']));
        $this->placeProvider();
        $this->assertNotNull($this->provider($provider->name())->unfit);

        // It is the only transport that carries email, and a call waits for it: neither is asked of a
        // provider handed to nothing. Given through the service, since this process's path resolver read
        // the folders before the provider stopped fitting.
        $historyOnly = $this->changeState($provider->name(), ProviderState::HistoryOnly);
        $off = $this->changeState($provider->name(), ProviderState::Off);
        $inUse = $this->changeState($provider->name(), ProviderState::InUse);

        $this->assertInstanceOf(InstalledProvider::class, $historyOnly);
        $this->assertSame(ProviderState::HistoryOnly, $historyOnly->state);
        $this->assertInstanceOf(InstalledProvider::class, $off);
        $this->assertSame(ProviderState::Off, $off->state);
        $this->assertInstanceOf(Refusal::class, $inUse);
        $this->assertSame(RefusalCode::InterfaceVersionMismatch, $inUse->code);
        $this->assertSame(['waiting'], DB::table('incoming_webhooks')->where('provider_id', $provider->recordId)->pluck('state')->all(), 'The call is kept, for when a fitting folder is accepted.');
    }

    public function test_the_only_transport_email_goes_by_is_neither_wound_down_nor_made_history_only_while_it_is_the_only_one(): void
    {
        $only = $this->enable($this->placeProvider());
        [$adminId, $as] = $this->person([Permission::SystemProviderManage]);
        $this->permissions->reach($adminId, $only->id);

        foreach (['closing', 'historyOnly', 'off'] as $state) {
            $refused = $this->callOperation('PUT', '/api/v1/providers/'.$only->id->value.'/state', ['state' => $state], $as);
            $refused->assertStatus(409)->assertJsonPath('error.code', 'stillDependedOn');
            $this->assertStringContainsString('the setting '.NotificationSettings::EMAIL_TRANSPORT.' is empty', (string) $refused->json('error.message'));
        }
        $this->assertSame(ProviderState::InUse, $this->provider($only->name())->state, 'Sign-in links and notices still go by it.');

        $this->enable($this->placeProvider());
        $this->callOperation('PUT', '/api/v1/providers/'.$only->id->value.'/state', ['state' => 'closing'], $as)->assertStatus(200)->assertJsonPath('state', 'closing');
    }

    public function test_the_only_transport_email_goes_by_with_an_update_waiting_is_not_wound_down_by_the_change_that_accepts_it(): void
    {
        $this->settingDependency();
        $only = $this->enable($this->placeProvider());
        $manifest = $this->folders->root.'/'.$only->name().'/manifest.json';
        file_put_contents($manifest, str_replace('"1.0.0"', '"2.0.0"', (string) file_get_contents($manifest)));
        $this->placeProvider(['abilities' => ['carriesText']]);
        $this->assertTrue($this->provider($only->name())->updateWaiting);

        $closing = $this->changeState($only->name(), ProviderState::Closing);
        $historyOnly = $this->changeState($only->name(), ProviderState::HistoryOnly);
        $off = $this->changeState($only->name(), ProviderState::Off);

        foreach ([$closing, $historyOnly] as $refused) {
            $this->assertInstanceOf(Refusal::class, $refused, 'Closing and history only accept the folder, so it would fit and take no email.');
            $this->assertSame(RefusalCode::StillDependedOn, $refused->code);
            $this->assertStringContainsString('the setting '.NotificationSettings::EMAIL_TRANSPORT.' is empty', $refused->message);
        }
        $this->assertInstanceOf(InstalledProvider::class, $off, 'Off accepts nothing, so the way out of a broken provider stays.');
        $this->assertSame(ProviderState::Off, $off->state);
    }

    public function test_a_change_of_state_waits_for_another_change_of_state_to_commit_and_is_refused_past_the_wait(): void
    {
        $provider = $this->enable($this->placeProvider());
        $this->enable($this->placeProvider());
        $this->app->instance(NamedLock::class, new ShortWaitLock($this->app->make(PostgresNamedLock::class)));
        $this->app->forgetInstance(ProviderAdministration::class);
        config(['database.connections.otherChange' => config('database.connections.'.config('database.default'))]);
        $other = DB::connection('otherChange');
        $other->beginTransaction();
        try {
            $this->assertTrue($this->app->make(PostgresNamedLock::class)->takeForTransaction('providers.state', 0.0, $other));
            $waited = $this->changeState($provider->name(), ProviderState::Closing);
        } finally {
            $other->rollBack();
        }
        $after = $this->changeState($provider->name(), ProviderState::Closing);

        $this->assertInstanceOf(Refusal::class, $waited, 'Another change of state had not committed, so what it changes is not known yet.');
        $this->assertSame(RefusalCode::Unavailable, $waited->code);
        $this->assertInstanceOf(InstalledProvider::class, $after);
        $this->assertSame(ProviderState::Closing, $after->state);
    }

    public function test_a_provider_a_setting_names_for_its_work_is_not_wound_down_and_one_that_still_serves_is_wound_down_but_not_switched_off(): void
    {
        $dependency = $this->settingDependency();
        $named = $this->enable($this->placeProvider(['abilities' => ['carriesText', 'carriesEmail']]));
        $serving = $this->enable($this->placeProvider(['abilities' => ['carriesEmail']]), settings: ['signingSecret' => 'state-secret']);
        $this->settings->set($dependency->setting, $named->id->value);
        $body = (string) json_encode(['record' => 'r2', 'id' => 'waits']);
        $this->sendCall($serving->id, $body, [ScriptedProvider::SIGNATURE => ScriptedProvider::signature($body, 'state-secret')])->assertStatus(204);
        [$adminId, $as] = $this->person([Permission::SystemProviderManage]);
        $this->permissions->reach($adminId, $named->id);
        $this->permissions->reach($adminId, $serving->id);

        foreach (['closing', 'historyOnly'] as $state) {
            $refused = $this->callOperation('PUT', '/api/v1/providers/'.$named->id->value.'/state', ['state' => $state], $as);
            $refused->assertStatus(409)->assertJsonPath('error.code', 'stillDependedOn');
            $this->assertStringContainsString("The setting {$dependency->setting} names it", (string) $refused->json('error.message'));
        }
        $this->callOperation('PUT', '/api/v1/providers/'.$serving->id->value.'/state', ['state' => 'closing'], $as)->assertStatus(200);
        $this->callOperation('PUT', '/api/v1/providers/'.$serving->id->value.'/state', ['state' => 'off'], $as)
            ->assertStatus(409)->assertJsonPath('error.code', 'stillDependedOn');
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
     * Give a provider a state as an admin would, through the service the operation uses.
     *
     * @param  string  $name  The provider's name.
     * @param  ProviderState  $state  The state.
     */
    private function changeState(string $name, ProviderState $state): InstalledProvider|Refusal
    {
        $administration = $this->app->make(ProviderAdministration::class);

        return $this->app->make(ActorContext::class)->actingAs(FakeActorContext::person(), fn (): InstalledProvider|Refusal => DB::transaction(fn (): InstalledProvider|Refusal => $administration->changeState($this->provider($name), $state)));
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
