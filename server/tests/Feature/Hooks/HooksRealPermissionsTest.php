<?php

declare(strict_types=1);

namespace Tests\Feature\Hooks;

use App\Contracts\ActorContext;
use App\Contracts\HookAnnouncer;
use App\Contracts\Hooks\HostResolver;
use App\Contracts\Hooks\OutboundHttp;
use App\Contracts\ReauthenticationVerifier;
use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Http\Requests\Hooks\AddWebhookSubscriptionRequest;
use App\Http\Requests\Hooks\ChangeWebhookSubscriptionRequest;
use App\Http\Requests\Hooks\ListWebhookDeliveriesRequest;
use App\Http\Requests\Hooks\ListWebhookSubscriptionsRequest;
use App\Http\Requests\IntegrationKeys\MakeIntegrationKeyRequest;
use App\Http\Requests\PagedListRequest;
use App\Models\Permissions\RoleGrant;
use App\Services\Hooks\HookFanOut;
use App\Services\Hooks\WebhookSender;
use App\Services\Permissions\RoleGrantService;
use App\Services\Permissions\RoleService;
use App\Services\SignIn\SigningKeys;
use App\Support\ActedBy;
use App\Support\Hooks\HookQueue;
use App\Support\Permissions\GivenPermissions;
use App\Support\Permissions\RoleDefinition;
use App\Support\PublicIdGenerator;
use Database\Fixtures\CallerFixture;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Once;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\ApiTestCase;
use Tests\Support\Api\ScriptedReauthentications;
use Tests\Support\FakeActorContext;
use Tests\Support\Hooks\FakeOutboundHttp;
use Tests\Support\Hooks\FixedHostResolver;

/**
 * The hooks part's operations on the real permission function (docs/design.md PRM-11, INT-8): callers
 * signed in through the sign-in part's fixture, each given a real role through the permissions part's
 * services, and integration keys made through their own operation. Only reauthentications are given by the
 * test, the call out is faked and host names resolve as the test says.
 */
final class HooksRealPermissionsTest extends ApiTestCase
{
    private CallerFixture $callers;

    private PublicIdGenerator $ids;

    private FakeOutboundHttp $calls;

    private string $queue;

    private string $listener;

