<?php

declare(strict_types=1);

namespace Tests\Feature\Integrations;

use App\Contracts\ActorContext;
use App\Contracts\CallerIdentifier;
use App\Contracts\PermissionAnswer;
use App\Contracts\ReauthenticationVerifier;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Enums\CredentialType;
use App\Enums\Integrations\PluginState;
use App\Http\Requests\Hooks\ListIncomingWebhooksRequest;
use App\Http\Requests\Hooks\ReceiveIncomingWebhookRequest;
use App\Http\Requests\PagedListRequest;
use App\Http\Requests\Plugins\ChangePluginSettingsRequest;
use App\Http\Requests\Plugins\ChangePluginStateRequest;
use App\Http\Requests\Plugins\ListPluginsRequest;
use App\Jobs\IncomingWebhooks\WorkIncomingWebhooks;
use App\Services\Integrations\PluginAdministration;
use App\Services\Integrations\PluginFolders;
use App\Services\Integrations\PluginRegistry;
use App\Support\Api\Caller;
use App\Support\Integrations\InstalledPlugin;
use App\Support\PublicId;
use App\Support\PublicIdGenerator;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;
use Tests\ApiTestCase;
use Tests\Support\Api\ScriptedCallerIdentifier;
use Tests\Support\Api\ScriptedReauthentications;
use Tests\Support\FakeActorContext;
use Tests\Support\Integrations\PluginScript;
use Tests\Support\Integrations\TestPluginFolders;

/**
 * The base of the integrations and incoming webhooks tests: callers named by bearer token, the parts' own
 * permission fake, reauthentications given, plugin folders of each test's own beside the tiny plugin of the
 * test support folder, and the script every scripted plugin reads. Plugins are named for each test,
 * since the run's tables keep what every earlier test made.
 */
abstract class IntegrationsTestCase extends ApiTestCase
{
    protected ScriptedCallerIdentifier $callers;

    protected IntegrationsPermissions $permissions;

    protected ScriptedReauthentications $reauthentications;

    protected PublicIdGenerator $ids;

    protected TestPluginFolders $folders;

