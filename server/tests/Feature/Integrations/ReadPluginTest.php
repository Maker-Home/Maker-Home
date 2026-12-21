<?php

declare(strict_types=1);

namespace Tests\Feature\Integrations;

use App\Enums\Catalogue\Permission;
use App\Enums\Integrations\Capability;
use App\Enums\Integrations\PluginState;
use App\Services\Integrations\PluginLog;
use App\Services\Integrations\PluginRegistry;
use App\Support\Integrations\InstalledPlugin;
use Illuminate\Support\Facades\DB;
use Psr\Log\LoggerInterface;
use Tests\Support\MemoryLogger;

/**
 * The operation readPlugin (docs/design.md INT-2, INT-4, INT-6, INT-12, R575, SEC-6, SEC-10, SEC-25):
 * one plugin's page, whose settings section says whether it fits and why not and gives its settings and
 * whether each is set, never a secret; the lines it says of itself and the problems with its settings it
 * reports, the problems first, to a caller who may view plugins, and never one that names a secret; a
 * message transport that is on and posts to destinations has the section of them; a plugin the caller cannot reach is refused as one that does not exist
 * is, and one of which the caller may be shown no section is refused naming the permission to see its
 * settings.
 */
final class ReadPluginTest extends IntegrationsTestCase
{
    public function test_a_plugin_is_read_with_its_settings_and_no_secret(): void
    {
        $name = $this->placePlugin();
        $plugin = $this->enable($name, PluginState::Off, ['signingSecret' => 'read-secret-value', 'retries' => 3]);
        [$adminId, $as] = $this->person([Permission::SystemPluginView, Permission::SystemPluginFaultView, Permission::SystemPluginSettingView]);
        $this->permissions->authorize($adminId, $plugin->id);

        $response = $this->callOperation('GET', '/api/v1/plugins/'.$plugin->id->value, headers: $as);

        // A setting with no value still says its type, so a screen can give a number or a yes or no its first value.
        $response->assertStatus(200)->assertJsonPath('name', $name)->assertJsonPath('capability', 'messageTransportInterface')
            ->assertJsonCount(1, 'sections')->assertJsonPath('sections.0.type', 'settings')
            ->assertJsonPath('sections.0.details', null)->assertJsonPath('sections.0.importRuns', null)
            ->assertJsonPath('sections.0.settings.state', 'off')
            ->assertJsonPath('sections.0.settings.fits', true)->assertJsonPath('sections.0.settings.unfitReason', null)
            ->assertJsonPath('sections.0.settings.settings.0.isSet', true)->assertJsonPath('sections.0.settings.settings.0.value', null)->assertJsonPath('sections.0.settings.settings.3.value', 3)
            ->assertJsonPath('sections.0.settings.settings.3.type', 'integer')->assertJsonPath('sections.0.settings.settings.3.description', 'How often it tries.')
            ->assertJsonPath('sections.0.settings.settings.2.type', 'url');
        $this->assertSame('no-store', $response->headers->get('Cache-Control'));
        $this->assertStringNotContainsString('read-secret-value', (string) $response->getContent());
    }

    public function test_a_plugin_that_declares_it_says_what_it_says_of_itself_after_its_settings(): void
    {
        $name = $this->placePlugin(['abilities' => ['carriesEmail', 'reportsStatus']]);
        $plugin = $this->enable($name, PluginState::Off, ['signingSecret' => 'kept-secret-value']);
        $silent = $this->enable($this->placePlugin(), PluginState::Off, ['signingSecret' => 'other-secret-value']);
        [$adminId, $as] = $this->person([Permission::SystemPluginView, Permission::SystemPluginFaultView, Permission::SystemPluginSettingView]);
        $this->permissions->authorize($adminId, $plugin->id);
        $this->permissions->authorize($adminId, $silent->id);

        $response = $this->callOperation('GET', '/api/v1/plugins/'.$plugin->id->value, headers: $as);
        $quiet = $this->callOperation('GET', '/api/v1/plugins/'.$silent->id->value, headers: $as);

        $response->assertStatus(200)->assertJsonCount(2, 'sections')->assertJsonPath('sections.1.type', 'details')
            ->assertJsonPath('sections.1.settings', null)
            ->assertJsonPath('sections.1.details.lines', [['label' => 'Signing secret', 'value' => 'Set', 'at' => null, 'tone' => null]]);
        $this->assertContains('reportsStatus', (array) $response->json('sections.0.settings.abilities'), 'The ability is declared like any other.');
        $this->assertStringNotContainsString('kept-secret-value', (string) $response->getContent());
        $quiet->assertStatus(200)->assertJsonCount(1, 'sections');
    }