    /** How many addresses this run has handed out. */
    private static int $addresses = 0;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $keys = $this->app->make(SigningKeys::class);
        if (! $keys->exist()) {
            $keys->make();
        }
        $reauthentications = new ScriptedReauthentications;
        $reauthentications->given = true;
        $this->app->instance(ReauthenticationVerifier::class, $reauthentications);
        $this->app->instance(HostResolver::class, new FixedHostResolver(['listener.example.org' => ['93.184.215.14']]));
        $this->calls = new FakeOutboundHttp;
        $this->app->instance(OutboundHttp::class, $this->calls);
        $this->ids = $this->app->make(PublicIdGenerator::class);
        $this->queue = 'test-'.$this->ids->next()->value;
        $this->app->instance(HookQueue::class, new HookQueue($this->queue, $this->queue.'-deliveries'));
        $this->app->forgetInstance(HookAnnouncer::class);
        $this->app->make(ActorContext::class)->actAs(FakeActorContext::person());
        $this->callers = $this->app->make(CallerFixture::class);
        $this->listener = 'https://listener.example.org/hooks/'.$this->ids->next()->value;
        $this->withServerVariables(['REMOTE_ADDR' => '2001:db8:11:'.dechex(++self::$addresses).'::1']);
    }

    /**
     * Call an operation, each call as a request of its own: Passport keeps what it found for the rest of
     * a request, and the input step would hand the next call the form request it bound.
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
        Once::flush();
        $response = parent::callOperation($method, $uri, $body, $headers);
        foreach ([PagedListRequest::class, ListWebhookSubscriptionsRequest::class, AddWebhookSubscriptionRequest::class, ChangeWebhookSubscriptionRequest::class, ListWebhookDeliveriesRequest::class, MakeIntegrationKeyRequest::class] as $formRequest) {
            $this->app->forgetInstance($formRequest);
        }

        return $response;
    }

    public function test_a_role_reaches_the_subscription_operations_its_permissions_give_and_no_further(): void
    {
        $manager = $this->withRole(self::systemPermissions());
        $viewer = $this->withRole([Permission::SystemWebhookSubscriptionView, Permission::SystemWebhookDeliveryView]);
        $nobody = $this->callers->signedIn()['headers'];

        $added = $this->callOperation('POST', '/api/v1/webhookSubscriptions', ['address' => $this->listener, 'hooks' => ['role.granted'], 'carriesPersonalData' => false], $manager);
        $added->assertStatus(201);
        $id = (string) $added->json('webhookSubscription.id');

        $this->assertContains($id, array_column((array) $this->callOperation('GET', '/api/v1/webhookSubscriptions?limit=200', headers: $viewer)->assertStatus(200)->json('items'), 'id'));
        $this->callOperation('GET', '/api/v1/webhookSubscriptions/'.$id, headers: $viewer)->assertStatus(200)->assertJsonPath('address', $this->listener);
        $this->callOperationFromRead('PATCH', '/api/v1/webhookSubscriptions/'.$id, ['hooks' => ['role.ended']], $viewer)->assertStatus(403);
        $this->callOperation('POST', '/api/v1/webhookSubscriptions', ['address' => $this->listener, 'hooks' => ['role.granted'], 'carriesPersonalData' => false], $viewer)->assertStatus(403);
        $this->callOperation('GET', '/api/v1/webhookSubscriptions', headers: $nobody)->assertStatus(403);
        $this->callOperation('POST', '/api/v1/webhookSubscriptions', ['address' => $this->listener, 'hooks' => ['role.granted'], 'carriesPersonalData' => true], $manager)
            ->assertStatus(422)->assertJsonPath('error.code', 'exportPermissionNeeded');
        $this->callOperationFromRead('PATCH', '/api/v1/webhookSubscriptions/'.$id, ['hooks' => ['role.ended']], $manager)->assertStatus(200)->assertJsonPath('webhookSubscription.hooks', ['role.ended']);
        $this->callOperationFromRead('DELETE', '/api/v1/webhookSubscriptions/'.$id, headers: $viewer)->assertStatus(403);
        $this->callOperationFromRead('DELETE', '/api/v1/webhookSubscriptions/'.$id, headers: $manager)->assertStatus(204);
    }

    public function test_a_delivery_replayed_twice_with_the_same_idempotency_key_is_queued_once(): void
    {
        $manager = $this->withRole(self::systemPermissions());
        $id = (string) $this->callOperation('POST', '/api/v1/webhookSubscriptions', ['address' => $this->listener, 'hooks' => ['role.ended'], 'carriesPersonalData' => false], $manager)->assertStatus(201)->json('webhookSubscription.id');
        $personId = $this->ids->next()->value;
        $this->app->make(ActorContext::class)->actingAs(FakeActorContext::person(), fn (): bool => DB::transaction(function () use ($personId): bool {
            $this->app->make(HookAnnouncer::class)->announce(HookName::RoleEnded, ['personId' => $personId]);

            return true;
        }));
        $this->app->make(HookFanOut::class)->fanOut((string) DB::table('hook_outbox')->whereJsonContains('ids->personId', $personId)->value('public_id'));
        $deliveryId = (string) DB::table('hook_deliveries')->whereIn('webhook_subscription_id', DB::table('webhook_subscriptions')->select('id')->where('public_id', $id))->value('public_id');
        $this->app->make(WebhookSender::class)->attempt($deliveryId, 1);
        $headers = [...$manager, 'Idempotency-Key' => 'replayWebhookDelivery-'.$deliveryId];
        $queued = DB::table('jobs')->count();

        $first = $this->callOperation('POST', '/api/v1/webhookDeliveries/'.$deliveryId.'/replay', headers: $headers)->assertStatus(202);
        $again = $this->callOperation('POST', '/api/v1/webhookDeliveries/'.$deliveryId.'/replay', headers: $headers)->assertStatus(202);

        $this->assertSame($first->json(), $again->json());
        $this->assertSame($queued + 1, DB::table('jobs')->count(), 'One sending queued, however often the same press is sent.');
    }

    public function test_a_role_reaches_the_delivery_operations_and_a_key_may_replay_a_delivery_and_never_manage_a_subscription(): void
    {
        $manager = $this->withRole(self::systemPermissions());
        $viewer = $this->withRole([Permission::SystemWebhookSubscriptionView, Permission::SystemWebhookDeliveryView]);
        $id = (string) $this->callOperation('POST', '/api/v1/webhookSubscriptions', ['address' => $this->listener, 'hooks' => ['role.ended'], 'carriesPersonalData' => false], $manager)->assertStatus(201)->json('webhookSubscription.id');
        $personId = $this->ids->next()->value;
        $this->app->make(ActorContext::class)->actingAs(FakeActorContext::person(), fn (): bool => DB::transaction(function () use ($personId): bool {
            $this->app->make(HookAnnouncer::class)->announce(HookName::RoleEnded, ['personId' => $personId]);

            return true;
        }));
        // What the two workers do with the hook's jobs, run here so the callers' requests stay as they are.
        $this->app->make(HookFanOut::class)->fanOut((string) DB::table('hook_outbox')->whereJsonContains('ids->personId', $personId)->value('public_id'));
        $deliveryId = (string) DB::table('hook_deliveries')->whereIn('webhook_subscription_id', DB::table('webhook_subscriptions')->select('id')->where('public_id', $id))->value('public_id');
        $this->app->make(WebhookSender::class)->attempt($deliveryId, 1);
        $this->assertCount(1, $this->calls->callsTo($this->listener));

        $this->callOperation('GET', '/api/v1/webhookDeliveries?webhookSubscriptionId='.$id, headers: $viewer)->assertStatus(200)->assertJsonPath('items.0.id', $deliveryId);
        $this->callOperation('GET', '/api/v1/webhookDeliveries/'.$deliveryId, headers: $viewer)->assertStatus(200)->assertJsonPath('state', 'delivered');
        $this->callOperation('POST', '/api/v1/webhookDeliveries/'.$deliveryId.'/replay', headers: $viewer)->assertStatus(403);
        $this->callOperation('POST', '/api/v1/webhookDeliveries/'.$deliveryId.'/replay', headers: $manager)->assertStatus(202)->assertJsonPath('state', 'waiting');

        // The delivery log reads personal data, so a key to it comes from a holder of the export permission, with an end (PRM-12).
        $replayKey = $this->makeKey($this->withRole([...self::systemPermissions(), Permission::ReportsReportRunExportPersonalData]), ['system.webhookDelivery.replay']);
        $viewKey = $this->makeKey($manager, ['system.webhookSubscription.view']);
        $this->app->make(WebhookSender::class)->attempt($deliveryId, 1);
        $this->callOperation('POST', '/api/v1/webhookDeliveries/'.$deliveryId.'/replay', headers: $replayKey)->assertStatus(202);
        $this->callOperation('POST', '/api/v1/webhookSubscriptions', ['address' => $this->listener, 'hooks' => ['role.ended'], 'carriesPersonalData' => false], $viewKey)->assertStatus(403);
        $this->callOperationFromRead('DELETE', '/api/v1/webhookSubscriptions/'.$id, headers: $viewKey)->assertStatus(403);
        $this->callOperationFromRead('DELETE', '/api/v1/webhookSubscriptions/'.$id, headers: $replayKey)->assertStatus(403);
        $this->assertNull(DB::table('webhook_subscriptions')->where('public_id', $id)->value('removed_at'), 'A key never manages a subscription.');
    }

    /**
     * A person signed in with a token and a second factor just given, holding a role of this test's own with
     * exactly the permissions given.
     *
     * @param  list<Permission>  $permissions  The role's permissions.
     * @return array<string, string> The header that names them.
     */
    private function withRole(array $permissions): array
    {
        $signedIn = $this->callers->admin();
        $role = $this->app->make(RoleService::class)->create(new RoleDefinition('Role '.$this->ids->next()->value, $permissions));
        $this->assertInstanceOf(RoleGrant::class, $this->app->make(RoleGrantService::class)->give($signedIn['person'], $role, null, ActedBy::system()));

        return $signedIn['headers'];
    }

    /**
     * An integration key made through its operation, holding the permissions given.
     *
     * @param  array<string, string>  $as  Who makes it.
     * @param  list<string>  $permissions  What it holds.
     * @return array<string, string> The header that presents it.
     */
    private function makeKey(array $as, array $permissions): array
    {
        $response = $this->callOperation('POST', '/api/v1/integrationKeys', ['name' => 'Key '.$this->ids->next()->value, 'permissions' => $permissions, 'expiresAt' => now()->addDays(30)->utc()->format('Y-m-d\TH:i:s\Z')], $as);
        $this->assertSame(201, $response->getStatusCode(), (string) $response->getContent());

        return ['MH-Integration-Key' => (string) $response->json('key')];
    }

    /**
     * Every permission of the system area a role may be given.
     *
     * @return list<Permission>
     */
    private static function systemPermissions(): array
    {
        return array_values(array_filter(GivenPermissions::givenByAnyRole(), static fn (Permission $permission): bool => $permission->area() === Area::System && ! in_array($permission, [Permission::SystemGlobalAdmin, Permission::SystemCallerAddressState, Permission::SystemSignInPass], true)));
    }
}
