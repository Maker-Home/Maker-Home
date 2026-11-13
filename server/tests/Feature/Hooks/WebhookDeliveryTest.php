<?php

declare(strict_types=1);

namespace Tests\Feature\Hooks;

use App\Contracts\ActorContext;
use App\Contracts\Hooks\OutboundHttp;
use App\Contracts\People\PersonRecords;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Services\JobQueue\QueuePayloads;
use App\Support\Hooks\OutboundAnswer;
use App\Support\Hooks\WebhookSignature;
use App\Support\People\DetailsChange;
use App\Support\People\EmergencyContact;
use App\Support\PublicId;
use Database\Fixtures\PersonFixture;
use Illuminate\Support\Facades\DB;
use Tests\Support\FakeActorContext;
use Tests\Support\Hooks\FakeOutboundHttp;

/**
 * Deliveries to outgoing webhooks (docs/design.md INT-8, SEC-65): each one signed over the time and the
 * body with its subscription's secret, carrying ids and no personal values unless the subscription is
 * marked so, tried with growing delays and then failed, a state a person sees and can replay.
 */
final class WebhookDeliveryTest extends HooksTestCase
{
    private FakeOutboundHttp $calls;

    /** @var array<string, string> */
    private array $admin;

    private PublicId $adminId;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->calls = new FakeOutboundHttp;
        $this->app->instance(OutboundHttp::class, $this->calls);
        [$this->adminId, $this->admin] = $this->person([Permission::SystemWebhookSubscriptionManage, Permission::SystemWebhookDeliveryView, Permission::SystemWebhookDeliveryReplay]);
    }

    public function test_a_delivery_is_signed_over_the_time_and_the_body_and_verifies_with_its_secret_and_no_other(): void
    {
        [, $secret] = $this->subscribe($this->adminId, $this->admin, [HookName::PersonCreated]);
        [, $otherSecret] = $this->subscribe($this->adminId, $this->admin, [HookName::MembershipLapsed], address: $this->otherListener);
        $personId = $this->ids->next()->value;

        $hookId = $this->announce(HookName::PersonCreated, ['personId' => $personId]);
        $this->workAll();

        $this->assertCount(1, $this->calls->callsTo($this->listener), 'Only the subscription that chose the hook is called.');
        $call = $this->calls->callsTo($this->listener)[0];
        $this->assertSame($this->listener, $call['address']);
        $timestamp = $call['headers'][WebhookSignature::TIMESTAMP_HEADER];
        $signature = $call['headers'][WebhookSignature::SIGNATURE_HEADER];
        $this->assertSame(now()->utc()->format('Y-m-d\TH:i:s\Z'), $timestamp);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $signature);
        $this->assertSame(hash_hmac('sha256', $timestamp.'.'.$call['body'], $secret), $signature, 'HMAC-SHA-256 of the time, a full stop and the body.');
        $this->assertTrue(WebhookSignature::verify($secret, $timestamp, $call['body'], $signature));
        $this->assertFalse(WebhookSignature::verify($otherSecret, $timestamp, $call['body'], $signature), 'Another secret does not verify it.');
        $this->assertFalse(WebhookSignature::verify($secret, $timestamp, $call['body'].' ', $signature), 'A changed body does not verify.');
        $this->assertFalse(WebhookSignature::verify($secret, now()->addMinute()->utc()->format('Y-m-d\TH:i:s\Z'), $call['body'], $signature), 'Another time does not verify.');
        $body = json_decode($call['body'], true);
        $this->assertIsArray($body);
        $this->assertSame(['id', 'name', 'version', 'happenedAt', 'ids', 'changedFields', 'facts'], array_keys($body));
        $this->assertSame([$hookId, 'person.created', 1, ['personId' => $personId], [], null], [$body['id'], $body['name'], $body['version'], $body['ids'], $body['changedFields'], $body['facts']]);
        $delivery = DB::table('hook_deliveries')->where('body', $call['body'])->first();
        $this->assertNotNull($delivery);
        $this->assertSame(['delivered', 1, 204], [$delivery->state, (int) $delivery->attempts, (int) $delivery->last_status]);
        $this->assertSame([], $this->calls->callsTo($this->otherListener));
    }

    public function test_a_change_of_a_person_is_delivered_naming_the_fields_that_changed(): void
    {
        $this->subscribe($this->adminId, $this->admin, [HookName::PersonUpdated]);
        $acting = FakeActorContext::person($this->adminId->value, $this->ids->next()->value);
        $this->app->make(ActorContext::class)->actingAs($acting, function (): bool {
            $people = $this->app->make(PersonRecords::class);
            $person = $this->app->make(PersonFixture::class)->person();
            $people->changeDetails($person, new DetailsChange(changesPhone: true, phone: '+1 555 010 4000', changesEmergencyContact: true, emergencyContact: new EmergencyContact('Contact Name', '+1 555 010 3000', 'Sibling')));
            $people->correctName($person, 'Corrected Name');

            return true;
        });
        $this->workAll();

        $changed = array_map(static fn (array $call): mixed => (json_decode($call['body'], true) ?? [])['changedFields'] ?? null, $this->calls->callsTo($this->listener));
        $this->assertSame([['phone', 'emergencyContact'], ['name']], $changed);
    }

    public function test_a_subscription_marked_as_carrying_personal_data_is_sent_the_facts_and_another_is_not(): void
    {
        $this->subscribe($this->adminId, $this->admin, [HookName::MembershipSuspended], false);
        $this->subscribe($this->adminId, $this->admin, [HookName::MembershipSuspended], true, $this->otherListener);

        $this->announce(HookName::MembershipSuspended, ['personId' => $this->ids->next()->value, 'reason' => 'Unpaid dues']);
        $this->workAll();

        $sent = [];
        foreach ([$this->listener, $this->otherListener] as $address) {
            $this->assertCount(1, $this->calls->callsTo($address));
            $sent[$address] = json_decode($this->calls->callsTo($address)[0]['body'], true);
        }
        $this->assertIsArray($sent[$this->listener]);
        $this->assertArrayHasKey('facts', $sent[$this->listener]);
        $this->assertNull($sent[$this->listener]['facts'], 'Ids and no personal values.');
        $this->assertSame(['reason' => 'Unpaid dues'], $sent[$this->otherListener]['facts'] ?? null);
    }

    public function test_a_failed_delivery_is_tried_with_growing_delays_then_failed_and_a_replay_sends_the_same_body_again(): void
    {
        [$subscriptionId, $secret] = $this->subscribe($this->adminId, $this->admin, [HookName::RoleEnded]);
        $failures = [new OutboundAnswer(500), new OutboundAnswer(null, 'noAnswer'), new OutboundAnswer(302), new OutboundAnswer(404), new OutboundAnswer(503)];
        $this->calls->answer($this->listener, ...$failures);

        $this->announce(HookName::RoleEnded, ['personId' => $this->ids->next()->value]);
        $this->workAll();
        $delays = [];
        for ($attempt = 1; $attempt <= QueuePayloads::TRIES; $attempt++) {
            $row = $this->deliveryRow($subscriptionId);
            $this->assertNotNull($row);
            $this->assertSame($attempt, (int) $row->attempts);
            $this->assertSame($failures[$attempt - 1]->status, $row->last_status === null ? null : (int) $row->last_status);
            $job = $this->jobOfDelivery($row->public_id);
            if ($attempt < QueuePayloads::TRIES) {
                $this->assertSame('waiting', $row->state);
                $this->assertNotNull($job, "The delivery waits again after try {$attempt}.");
                $delays[] = (int) $job->available_at - now()->getTimestamp();
                $this->assertSame((int) $job->available_at, (int) strtotime((string) $row->next_attempt_at), 'The log says when it is tried next.');
                $this->travelTo(now()->setTimestamp((int) $job->available_at));
                $this->workAll();
            } else {
                $this->assertNull($job);
            }
        }
        $this->assertSame(QueuePayloads::BACKOFF_SECONDS, $delays);
        $this->assertSame('failed', $row->state, 'After the last try it is failed, for a person to see.');
        $this->assertNull($row->next_attempt_at);
        $calls = $this->calls->callsTo($this->listener);
        $this->assertCount(QueuePayloads::TRIES, $calls);
        $this->assertSame(1, count(array_unique(array_column($calls, 'body'))), 'Every try sends the same body.');

        $this->permissions->reach($this->adminId, $row->public_id);
        $replayed = $this->callOperation('POST', '/api/v1/webhookDeliveries/'.$row->public_id.'/replays', headers: $this->admin);
        $replayed->assertStatus(202)->assertJsonPath('state', 'waiting');
        $this->workAll();

        $calls = $this->calls->callsTo($this->listener);
        $last = $calls[count($calls) - 1];
        $this->assertCount(QueuePayloads::TRIES + 1, $calls);
        $this->assertSame($calls[0]['body'], $last['body'], 'A replay sends the same hook, with the same id.');
        $this->assertTrue(WebhookSignature::verify($secret, $last['headers'][WebhookSignature::TIMESTAMP_HEADER], $last['body'], $last['headers'][WebhookSignature::SIGNATURE_HEADER]), 'Signed again, at its own time.');
        $after = $this->deliveryRow($subscriptionId);
        $this->assertNotNull($after);
        $this->assertSame(['delivered', QueuePayloads::TRIES + 1], [$after->state, (int) $after->attempts]);
    }

    public function test_an_address_refused_at_the_call_is_a_failed_try(): void
    {
        [$subscriptionId] = $this->subscribe($this->adminId, $this->admin, [HookName::PasswordChanged]);
        $this->calls->refuse($this->listener);

        $this->announce(HookName::PasswordChanged, ['personId' => $this->ids->next()->value]);
        $this->workAll();

        $row = DB::table('hook_deliveries')->whereIn('webhook_subscription_id', DB::table('webhook_subscriptions')->select('id')->where('public_id', $subscriptionId))->first();
        $this->assertNotNull($row);
        $this->assertSame(['waiting', 1, null], [$row->state, (int) $row->attempts, $row->last_status]);
        $this->assertSame([], $this->calls->callsTo($this->listener), 'Nothing reached the address.');
    }

    public function test_a_delivery_on_a_removed_subscription_is_not_sent(): void
    {
        [$subscriptionId] = $this->subscribe($this->adminId, $this->admin, [HookName::SecondFactorReset]);
        $this->announce(HookName::SecondFactorReset, ['personId' => $this->ids->next()->value]);
        $this->work();

        $this->callOperation('DELETE', '/api/v1/webhookSubscriptions/'.$subscriptionId, headers: $this->admin)->assertStatus(204);
        $this->workAll();

        $this->assertSame([], $this->calls->callsTo($this->listener));
        $row = DB::table('hook_deliveries')->whereIn('webhook_subscription_id', DB::table('webhook_subscriptions')->select('id')->where('public_id', $subscriptionId))->first();
        $this->assertNotNull($row);
        $this->assertSame(['failed', 0], [$row->state, (int) $row->attempts]);
        $this->permissions->reach($this->adminId, (string) $row->public_id);
        $this->callOperation('POST', '/api/v1/webhookDeliveries/'.$row->public_id.'/replays', headers: $this->admin)->assertStatus(404);
    }
}
