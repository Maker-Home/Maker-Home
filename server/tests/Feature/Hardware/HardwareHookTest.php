<?php

declare(strict_types=1);

namespace Tests\Feature\Hardware;

use App\Contracts\ActorContext;
use App\Contracts\Hooks\BuildingHttp;
use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\HookName;
use App\Models\Hardware\Hardware;
use App\Models\Hooks\WebhookSubscription;
use App\Services\Hooks\HookFanOut;
use App\Services\Hooks\OutboxHookAnnouncer;
use App\Services\Hooks\WebhookDeliveries;
use App\Services\Hooks\WebhookSender;
use App\Services\Hooks\WebhookSubscriptions;
use App\Support\Hooks\HookSecretOfKey;
use App\Support\Hooks\OutboundResponse;
use App\Support\Hooks\WebhookSignature;
use App\Support\IntegrationKeys\KeyText;
use App\Support\PublicId;
use Database\Fixtures\PersonFixture;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\FakeActorContext;
use Tests\Support\Hardware\DeviceKeys;
use Tests\Support\Hardware\PlainHttpSetting;
use Tests\Support\Hooks\FakeBuildingHttp;

/**
 * A piece of hardware's own subscription, by which the server tells it of a change (docs/design.md HW-7,
 * INT-8, SEC-65): made when its key is made, its secret worked out from the key's text, given the secret of a
 * replaced key and removed with its secret when its key is revoked, none of it announced as
 * `webhookSubscription.changed`; read, changed and removed by its id as one that does not exist, and left out
 * of the list; delivered only the hooks that name its piece, while an admin's subscription that chose the
 * hook gets every piece's; its address placed by the piece's report at the address it called from, cleared
 * by a report with no port and refused outside the building; sent through the call into the building, signed
 * with the key's secret, failed unsent with no address or while the piece is not online, tried twice at
 * most, and never an item of the system faults; shown on the hardware's answer, whose subscription id filters
 * the delivery log to the piece's own deliveries. A legacy reader's report
 * over plain HTTP places its address as any straight connection's (SEC-68).
 */
