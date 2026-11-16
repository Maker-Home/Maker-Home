<?php

declare(strict_types=1);

namespace Tests\Feature\Hooks;

use App\Contracts\Hooks\OutboundHttp;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Support\Hooks\OutboundAnswer;
use App\Support\PublicId;
use Illuminate\Support\Facades\DB;
use Tests\Support\Hooks\FakeOutboundHttp;

/**
 * The operations listWebhookDeliveries, readWebhookDelivery and replayWebhookDelivery (docs/design.md
 * INT-8, ADM-5, SEC-10): the delivery log, filtered by subscription, state and hook, without what was sent
 * in a list and with it where one is read, behind a recent reauthentication; and replay.
 */
final class WebhookDeliveryLogTest extends HooksTestCase
{
    private FakeOutboundHttp $calls;

    private PublicId $adminId;

    /** @var array<string, string> */
    private array $admin;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->calls = new FakeOutboundHttp;
        $this->app->instance(OutboundHttp::class, $this->calls);
        [$this->adminId, $this->admin] = $this->person([Permission::SystemWebhookSubscriptionManage, Permission::SystemWebhookDeliveryView, Permission::SystemWebhookDeliveryReplay]);
    }

    public function test_the_log_is_filtered_by_subscription_state_and_hook_newest_first_without_bodies(): void
    {
        [$one] = $this->subscribe($this->adminId, $this->admin, [HookName::MessageBounced, HookName::MessageComplained]);
        [$two] = $this->subscribe($this->adminId, $this->admin, [HookName::MessageBounced], address: $this->otherListener);
        $this->calls->answer($this->otherListener, new OutboundAnswer(500));
        $bounced = $this->announce(HookName::MessageBounced, ['messageId' => $this->ids->next()->value]);
        $this->workAll();
        $complained = $this->announce(HookName::MessageComplained, ['messageId' => $this->ids->next()->value]);
        $this->workAll();

        $ofOne = $this->callOperation('GET', '/api/v1/webhookDeliveries?webhookSubscriptionId='.$one, headers: $this->admin)->assertStatus(200);
        $this->assertSame([[$complained, 'message.complained'], [$bounced, 'message.bounced']], array_map(static fn (array $item): array => [$item['hookId'], $item['hookName']], (array) $ofOne->json('items')));
        foreach ((array) $ofOne->json('items') as $item) {
            $this->assertArrayNotHasKey('body', $item, 'A list carries no body.');
            $this->assertSame($one, $item['webhookSubscriptionId']);
        }
        $waiting = $this->callOperation('GET', '/api/v1/webhookDeliveries?state=waiting&webhookSubscriptionId='.$two, headers: $this->admin)->assertStatus(200);
        $this->assertSame([[$bounced, 'waiting', 1, 500]], array_map(static fn (array $item): array => [$item['hookId'], $item['state'], $item['attempts'], $item['lastStatus']], (array) $waiting->json('items')));
        $this->assertNotNull($waiting->json('items.0.nextAttemptAt'));
        $byHook = $this->callOperation('GET', '/api/v1/webhookDeliveries?hookName=message.complained&webhookSubscriptionId='.$one, headers: $this->admin)->assertStatus(200);
        $this->assertSame([$complained], array_column((array) $byHook->json('items'), 'hookId'));
    }

    public function test_one_delivery_is_read_with_what_was_sent(): void
    {
        [$subscriptionId] = $this->subscribe($this->adminId, $this->admin, [HookName::IntegrationKeyRevoked]);
        $keyId = $this->ids->next()->value;
        $hookId = $this->announce(HookName::IntegrationKeyRevoked, ['integrationKeyId' => $keyId]);
        $this->workAll();
        $deliveryId = $this->deliveryOf($subscriptionId);

        $response = $this->callOperation('GET', '/api/v1/webhookDeliveries/'.$deliveryId, headers: $this->admin);

        $response->assertStatus(200)->assertJsonPath('state', 'delivered')->assertJsonPath('lastStatus', 204)->assertJsonPath('body.id', $hookId)->assertJsonPath('body.ids', ['integrationKeyId' => $keyId]);
        $this->assertSame(json_decode($this->calls->callsTo($this->listener)[0]['body'], true), $response->json('body'), 'What was sent, as it was sent.');
        $this->assertSame('no-store', $response->headers->get('Cache-Control'));
    }

    public function test_a_waiting_delivery_replayed_is_not_sent_twice(): void
    {
        [$subscriptionId] = $this->subscribe($this->adminId, $this->admin, [HookName::SecondFactorRemoved]);
        $this->calls->answer($this->listener, new OutboundAnswer(500));
        $this->announce(HookName::SecondFactorRemoved, ['personId' => $this->ids->next()->value]);
        $this->workAll();
        $deliveryId = $this->deliveryOf($subscriptionId);

        $this->callOperation('POST', '/api/v1/webhookDeliveries/'.$deliveryId.'/replays', headers: $this->admin)->assertStatus(202)->assertJsonPath('state', 'waiting');

        $this->assertSame(1, DB::table('jobs')->where('queue', $this->deliveryQueue)->where('payload', 'like', '%'.$deliveryId.'%')->count(), 'Its own retry is the one job.');
    }

    public function test_a_delivery_the_caller_does_not_reach_is_not_found(): void
    {
        [$subscriptionId] = $this->subscribe($this->adminId, $this->admin, [HookName::SecondFactorSetUp]);
        $this->announce(HookName::SecondFactorSetUp, ['personId' => $this->ids->next()->value]);
        $this->workAll();
        $deliveryId = $this->deliveryOf($subscriptionId, reach: false);
        [, $as] = $this->person([Permission::SystemWebhookDeliveryView, Permission::SystemWebhookDeliveryReplay]);
        $missing = $this->ids->next()->value;

        foreach ([['GET', ''], ['POST', '/replays']] as [$method, $tail]) {
            $notTheirs = $this->callOperation($method, '/api/v1/webhookDeliveries/'.$deliveryId.$tail, headers: $as)->assertStatus(404);
            $none = $this->callOperation($method, '/api/v1/webhookDeliveries/'.$missing.$tail, headers: $as)->assertStatus(404);
            $this->assertSame($none->getContent(), $notTheirs->getContent());
        }
        $this->assertSame(1, (int) DB::table('hook_deliveries')->where('public_id', $deliveryId)->value('attempts'), 'Nothing was replayed.');
    }

    public function test_an_undeclared_input_field_is_refused(): void
    {
        [$subscriptionId] = $this->subscribe($this->adminId, $this->admin, [HookName::SecondFactorSetUp]);
        $this->announce(HookName::SecondFactorSetUp, ['personId' => $this->ids->next()->value]);
        $this->workAll();
        $deliveryId = $this->deliveryOf($subscriptionId);

        $this->callOperation('GET', '/api/v1/webhookDeliveries?address=x', headers: $this->admin)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['address']]]);
        $this->callOperation('GET', '/api/v1/webhookDeliveries?state=lost', headers: $this->admin)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['state']]]);
        $this->callOperation('GET', '/api/v1/webhookDeliveries/'.$deliveryId.'?raw=1', headers: $this->admin)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['raw']]]);
        $this->callOperation('POST', '/api/v1/webhookDeliveries/'.$deliveryId.'/replays', ['address' => $this->otherListener], $this->admin)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['address']]]);
    }

    public function test_the_operations_refuse_what_their_declarations_refuse(): void
    {
        [$subscriptionId] = $this->subscribe($this->adminId, $this->admin, [HookName::SecondFactorSetUp]);
        $this->announce(HookName::SecondFactorSetUp, ['personId' => $this->ids->next()->value]);
        $this->workAll();
        $deliveryId = $this->deliveryOf($subscriptionId);
        [$plainId, $plain] = $this->person();
        $this->permissions->reach($plainId, $deliveryId);
        [$personalId, $personal] = $this->person([Permission::SystemWebhookDeliveryView, Permission::SystemWebhookDeliveryReplay], TokenScope::PersonalToken);
        $this->permissions->reach($personalId, $deliveryId);

        foreach ([['GET', '/api/v1/webhookDeliveries'], ['GET', '/api/v1/webhookDeliveries/'.$deliveryId], ['POST', '/api/v1/webhookDeliveries/'.$deliveryId.'/replays']] as [$method, $uri]) {
            $this->callOperation($method, $uri)->assertStatus(401);
            $this->callOperation($method, $uri, headers: $plain)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
            $this->callOperation($method, $uri, headers: $personal)->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');
        }
        $this->reauthentications->given = false;
        $this->callOperation('GET', '/api/v1/webhookDeliveries', headers: $this->admin)->assertStatus(403)->assertJsonPath('error.code', 'reauthenticationNeeded');
        $this->callOperation('GET', '/api/v1/webhookDeliveries/'.$deliveryId, headers: $this->admin)->assertStatus(403)->assertJsonPath('error.code', 'reauthenticationNeeded');
        $this->callOperation('POST', '/api/v1/webhookDeliveries/'.$deliveryId.'/replays', headers: $this->admin)->assertStatus(202);
    }

    /**
     * The one delivery on a subscription, which the admin then reaches unless told not to.
     *
     * @param  string  $subscriptionId  The subscription's public id.
     * @param  bool  $reach  Whether the admin reaches it.
     */
    private function deliveryOf(string $subscriptionId, bool $reach = true): string
    {
        $deliveryId = (string) DB::table('hook_deliveries')->whereIn('webhook_subscription_id', DB::table('webhook_subscriptions')->select('id')->where('public_id', $subscriptionId))->value('public_id');
        if ($reach) {
            $this->permissions->reach($this->adminId, $deliveryId);
        }

        return $deliveryId;
    }
}
