<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Contracts\ActorContext;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\PluginState;
use App\Services\Integrations\PluginAdministration;
use App\Services\Integrations\PluginFolders;
use App\Services\Integrations\PluginRecords;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Notifications\NotificationSettings;
use App\Support\Refusal;
use App\Support\Settings\SettingChecks;
use App\Support\System\SystemSettings;
use Illuminate\Support\Facades\DB;
use Tests\Support\FakeActorContext;
use Tests\Support\Integrations\TestPluginFolders;

/**
 * The transports that email and alerts go by still depend on being there (docs/design.md INT-13, INT-15,
 * LOG-5): the one a setting names is not switched off while the setting names it, nor the one transport in
 * use that carries email while no setting names one, nor wound down, since closing and history only take
 * on no new work either; each setting takes only a transport in use, fitting, that carries its channel;
 * and a stored value that names one not in use is named by the check of waiting plugins.
 */
final class TransportSettingDependentsTest extends NotificationsTestCase
{
    /** @var list<PluginState> The states that take on no new work, each asked of a setting's dependent. */
    private const array WINDING_DOWN = [PluginState::Closing, PluginState::HistoryOnly, PluginState::Off];

    public function test_the_transport_the_email_setting_names_is_neither_wound_down_nor_switched_off_until_the_setting_changes(): void
    {
        $named = $this->transport(['carriesEmail']);
        $this->transport(['carriesEmail']);
        $this->settings->set(NotificationSettings::EMAIL_TRANSPORT, $named->id->value);

        $refusals = array_map(fn (PluginState $state): InstalledPlugin|Refusal => $this->changeState($named, $state), self::WINDING_DOWN);
        $this->settings->set(NotificationSettings::EMAIL_TRANSPORT, '');
        $switched = $this->changeState($this->plugin($named->name()), PluginState::Off);

        foreach ($refusals as $refused) {
            $this->assertInstanceOf(Refusal::class, $refused);
            $this->assertSame(RefusalCode::StillDependedOn, $refused->code);
            $this->assertStringContainsString(NotificationSettings::EMAIL_TRANSPORT, $refused->message);
        }
        $this->assertInstanceOf(InstalledPlugin::class, $switched);
        $this->assertSame(PluginState::Off, $switched->state);
    }

    public function test_the_one_transport_in_use_that_carries_email_is_not_switched_off_while_no_setting_names_one(): void
    {
        $only = $this->transport(['carriesEmail']);
        $this->transport(['carriesChat']);
        $this->settings->set(NotificationSettings::EMAIL_TRANSPORT, '');

        $refused = $this->changeState($only, PluginState::Off);
        $this->transport(['carriesEmail']);
        $switched = $this->changeState($this->plugin($only->name()), PluginState::Off);

        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertStringContainsString('the only plugin in use that carries email', $refused->message);
        $this->assertInstanceOf(InstalledPlugin::class, $switched, 'With another in use that carries email, it may go.');
    }

    public function test_the_transport_alerts_are_posted_at_is_neither_wound_down_nor_switched_off_until_the_setting_changes(): void
    {
        $this->transport(['carriesEmail']);
        $posting = $this->transport(['carriesChat', 'toSharedPlace']);
        $this->settings->set(SystemSettings::ALERT_TRANSPORT, $posting->id->value);

        $refusals = array_map(fn (PluginState $state): InstalledPlugin|Refusal => $this->changeState($posting, $state), self::WINDING_DOWN);
        $this->settings->set(SystemSettings::ALERT_TRANSPORT, '');
        $switched = $this->changeState($this->plugin($posting->name()), PluginState::Off);

        foreach ($refusals as $refused) {
            $this->assertInstanceOf(Refusal::class, $refused);
            $this->assertSame(RefusalCode::StillDependedOn, $refused->code);
            $this->assertStringContainsString(SystemSettings::ALERT_TRANSPORT, $refused->message);
        }
        $this->assertInstanceOf(InstalledPlugin::class, $switched);
    }

