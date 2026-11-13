<?php

declare(strict_types=1);

namespace Tests\Feature\Integrations;

use App\Contracts\ActorContext;
use App\Contracts\CallerIdentifier;
use App\Contracts\FreshProofVerifier;
use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Enums\CredentialKind;
use App\Enums\Integrations\ProviderState;
use App\Http\Requests\Hooks\ListIncomingWebhooksRequest;
use App\Http\Requests\Hooks\ReceiveIncomingWebhookRequest;
use App\Http\Requests\PagedListRequest;
use App\Http\Requests\Providers\ChangeProviderSettingsRequest;
use App\Http\Requests\Providers\ChangeProviderStateRequest;
use App\Http\Requests\Providers\ListProvidersRequest;
use App\Jobs\IncomingWebhooks\WorkIncomingWebhooks;
use App\Services\Integrations\ProviderAdministration;
use App\Services\Integrations\ProviderFolders;
use App\Services\Integrations\ProviderRegistry;
use App\Support\Api\Caller;
use App\Support\Integrations\InstalledProvider;
use App\Support\PublicId;
use App\Support\PublicIdGenerator;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;
use Tests\ApiTestCase;
use Tests\Support\Api\ScriptedCallerIdentifier;
use Tests\Support\Api\ScriptedFreshProofs;
use Tests\Support\FakeActorContext;
use Tests\Support\Integrations\ProviderScript;
use Tests\Support\Integrations\TestProviderFolders;

/**
 * The base of the integrations and incoming webhooks tests: callers named by bearer token, the parts' own
 * permission fake, fresh proofs given, provider folders of each test's own beside the tiny provider of the
 * test support folder, and the script every scripted provider reads. Providers are named for each test,
 * since the run's tables keep what every earlier test made.
 */
abstract class IntegrationsTestCase extends ApiTestCase
{
    protected ScriptedCallerIdentifier $callers;

    protected IntegrationsPermissions $permissions;

    protected ScriptedFreshProofs $proofs;

    protected PublicIdGenerator $ids;

    protected TestProviderFolders $folders;

    protected ProviderScript $script;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->callers = new ScriptedCallerIdentifier;
        $this->permissions = new IntegrationsPermissions;
        $this->proofs = new ScriptedFreshProofs;
        $this->proofs->given = true;
        $this->script = new ProviderScript;
        $this->folders = new TestProviderFolders;
        $this->app->instance(CallerIdentifier::class, $this->callers);
        $this->app->instance(PermissionAnswer::class, $this->permissions);
        $this->app->instance(FreshProofVerifier::class, $this->proofs);
        $this->app->instance(ProviderScript::class, $this->script);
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
     * Send an incoming call to a provider's address as its outside system does: a raw body of any type.
     *
     * @param  PublicId  $providerId  The provider.
     * @param  string  $body  The body.
     * @param  array<string, string>  $headers  Its headers.
     * @param  string  $contentType  Its type.
     * @return TestResponse<Response>
     */
    protected function sendCall(PublicId $providerId, string $body, array $headers = [], string $contentType = 'application/json'): TestResponse
    {
        $server = $this->transformHeadersToServerVars($headers);
        $server['CONTENT_TYPE'] = $contentType;
        $response = $this->call('POST', '/api/v1/providers/'.$providerId->value.'/incomingWebhooks', [], [], [], $server, $body);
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
        $credential = $scope === TokenScope::PersonalToken ? CredentialKind::PersonalToken : CredentialKind::Token;
        $this->callers->accept($personId->value, new Caller($credential, $personId, $this->ids->next(), [$scope]));
        foreach ($permissions as $permission) {
            $this->permissions->hold($personId, $permission);
        }

        return [$personId, ['Authorization' => 'Bearer '.$personId->value]];
    }

    /**
     * Place a provider folder of the test's own and read the folders again.
     *
     * @param  array<string, mixed>  $changes  What differs from the scripted provider's manifest.
     * @return string The provider's name.
     */
    protected function placeProvider(array $changes = []): string
    {
        $name = $this->folders->place($changes);
        $this->readFolders();

        return $name;
    }

    /**
     * An installed provider, by name.
     *
     * @param  string  $name  Its name.
     */
    protected function provider(string $name): InstalledProvider
    {
        foreach ($this->app->make(ProviderRegistry::class)->installed() as $provider) {
            if ($provider->name() === $name) {
                return $provider;
            }
        }
        $this->fail("No provider {$name} is installed.");
    }

    /**
     * Give a provider a state and settings as an admin would, through the services the operations use.
     *
     * @param  string  $name  The provider's name.
     * @param  ProviderState  $state  Its state.
     * @param  array<string, string|int|float|bool|null>  $settings  Its settings.
     */
    protected function enable(string $name, ProviderState $state = ProviderState::InUse, array $settings = []): InstalledProvider
    {
        $administration = $this->app->make(ProviderAdministration::class);

        return $this->app->make(ActorContext::class)->actingAs(FakeActorContext::person(), fn (): InstalledProvider => DB::transaction(function () use ($administration, $name, $state, $settings): InstalledProvider {
            if ($settings !== []) {
                $changed = $administration->changeSettings($this->provider($name), $settings);
                $this->assertInstanceOf(InstalledProvider::class, $changed);
            }
            $changed = $administration->changeState($this->provider($name), $state);
            $this->assertInstanceOf(InstalledProvider::class, $changed);

            return $changed;
        }));
    }

    /**
     * Work the jobs pushed for a provider's calls, as a worker would, oldest first, and take them off the
     * queue. Only this provider's jobs are taken, so another test's are left alone.
     *
     * @param  PublicId  $providerId  The provider.
     * @return int How many were worked.
     */
    protected function workCalls(PublicId $providerId): int
    {
        $worked = 0;
        foreach (DB::table('jobs')->orderBy('id')->get(['id', 'payload']) as $row) {
            $payload = json_decode((string) $row->payload, true);
            $command = is_array($payload) && is_array($payload['data'] ?? null) && is_string($payload['data']['command'] ?? null) ? unserialize($payload['data']['command']) : null;
            if (! $command instanceof WorkIncomingWebhooks || $command->providerId !== $providerId->value) {
                continue;
            }
            DB::table('jobs')->where('id', $row->id)->delete();
            $this->app->make(ActorContext::class)->actingAs(FakeActorContext::job('queuedJob:workIncomingWebhooks'), fn (): mixed => $this->app->call([$command, 'handle']));
            $worked++;
        }

        return $worked;
    }

    /**
     * Read the provider folders again: the test's own and the test support folder's.
     */
    private function readFolders(): void
    {
        $this->app->instance(ProviderFolders::class, new ProviderFolders([$this->folders->root, base_path('tests/Support/Integrations/Providers')], $this->app->make(LoggerInterface::class)));
        $this->app->forgetInstance(ProviderRegistry::class);
    }

    /**
     * Forget the form requests a call bound.
     */
    private function forgetRequests(): void
    {
        foreach ([PagedListRequest::class, ListProvidersRequest::class, ChangeProviderSettingsRequest::class, ChangeProviderStateRequest::class, ListIncomingWebhooksRequest::class, ReceiveIncomingWebhookRequest::class] as $formRequest) {
            $this->app->forgetInstance($formRequest);
        }
    }
}