    protected PluginScript $script;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->callers = new ScriptedCallerIdentifier;
        $this->permissions = new IntegrationsPermissions;
        $this->reauthentications = new ScriptedReauthentications;
        $this->reauthentications->given = true;
        $this->script = new PluginScript;
        $this->folders = new TestPluginFolders;
        $this->app->instance(CallerIdentifier::class, $this->callers);
        $this->app->instance(PermissionAnswer::class, $this->permissions);
        $this->app->instance(ReauthenticationVerifier::class, $this->reauthentications);
        $this->app->instance(PluginScript::class, $this->script);
        $this->ids = $this->app->make(PublicIdGenerator::class);
        $this->readFolders();
    }

    /**
     * Call an operation, as the base class does, and then forget the form request the call bound, which
     * the API layer's input step would otherwise hand to the next call within this one application.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $uri  The path, with any query.
     * @param  ?array<string, mixed>  $body  The JSON body; null sends none.
     * @param  array<string, string>  $headers  Headers to send.
     * @return TestResponse<Response>
     */
    #[\Override]
    protected function callOperation(string $method, string $uri, ?array $body = null, array $headers = []): TestResponse
    {
        $response = parent::callOperation($method, $uri, $body, $headers);
        $this->forgetRequests();

        return $response;
    }

    /**
     * Send an incoming call to a plugin's address as its outside system does: a raw body of any type.
     *
     * @param  PublicId  $pluginId  The plugin.
     * @param  string  $body  The body.
     * @param  array<string, string>  $headers  Its headers.
     * @param  string  $contentType  Its type.
     * @return TestResponse<Response>
     */
    protected function sendCall(PublicId $pluginId, string $body, array $headers = [], string $contentType = 'application/json'): TestResponse
    {
        $server = $this->transformHeadersToServerVars($headers);
        $server['CONTENT_TYPE'] = $contentType;
        $response = $this->call('POST', '/api/v1/plugins/'.$pluginId->value.'/incomingWebhooks', [], [], [], $server, $body);
        $this->assertAnswersAsDeclared($response);
        $this->forgetRequests();

        return $response;
    }

    /**
     * A person signed in with a token of the given scope, holding some permissions.
     *
     * @param  list<Permission>  $permissions  What they hold.
     * @param  TokenScope  $scope  The token's scope.
     * @return array{0: PublicId, 1: array<string, string>} The person, and the header that names them.
     */
    protected function person(array $permissions = [], TokenScope $scope = TokenScope::Everything): array
    {
        $personId = $this->ids->next();
        $credential = CredentialType::Token;
        $this->callers->accept($personId->value, new Caller($credential, $personId, $this->ids->next(), [$scope]));
        foreach ($permissions as $permission) {
            $this->permissions->hold($personId, $permission);
        }

        return [$personId, ['Authorization' => 'Bearer '.$personId->value]];
    }

    /**
     * Place a plugin folder of the test's own and read the folders again.
     *
     * @param  array<string, mixed>  $changes  What differs from the scripted plugin's manifest.
     * @return string The plugin's name.
     */
    protected function placePlugin(array $changes = []): string
    {
        $name = $this->folders->place($changes);
        $this->readFolders();

        return $name;
    }

    /**
     * An installed plugin, by name.
     *
     * @param  string  $name  Its name.
     */
    protected function plugin(string $name): InstalledPlugin
    {
        foreach ($this->app->make(PluginRegistry::class)->installed() as $plugin) {
            if ($plugin->name() === $name) {
                return $plugin;
            }
        }
        $this->fail("No plugin {$name} is installed.");
    }

    /**
     * Give a plugin a state and settings as an admin would, through the services the operations use.
     *
     * @param  string  $name  The plugin's name.
     * @param  PluginState  $state  Its state.
     * @param  array<string, string|int|float|bool|null>  $settings  Its settings.
     */
    protected function enable(string $name, PluginState $state = PluginState::InUse, array $settings = []): InstalledPlugin
    {
        $administration = $this->app->make(PluginAdministration::class);

        return $this->app->make(ActorContext::class)->actingAs(FakeActorContext::person(), fn (): InstalledPlugin => DB::transaction(function () use ($administration, $name, $state, $settings): InstalledPlugin {
            if ($settings !== []) {
                $changed = $administration->changeSettings($this->plugin($name), $settings);
                $this->assertInstanceOf(InstalledPlugin::class, $changed);
            }
            $changed = $administration->changeState($this->plugin($name), $state);
            $this->assertInstanceOf(InstalledPlugin::class, $changed);

            return $changed;
        }));
    }

    /**
     * Work the jobs pushed for a plugin's calls, as a worker would, oldest first, and take them off the
     * queue. Only this plugin's jobs are taken, so another test's are left alone.
     *
     * @param  PublicId  $pluginId  The plugin.
     * @return int How many were worked.
     */
    protected function workCalls(PublicId $pluginId): int
    {
        $worked = 0;
        foreach (DB::table('jobs')->orderBy('id')->get(['id', 'payload']) as $row) {
            $payload = json_decode((string) $row->payload, true);
            $command = is_array($payload) && is_array($payload['data'] ?? null) && is_string($payload['data']['command'] ?? null) ? unserialize($payload['data']['command']) : null;
            if (! $command instanceof WorkIncomingWebhooks || $command->pluginId !== $pluginId->value) {
                continue;
            }
            DB::table('jobs')->where('id', $row->id)->delete();
            $this->app->make(ActorContext::class)->actingAs(FakeActorContext::job('queuedJob:workIncomingWebhooks'), fn (): mixed => $this->app->call([$command, 'handle']));
            $worked++;
        }

        return $worked;
    }

    /**
     * Change a plugin's manifest in its folder, as an update of the server would, and read the folders
     * again.
     *
     * @param  string  $name  The plugin's name.
     * @param  array<string, mixed>  $changes  The fields the update changes.
     */
    protected function updateManifest(string $name, array $changes): void
    {
        $manifest = $this->folders->root.'/'.$name.'/manifest.json';
        $fields = (array) json_decode((string) file_get_contents($manifest), true);
        file_put_contents($manifest, (string) json_encode([...$fields, ...$changes]));
        $this->readFolders();
    }

    /**
     * Read the plugin folders again, the test's own and the test support folder's, with the registry made
     * again, as a process starting does.
     */
    protected function readFolders(): void
    {
        $this->app->instance(PluginFolders::class, new PluginFolders([$this->folders->root, base_path('tests/Support/Integrations/Plugins')], $this->app->make(LoggerInterface::class)));
        $this->app->forgetInstance(PluginRegistry::class);
    }

    /**
     * Forget the form requests a call bound.
     */
    private function forgetRequests(): void
    {
        foreach ([PagedListRequest::class, ListPluginsRequest::class, ChangePluginSettingsRequest::class, ChangePluginStateRequest::class, ListIncomingWebhooksRequest::class, ReceiveIncomingWebhookRequest::class] as $formRequest) {
            $this->app->forgetInstance($formRequest);
        }
    }
}