    public function test_the_alert_setting_takes_an_installed_transport_that_posts_to_a_shared_place_or_nothing(): void
    {
        $checks = $this->app->make(SettingChecks::class);
        $posting = $this->transport(['carriesChat', 'toSharedPlace']);
        $directOnly = $this->transport(['carriesChat']);

        $this->assertNull($checks->problem(SystemSettings::ALERT_TRANSPORT, ''));
        $this->assertNull($checks->problem(SystemSettings::ALERT_TRANSPORT, $posting->id->value));
        $this->assertNotNull($checks->problem(SystemSettings::ALERT_TRANSPORT, $directOnly->id->value), 'A transport that posts to no shared place.');
        $this->assertNotNull($checks->problem(SystemSettings::ALERT_TRANSPORT, $this->ids->next()->value), 'An id no transport has.');
    }

    public function test_neither_setting_takes_a_transport_that_is_off_wound_down_or_built_for_another_version(): void
    {
        $checks = $this->app->make(SettingChecks::class);
        $abilities = ['carriesEmail', 'carriesChat', 'toSharedPlace'];
        $notInUse = array_map(fn (PluginState $state): InstalledPlugin => $this->transport($abilities, $state), self::WINDING_DOWN);
        $unfit = $this->transport($abilities);
        $manifest = $this->folders->root.'/'.$unfit->name().'/manifest.json';
        file_put_contents($manifest, (string) json_encode([...(array) json_decode((string) file_get_contents($manifest), true), 'contractVersion' => '9']));
        $this->transport(['carriesText']);
        $notInUse[] = $this->plugin($unfit->name());
        $inUse = $this->transport($abilities);

        foreach ([NotificationSettings::EMAIL_TRANSPORT, SystemSettings::ALERT_TRANSPORT] as $setting) {
            foreach ($notInUse as $plugin) {
                $this->assertNotNull($checks->problem($setting, $plugin->id->value), "{$setting} names a transport that is {$plugin->state->value}.");
            }
            $this->assertNull($checks->problem($setting, $inUse->id->value), 'Enabled first, then named.');
        }
        $this->assertStringContainsString('put it in use first', (string) $checks->problem(NotificationSettings::EMAIL_TRANSPORT, $notInUse[1]->id->value));
        $this->assertStringContainsString('does not fit', (string) $checks->problem(SystemSettings::ALERT_TRANSPORT, $notInUse[3]->id->value));
    }

    public function test_the_check_of_waiting_plugins_names_a_setting_that_already_names_a_transport_not_in_use(): void
    {
        $closing = $this->transport(['carriesEmail'], PluginState::Closing);
        $this->settings->set(NotificationSettings::EMAIL_TRANSPORT, $closing->id->value);

        TestPluginFolders::switchOffTheGone($this->app->make(PluginFolders::class), $this->app->make(PluginRecords::class), $this->app->make(ActorContext::class));

        [$exit, $output] = $this->runCommand('mh:plugins:waiting');
        $this->settings->set(NotificationSettings::EMAIL_TRANSPORT, '');
        [$exitAfter, $outputAfter] = $this->runCommand('mh:plugins:waiting');

        $this->assertSame(1, $exit, $output);
        $this->assertStringContainsString('The setting '.NotificationSettings::EMAIL_TRANSPORT.": The transport {$closing->name()} is closing", $output);
        $this->assertSame(0, $exitAfter, $outputAfter);
        $this->assertStringNotContainsString(NotificationSettings::EMAIL_TRANSPORT, $outputAfter);
    }

    /**
     * Give a plugin a state as an admin would.
     *
     * @param  InstalledPlugin  $plugin  The plugin.
     * @param  PluginState  $state  The state.
     */
    private function changeState(InstalledPlugin $plugin, PluginState $state): InstalledPlugin|Refusal
    {
        $administration = $this->app->make(PluginAdministration::class);

        return $this->actors->actingAs(FakeActorContext::person(), static fn (): InstalledPlugin|Refusal => DB::transaction(static fn (): InstalledPlugin|Refusal => $administration->changeState($plugin, $state)));
    }
}