    public function test_a_message_transport_that_is_on_and_posts_to_destinations_has_their_section_and_another_plugin_has_none(): void
    {
        $poster = $this->enable($this->placePlugin(['abilities' => ['carriesChat', 'postsToDestinations']]), PluginState::InUse, ['signingSecret' => 'poster-secret-value']);
        $mailer = $this->enable($this->placePlugin(), PluginState::InUse, ['signingSecret' => 'mailer-secret-value']);
        [$adminId, $as] = $this->person([Permission::SystemPluginView, Permission::SystemPluginSettingView]);
        $this->permissions->authorize($adminId, $poster->id);
        $this->permissions->authorize($adminId, $mailer->id);

        $posting = $this->callOperation('GET', '/api/v1/plugins/'.$poster->id->value, headers: $as);
        $mailing = $this->callOperation('GET', '/api/v1/plugins/'.$mailer->id->value, headers: $as);

        $posting->assertStatus(200)->assertJsonCount(2, 'sections')->assertJsonPath('sections.1.type', 'destinations')
            ->assertJsonPath('sections.1.destinations.pluginId', $poster->id->value)->assertJsonPath('sections.1.settings', null);
        $mailing->assertStatus(200)->assertJsonCount(1, 'sections')->assertJsonPath('sections.0.type', 'settings');
    }

    public function test_a_line_that_names_a_secret_is_never_shown_and_is_recorded_as_a_fault_without_it(): void
    {
        $name = $this->placePlugin(['abilities' => ['carriesEmail', 'reportsStatus']]);
        $plugin = $this->enable($name, PluginState::InUse, ['signingSecret' => 'leaked-secret-value']);
        $this->script->misbehave($name, 'details', 'nonsense');
        [$adminId, $as] = $this->person([Permission::SystemPluginView, Permission::SystemPluginFaultView, Permission::SystemPluginSettingView]);
        $this->permissions->authorize($adminId, $plugin->id);

        $response = $this->callOperation('GET', '/api/v1/plugins/'.$plugin->id->value, headers: $as);

        $response->assertStatus(200)->assertJsonCount(1, 'sections')->assertJsonPath('sections.0.type', 'settings');
        $this->assertStringNotContainsString('leaked-secret-value', (string) $response->getContent());
        $faults = DB::table('plugin_faults')->where('plugin_id', $plugin->recordId)->get(['type', 'action', 'summary']);
        $this->assertSame([['nonsense', 'messageTransportInterface.details']], $faults->map(static fn (object $fault): array => [$fault->type, $fault->action])->all());
        $this->assertStringNotContainsString('leaked-secret-value', (string) json_encode($faults->all()));
    }

    public function test_a_problem_a_plugin_reports_with_its_settings_is_shown_first_in_its_own_words_and_it_stays_on(): void
    {
        $name = $this->placePlugin(['abilities' => ['carriesEmail', 'reportsStatus']]);
        $plugin = $this->enable($name, PluginState::InUse, ['signingSecret' => 'kept-secret-value']);
        $this->script->problems[$name] = [['Messages can\'t be sent', 'The company does not let the plugin send. Turn on sending for the account at the company.']];
        [$adminId, $as] = $this->person([Permission::SystemPluginView, Permission::SystemPluginSettingView]);
        $this->permissions->authorize($adminId, $plugin->id);

        $response = $this->callOperation('GET', '/api/v1/plugins/'.$plugin->id->value, headers: $as);

        $response->assertStatus(200)->assertJsonPath('sections.0.type', 'problems')->assertJsonPath('sections.0.settings', null)
            ->assertJsonPath('sections.0.problems.problems', [['title' => 'Messages can\'t be sent', 'detail' => 'The company does not let the plugin send. Turn on sending for the account at the company.', 'since' => null]])
            ->assertJsonPath('sections.1.type', 'settings')->assertJsonPath('sections.1.settings.state', 'inUse');
    }