final class HardwareHookTest extends HardwareTestCase
{
    private FakeBuildingHttp $building;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->building = new FakeBuildingHttp;
        $this->app->when(WebhookSender::class)->needs(BuildingHttp::class)->give(fn (): FakeBuildingHttp => $this->building);
        $this->app->forgetInstance(WebhookSender::class);
    }

    public function test_a_tied_key_makes_its_subscription_a_replace_rekeys_it_and_a_revoke_removes_it_none_announced(): void
    {
        $admin = $this->manager();
        $added = $this->addReader($admin['headers']);
        $piece = $this->stored(Hardware::class)->where('public_id', $added['id'])->sole();
        $made = DeviceKeys::make($this->app, $piece, $this->app->make(PersonFixture::class)->person()->publicId());

        $subscription = $this->subscriptionOf($piece);
        $this->assertSame([HookName::HardwareChanged->value], $subscription->hooks);
        $this->assertNull($subscription->url);
        $subscriptions = $this->app->make(WebhookSubscriptions::class);
        $this->assertSame(HookSecretOfKey::of($made->text), $subscriptions->signingSecret($subscription));
        $this->assertSame([], $this->announced(HookName::WebhookSubscriptionChanged));

        $replaced = $this->callOperationFromRead('POST', '/api/v1/integrationKeys/'.$made->key->public_id.'/replace', headers: $this->admin(self::everyPermissionOf([Area::System, Area::Access]))['headers'])->assertStatus(201);
        $text = KeyText::parse((string) $replaced->json('key'));
        $this->assertNotNull($text);
        $this->assertSame($subscription->id, $this->subscriptionOf($piece)->id, 'The same subscription.');
        $this->assertSame(HookSecretOfKey::of($text), $subscriptions->signingSecret($this->subscriptionOf($piece)), 'The new key\'s secret.');

        $this->callOperationFromRead('DELETE', '/api/v1/integrationKeys/'.$made->key->public_id, headers: $this->admin(self::everyPermissionOf([Area::System, Area::Access]))['headers'])->assertSuccessful();

        $removed = $this->stored(WebhookSubscription::class)->whereKey($subscription->id)->sole();
        $this->assertNotNull($removed->removed_at);
        $this->assertNull($removed->encrypted_signing_secret, 'Its secret is erased.');
        $this->assertSame([], $this->announced(HookName::WebhookSubscriptionChanged));
    }

    public function test_it_is_not_among_the_webhooks_admins_make(): void
    {
        $admin = $this->manager();
        $reader = $this->reader($admin['headers']);
        $id = $this->subscriptionOf($this->pieceOf($reader['id']))->public_id;
        $as = $this->admin(self::everyPermissionOf([Area::System]))['headers'];

        $this->callOperation('GET', '/api/v1/webhookSubscriptions/'.$id, headers: $as)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->callOperation('PATCH', '/api/v1/webhookSubscriptions/'.$id, ['hooks' => ['person.created']], [...$as, 'If-Match' => '"r0"'])->assertStatus(404);
        $this->callOperation('DELETE', '/api/v1/webhookSubscriptions/'.$id, headers: [...$as, 'If-Match' => '"r0"'])->assertStatus(404);
        $listed = $this->callOperation('GET', '/api/v1/webhookSubscriptions?limit=200', headers: $as)->assertStatus(200);
        $this->assertNotContains($id, array_column((array) $listed->json('items'), 'id'));
    }

    public function test_the_delivery_log_filtered_by_the_subscription_the_pieces_read_answers_holds_its_deliveries_alone(): void
    {
        $admin = $this->manager();
        $one = $this->pieceOf($this->reader($admin['headers'])['id']);
        $other = $this->pieceOf($this->reader($admin['headers'])['id']);
        $mine = $this->deliveryTo($one);
        $this->deliveryTo($other);
        $as = $this->admin(self::everyPermissionOf([Area::System, Area::Access]))['headers'];
        $id = (string) $this->callOperation('GET', '/api/v1/hardware/'.$one->public_id, headers: $as)->assertStatus(200)->json('webhookSubscription.id');

        $listed = $this->callOperation('GET', '/api/v1/webhookDeliveries?limit=5&webhookSubscriptionId='.$id, headers: $as)->assertStatus(200);
        $this->assertSame([$mine], array_column((array) $listed->json('items'), 'id'));
        $none = $this->callOperation('GET', '/api/v1/webhookDeliveries?limit=5&webhookSubscriptionId='.str_repeat('x', PublicId::LENGTH), headers: $as)->assertStatus(200);
        $this->assertSame([], $none->json('items'), 'An id that names no subscription answers an empty page.');
    }

    public function test_an_admins_subscription_gets_every_pieces_hook_and_a_pieces_own_only_its_own(): void
    {
        $admin = $this->manager();
        $one = $this->pieceOf($this->reader($admin['headers'])['id']);
        $other = $this->pieceOf($this->reader($admin['headers'])['id']);
        $subscriptions = $this->app->make(WebhookSubscriptions::class);
        $admins = DB::transaction(static fn (): WebhookSubscription => $subscriptions->add('https://hooks.example.test/hardware', [HookName::HardwareChanged])->subscription);

        $listening = array_map(static fn (WebhookSubscription $subscription): int => $subscription->id, $subscriptions->listeningTo(HookName::HardwareChanged, $one->public_id));

        $this->assertContains($admins->id, $listening);
        $this->assertContains($this->subscriptionOf($one)->id, $listening);
        $this->assertNotContains($this->subscriptionOf($other)->id, $listening);
        $this->assertNotContains($this->subscriptionOf($one)->id, array_map(static fn (WebhookSubscription $subscription): int => $subscription->id, $subscriptions->listeningTo(HookName::HardwareChanged)), 'A hook that names no piece reaches none.');
    }

    public function test_the_report_places_the_address_the_call_came_from_clears_it_with_no_port_and_is_refused_outside_the_building(): void
    {
        $admin = $this->manager();
        $reader = $this->reader($admin['headers']);
        $piece = $this->pieceOf($reader['id']);

        $this->report($reader['key'], 8437)->assertStatus(204);
        $this->assertSame('http://['.$this->address.']:8437/hook', $this->subscriptionOf($piece)->url);
        $read = $this->callOperation('GET', '/api/v1/hardware/'.$reader['id'], headers: $admin['headers'])->assertStatus(200);
        $this->assertSame(['id' => $this->subscriptionOf($piece)->public_id, 'url' => 'http://['.$this->address.']:8437/hook', 'lastDeliveredAt' => null], self::withoutTags(array_intersect_key((array) $read->json('webhookSubscription'), ['id' => 1, 'url' => 1, 'lastDeliveredAt' => 1])));

        $this->report($reader['key'], null)->assertStatus(204);
        $this->assertNull($this->subscriptionOf($piece)->url);

        $this->report($reader['key'], 80)->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
        $this->report($reader['key'], 8437)->assertStatus(204);
        $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1']);
        $this->report($reader['key'], 8437)->assertStatus(422)->assertJsonPath('error.code', 'addressRefused');
        $this->assertSame('http://['.$this->address.']:8437/hook', $this->subscriptionOf($piece)->url, 'Refused whole: nothing of it is kept.');
    }

    public function test_a_delivery_is_signed_with_the_keys_secret_and_sent_into_the_building_while_the_piece_is_online(): void
    {
        $admin = $this->manager();
        $reader = $this->reader($admin['headers']);
        $piece = $this->pieceOf($reader['id']);
        $this->report($reader['key'], 8437)->assertStatus(204);

        $delivery = $this->deliveryTo($piece);
        $this->assertNull($this->app->make(WebhookSender::class)->attempt($delivery, 1));

        $this->assertCount(1, $this->building->calls);
        $call = $this->building->calls[0];
        $this->assertSame('http://['.$this->address.']:8437/hook', $call['address']);
        $text = KeyText::parse($reader['key']);
        $this->assertNotNull($text);
        $this->assertTrue(WebhookSignature::verify(HookSecretOfKey::of($text), $call['headers'][WebhookSignature::TIMESTAMP_HEADER], $call['body'], $call['headers'][WebhookSignature::SIGNATURE_HEADER]));
        $this->assertSame('delivered', DB::table('hook_deliveries')->where('public_id', $delivery)->value('state'));
    }

    public function test_a_legacy_readers_report_over_plain_http_places_the_address_it_came_from_and_its_hook_is_delivered_there(): void
    {
        $legacy = $this->legacyReader($this->manager()['headers']);
        $piece = $this->pieceOf($legacy['id']);
        PlainHttpSetting::set(true);
        $this->onPlainListener();

        $this->report($legacy['key'], 8437)->assertStatus(204);

        $this->assertSame('http://['.$this->address.']:8437/hook', $this->subscriptionOf($piece)->url);
        $delivery = $this->deliveryTo($piece);
        $this->assertNull($this->app->make(WebhookSender::class)->attempt($delivery, 1));
        $this->assertSame(['http://['.$this->address.']:8437/hook', 'delivered'], [$this->building->calls[0]['address'] ?? null, DB::table('hook_deliveries')->where('public_id', $delivery)->value('state')]);
    }

    public function test_a_delivery_is_failed_unsent_with_no_address_or_offline_and_tried_twice_at_most_and_is_no_system_fault(): void
    {
        $admin = $this->manager();
        $reader = $this->reader($admin['headers']);
        $piece = $this->pieceOf($reader['id']);
        $sender = $this->app->make(WebhookSender::class);

        $noAddress = $this->deliveryTo($piece);
        $this->assertNull($sender->attempt($noAddress, 1));
        $this->assertSame('failed', DB::table('hook_deliveries')->where('public_id', $noAddress)->value('state'));

        $this->report($reader['key'], 8437)->assertStatus(204);
        $this->building->respond(new OutboundResponse(null, 'noAnswer'), new OutboundResponse(500, null));
        $twice = $this->deliveryTo($piece);
        $next = $sender->attempt($twice, 1);
        $this->assertNotNull($next);
        $this->assertSame(10, $next->getTimestamp() - now()->getTimestamp(), 'Ten seconds later.');
        $this->assertNull($sender->attempt($twice, 2), 'The second try is the last.');
        $this->assertSame('failed', DB::table('hook_deliveries')->where('public_id', $twice)->value('state'));
        $this->assertSame([], $this->app->make(WebhookDeliveries::class)->replayableFailures($twice), 'No item of the system faults.');

        $this->travel(10)->minutes();
        $offline = $this->deliveryTo($piece);
        $calls = count($this->building->calls);
        $this->assertNull($sender->attempt($offline, 1));
        $this->assertSame($calls, count($this->building->calls), 'Not sent to a piece that is not online.');
        $this->assertSame('failed', DB::table('hook_deliveries')->where('public_id', $offline)->value('state'));
    }

    /**
     * A piece by its id.
     *
     * @param  string  $id  The piece's id.
     */
    private function pieceOf(string $id): Hardware
    {
        return $this->stored(Hardware::class)->where('public_id', $id)->sole();
    }

    /**
     * The subscription a piece holds now.
     *
     * @param  Hardware  $piece  The piece.
     */
    private function subscriptionOf(Hardware $piece): WebhookSubscription
    {
        return $this->stored(WebhookSubscription::class)->where('hardware_id', $piece->id)->whereNull('removed_at')->sole();
    }

    /**
     * Report a piece's health with its own key, with a port or none.
     *
     * @param  string  $key  The piece's key.
     * @param  ?int  $port  The port.
     * @return TestResponse<Response>
     */
    private function report(string $key, ?int $port): TestResponse
    {
        return $this->callOperation('PUT', '/api/v1/hardware/current/health', ['version' => '1.0.0', 'faults' => [], 'hookPort' => $port], $this->withKey($key));
    }

    /**
     * Announce `hardware.changed` for a piece through the real outbox and fan it out: the id of the delivery to
     * the piece's own subscription.
     *
     * @param  Hardware  $piece  The piece.
     */
    private function deliveryTo(Hardware $piece): string
    {
        $requestId = $this->ids->next()->value;
        $this->app->make(ActorContext::class)->actingAs(FakeActorContext::person($this->ids->next()->value, $requestId), fn (): bool => DB::transaction(function () use ($piece): bool {
            $this->app->make(OutboxHookAnnouncer::class)->announce(HookName::HardwareChanged, ['hardwareId' => $piece->public_id], ['name']);

            return true;
        }));
        $hookId = (string) DB::table('hook_outbox')->where('request_id', $requestId)->value('public_id');
        $this->app->make(HookFanOut::class)->fanOut($hookId);

        return (string) DB::table('hook_deliveries')->where('webhook_subscription_id', $this->subscriptionOf($piece)->id)->orderByDesc('id')->value('public_id');
    }
}
