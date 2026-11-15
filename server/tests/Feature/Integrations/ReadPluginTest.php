<?php

declare(strict_types=1);

namespace Tests\Feature\Integrations;

use App\Enums\Catalogue\Permission;
use App\Enums\Integrations\Capability;
use App\Enums\Integrations\PluginState;
use App\Services\Integrations\PluginLog;
use App\Services\Integrations\PluginRegistry;
use App\Support\Integrations\InstalledPlugin;
use Psr\Log\LoggerInterface;
use Tests\Support\MemoryLogger;

/**
 * The operation readPlugin (docs/design.md INT-2, INT-4, INT-6, INT-12, SEC-10, SEC-25): one plugin,
 * whether it fits and why not, its settings and whether each is set, never a secret; a plugin the
 * caller cannot reach is answered as one that does not exist.
 */
final class ReadPluginTest extends IntegrationsTestCase
{
    public function test_a_plugin_is_read_with_its_settings_and_no_secret(): void
    {
        $name = $this->placePlugin();
        $plugin = $this->enable($name, PluginState::HistoryOnly, ['signingSecret' => 'read-secret-value', 'retries' => 3]);
        [$adminId, $as] = $this->person([Permission::SystemPluginView]);
        $this->permissions->reach($adminId, $plugin->id);

        $response = $this->callOperation('GET', '/api/v1/plugins/'.$plugin->id->value, headers: $as);

        // A setting with no value still says its type, so a screen can give a number or a yes or no its first value.
        $response->assertStatus(200)->assertJsonPath('name', $name)->assertJsonPath('state', 'historyOnly')
            ->assertJsonPath('fits', true)->assertJsonPath('unfitReason', null)
            ->assertJsonPath('settings.0.isSet', true)->assertJsonPath('settings.0.value', null)->assertJsonPath('settings.3.value', 3)
            ->assertJsonPath('settings.3.type', 'integer')->assertJsonPath('settings.3.description', 'How often it tries.')
            ->assertJsonPath('settings.2.type', 'address');
        $this->assertSame('no-store', $response->headers->get('Cache-Control'));
        $this->assertStringNotContainsString('read-secret-value', (string) $response->getContent());
    }

    public function test_a_plugin_in_use_whose_folder_changed_reads_that_it_does_not_fit_and_why_and_the_log_says_so_at_error(): void
    {
        $plugin = $this->enable($this->placePlugin());
        $manifest = $this->folders->root.'/'.$plugin->name().'/manifest.json';
        file_put_contents($manifest, str_replace('"1.0.0"', '"2.0.0"', (string) file_get_contents($manifest)));
        $this->placePlugin();
        [$adminId, $as] = $this->person([Permission::SystemPluginView]);
        $this->permissions->reach($adminId, $plugin->id);
        $log = new MemoryLogger;
        $this->app->instance(LoggerInterface::class, $log);
        $this->app->forgetInstance(PluginLog::class);
        $this->app->forgetInstance(PluginRegistry::class);

        $response = $this->callOperation('GET', '/api/v1/plugins/'.$plugin->id->value, headers: $as);
        $registry = $this->app->make(PluginRegistry::class);
        $handed = $registry->ofCapability(Capability::MessageTransportInterface);

        $response->assertStatus(200)->assertJsonPath('state', 'inUse')->assertJsonPath('fits', false);
        $this->assertStringContainsString('version 1.0.0 before, 2.0.0 now', (string) $response->json('unfitReason'));
        $this->assertNotContains($plugin->name(), array_map(static fn (InstalledPlugin $one): string => $one->name(), $handed));
        $errors = array_values(array_filter($log->entries(), static fn (array $entry): bool => $entry['level'] === 'error' && ($entry['context']['plugin'] ?? null) === $plugin->name()));
        $this->assertNotSame([], $errors, 'A plugin in use that is handed to nothing is a fault somebody should look at.');
        $this->assertStringContainsString('version 1.0.0 before, 2.0.0 now', (string) $errors[0]['context']['reason']);
    }

    public function test_a_plugin_the_caller_cannot_reach_is_answered_as_one_that_does_not_exist(): void
    {
        $plugin = $this->plugin($this->placePlugin());
        [, $as] = $this->person([Permission::SystemPluginView]);

        $notTheirs = $this->callOperation('GET', '/api/v1/plugins/'.$plugin->id->value, headers: $as);
        $missing = $this->callOperation('GET', '/api/v1/plugins/'.$this->ids->next()->value, headers: $as);

        $notTheirs->assertStatus(404);
        $missing->assertStatus(404);
        $this->assertSame($missing->getContent(), $notTheirs->getContent());
    }

    public function test_an_undeclared_input_field_is_refused(): void
    {
        $plugin = $this->plugin($this->placePlugin());
        [$adminId, $as] = $this->person([Permission::SystemPluginView]);
        $this->permissions->reach($adminId, $plugin->id);

        $this->callOperation('GET', '/api/v1/plugins/'.$plugin->id->value.'?full=1', headers: $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['full']]]);
    }
}