    public function test_a_problem_that_names_a_secret_is_never_shown_and_is_recorded_as_a_fault_without_it(): void
    {
        $name = $this->placePlugin(['abilities' => ['carriesEmail', 'reportsStatus']]);
        $plugin = $this->enable($name, PluginState::InUse, ['signingSecret' => 'leaked-secret-value']);
        $this->script->misbehave($name, 'problems', 'nonsense');
        [$adminId, $as] = $this->person([Permission::SystemPluginView, Permission::SystemPluginSettingView]);
        $this->permissions->authorize($adminId, $plugin->id);

        $response = $this->callOperation('GET', '/api/v1/plugins/'.$plugin->id->value, headers: $as);

        $response->assertStatus(200)->assertJsonPath('sections.0.type', 'settings');
        $this->assertStringNotContainsString('leaked-secret-value', (string) $response->getContent());
        $faults = DB::table('plugin_faults')->where('plugin_id', $plugin->recordId)->get(['type', 'action', 'summary']);
        $this->assertSame([['nonsense', 'messageTransportInterface.problems']], $faults->map(static fn (object $fault): array => [$fault->type, $fault->action])->all());
        $this->assertStringNotContainsString('leaked-secret-value', (string) json_encode($faults->all()));
    }

    public function test_a_plugin_in_use_built_for_another_version_reads_that_it_does_not_fit_and_why_and_the_log_says_so_at_error(): void
    {
        $plugin = $this->enable($this->placePlugin());
        $this->updateManifest($plugin->name(), ['contractVersion' => '99']);
        [$adminId, $as] = $this->person([Permission::SystemPluginView, Permission::SystemPluginFaultView, Permission::SystemPluginSettingView]);
        $this->permissions->authorize($adminId, $plugin->id);
        $log = new MemoryLogger;
        $this->swap(LoggerInterface::class, $log);
        $this->app->forgetInstance(PluginLog::class);
        $this->app->forgetInstance(PluginRegistry::class);

        $response = $this->callOperation('GET', '/api/v1/plugins/'.$plugin->id->value, headers: $as);
        $registry = $this->app->make(PluginRegistry::class);
        $handed = $registry->ofCapability(Capability::MessageTransportInterface);

        $response->assertStatus(200)->assertJsonPath('sections.0.settings.state', 'inUse')->assertJsonPath('sections.0.settings.fits', false);
        $this->assertStringContainsString('it is of version 99 of its type', (string) $response->json('sections.0.settings.unfitReason'));
        $this->assertNotContains($plugin->name(), array_map(static fn (InstalledPlugin $one): string => $one->name(), $handed));
        $errors = array_values(array_filter($log->entries(), static fn (array $entry): bool => $entry['level'] === 'error' && ($entry['context']['plugin'] ?? null) === $plugin->name()));
        $this->assertNotSame([], $errors, 'A plugin in use that is handed to nothing is a fault somebody should look at.');
        $this->assertStringContainsString('it is of version 99 of its type', (string) $errors[0]['context']['reason']);
    }

    public function test_a_plugin_the_caller_cannot_reach_is_answered_as_one_that_does_not_exist(): void
    {
        $plugin = $this->plugin($this->placePlugin());
        [, $as] = $this->person([Permission::SystemPluginView, Permission::SystemPluginFaultView, Permission::SystemPluginSettingView]);

        $notTheirs = $this->callOperation('GET', '/api/v1/plugins/'.$plugin->id->value, headers: $as);
        $missing = $this->callOperation('GET', '/api/v1/plugins/'.$this->ids->next()->value, headers: $as);

        $notTheirs->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $missing->assertStatus(403);
        $this->assertSame($missing->getContent(), $notTheirs->getContent());
    }

    public function test_a_plugin_of_which_the_caller_may_be_shown_no_section_is_refused_naming_the_permission_to_see_its_settings(): void
    {
        $plugin = $this->plugin($this->placePlugin());
        [$personId, $as] = $this->person([Permission::SystemPluginView, Permission::SystemImportRunView]);
        $this->permissions->authorize($personId, $plugin->id);

        $nothing = $this->callOperation('GET', '/api/v1/plugins/'.$plugin->id->value, headers: $as);
        $missing = $this->callOperation('GET', '/api/v1/plugins/'.$this->ids->next()->value, headers: $as);

        $nothing->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', Permission::SystemPluginSettingView->value);
        $missing->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->assertNull($nothing->json('sections'), 'A message transport has no section of the imports, and its settings are not this caller\'s to see.');
    }
}
