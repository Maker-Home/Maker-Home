<?php

declare(strict_types=1);

namespace Tests\Feature\Hooks;

use App\Contracts\ActorContext;
use App\Contracts\Hooks\OutboundHttp;
use App\Contracts\People\PersonRecords;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Enums\WorkingTable;
use App\Http\Controllers\Api\Hooks\ReplayWebhookDelivery;
use App\Http\Resources\Hooks\WebhookDelivery;
use App\Jobs\Hooks\DeliverWebhook;
use App\Jobs\Hooks\FanOutHook;
use App\Services\Audit\WorkingStore;
use App\Services\Hooks\WebhookDeliveries;
use App\Services\Hooks\WebhookSender;
use App\Services\JobQueue\QueuePayloads;
use App\Support\Hooks\OutboundAnswer;
use App\Support\Hooks\WebhookSignature;
use App\Support\People\DetailsChange;
use App\Support\People\EmergencyContact;
use App\Support\PublicId;
use Database\Fixtures\PersonFixture;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Psr\Log\LoggerInterface;
use Tests\ApiTestCase;
use Tests\Support\FakeActorContext;
use Tests\Support\Hooks\FakeOutboundHttp;
use Tests\Support\MemoryLogger;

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
        // The test's time stands still, so the moment a delivery is signed at and the delay before a retry
        // are read against the same second the test reads.
        $this->freezeSecond();
        $this->calls = new FakeOutboundHttp;
        $this->app->instance(OutboundHttp::class, $this->calls);
        [$this->adminId, $this->admin] = $this->person([Permission::SystemWebhookSubscriptionCreate, Permission::SystemWebhookSubscriptionDelete, Permission::SystemWebhookSubscriptionEdit, Permission::SystemWebhookDeliveryView, Permission::SystemWebhookDeliveryReplay]);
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
            $people->setLegalName($person, 'Corrected Name');

            return true;
        });
        $this->workAll();

        $changed = array_map(static fn (array $call): mixed => (json_decode($call['body'], true) ?? [])['changedFields'] ?? null, $this->calls->callsTo($this->listener));
        $this->assertSame([['phone', 'emergencyContact'], ['legalName', 'displayName']], $changed, 'The display name follows a legal name it was a copy of.');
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

    public function test_each_delivery_taken_by_a_subscription_carrying_personal_data_is_recorded_as_an_export_and_no_other(): void
    {
        [$plain] = $this->subscribe($this->adminId, $this->admin, [HookName::MembershipSuspended], false);
        [$personal] = $this->subscribe($this->adminId, $this->admin, [HookName::MembershipSuspended], true, $this->otherListener);
        $personId = $this->ids->next()->value;

        $hookId = $this->announce(HookName::MembershipSuspended, ['personId' => $personId, 'reason' => 'Unpaid dues']);
        $this->workAll();

        $exports = DB::table('audit_entries')->where('type', 'sensitiveRead')->where('action', 'exported')->whereIn('record_public_id', [$plain, $personal])->get();
        $this->assertCount(1, $exports);
        $export = $exports->first();
        $this->assertNotNull($export);
        $this->assertSame(['webhookSubscription', $personal, 'system'], [$export->record_type, $export->record_public_id, $export->actor_type]);
        $facts = [];
        foreach ((array) json_decode((string) $export->changes, true) as $change) {
            $this->assertIsArray($change);
            $facts[(string) $change['field']] = $change['after'] ?? null;
        }
        $deliveryId = DB::table('hook_deliveries')->where('hook_outbox_id', DB::table('hook_outbox')->where('public_id', $hookId)->value('id'))
            ->whereIn('webhook_subscription_id', DB::table('webhook_subscriptions')->select('id')->where('public_id', $personal))->value('public_id');
        $this->assertSame(['peopleCount' => 1, 'sentTo' => $this->otherListener, 'hook' => 'membership.suspended', 'webhookDeliveryId' => $deliveryId], ApiTestCase::withoutTags($facts));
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
        $replayed = $this->callOperation('POST', '/api/v1/webhookDeliveries/'.$row->public_id.'/replay', headers: $this->admin);
        $replayed->assertStatus(202)->assertJsonPath('state', 'waiting')->assertJsonMissingPath('body');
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

        $this->callOperationFromRead('DELETE', '/api/v1/webhookSubscriptions/'.$subscriptionId, headers: $this->admin)->assertStatus(204);
        $this->workAll();

        $this->assertSame([], $this->calls->callsTo($this->listener));
        $row = DB::table('hook_deliveries')->whereIn('webhook_subscription_id', DB::table('webhook_subscriptions')->select('id')->where('public_id', $subscriptionId))->first();
        $this->assertNotNull($row);
        $this->assertSame(['failed', 0], [$row->state, (int) $row->attempts]);
        $this->permissions->reach($this->adminId, (string) $row->public_id);
        $this->callOperation('POST', '/api/v1/webhookDeliveries/'.$row->public_id.'/replay', headers: $this->admin)->assertStatus(404);
    }

    public function test_a_subscription_unmarked_and_readdressed_is_sent_no_facts_on_a_retry_and_keeps_none(): void
    {
        [$subscriptionId] = $this->subscribe($this->adminId, $this->admin, [HookName::MembershipSuspended], true);
        $this->calls->answer($this->listener, new OutboundAnswer(500));
        $this->announce(HookName::MembershipSuspended, ['personId' => $this->ids->next()->value, 'reason' => 'Unpaid dues']);
        $this->workAll();
        $first = json_decode($this->calls->callsTo($this->listener)[0]['body'] ?? '', true);
        $this->assertSame(['reason' => 'Unpaid dues'], is_array($first) ? $first['facts'] : null, 'Marked, the first try carries the facts.');
        [$changerId, $changer] = $this->person([Permission::SystemWebhookSubscriptionCreate, Permission::SystemWebhookSubscriptionDelete, Permission::SystemWebhookSubscriptionEdit]);
        $this->permissions->reach($changerId, $subscriptionId);

        $this->callOperationFromRead('PATCH', '/api/v1/webhookSubscriptions/'.$subscriptionId, ['carriesPersonalData' => false, 'address' => $this->otherListener], $changer)->assertStatus(200);
        $this->settle($subscriptionId);

        $calls = $this->calls->callsTo($this->otherListener);
        $this->assertCount(1, $calls);
        $sent = json_decode($calls[0]['body'], true);
        $this->assertIsArray($sent);
        $this->assertArrayHasKey('facts', $sent);
        $this->assertNull($sent['facts'], 'The retry to the new address carries ids and no personal values.');
        $row = $this->deliveryRow($subscriptionId);
        $this->assertNotNull($row);
        $this->assertStringNotContainsString('Unpaid dues', (string) DB::table('hook_deliveries')->where('id', $row->id)->value('body'), 'The facts are no longer kept.');
        $this->permissions->reach($this->adminId, $row->public_id);
        $this->callOperation('POST', '/api/v1/webhookDeliveries/'.$row->public_id.'/replay', headers: $this->admin)->assertStatus(202);
        $this->settle($subscriptionId);
        $replayed = json_decode($this->calls->callsTo($this->otherListener)[1]['body'] ?? '', true);
        $this->assertIsArray($replayed);
        $this->assertNull($replayed['facts'], 'Nor does a replay.');
    }

    public function test_a_try_that_throws_is_a_failed_try_and_after_the_last_the_delivery_is_failed_and_can_be_replayed(): void
    {
        [$subscriptionId] = $this->subscribe($this->adminId, $this->admin, [HookName::PasswordChanged]);
        $this->calls->throwOn($this->listener, new \RuntimeException('The call out failed.'));

        $this->announce(HookName::PasswordChanged, ['personId' => $this->ids->next()->value]);
        $this->settle($subscriptionId);

        $row = $this->deliveryRow($subscriptionId);
        $this->assertNotNull($row);
        $this->assertSame(['failed', QueuePayloads::TRIES], [$row->state, (int) $row->attempts]);
        $this->calls->throwOn($this->listener, null);
        $this->permissions->reach($this->adminId, $row->public_id);
        $this->callOperation('POST', '/api/v1/webhookDeliveries/'.$row->public_id.'/replay', headers: $this->admin)->assertStatus(202)->assertJsonPath('state', 'waiting');
        $this->settle($subscriptionId);
        $after = $this->deliveryRow($subscriptionId);
        $this->assertNotNull($after);
        $this->assertSame('delivered', $after->state);
    }

    public function test_a_delivery_whose_job_fails_for_good_without_recording_its_try_is_failed_and_can_be_replayed(): void
    {
        [$subscriptionId] = $this->subscribe($this->adminId, $this->admin, [HookName::SecondFactorRemoved]);
        $this->calls->throwOn($this->listener, new \LogicException('A defect in the call out.'));

        $this->announce(HookName::SecondFactorRemoved, ['personId' => $this->ids->next()->value]);
        $this->settle($subscriptionId);

        $this->assertCount(QueuePayloads::TRIES, $this->calls->callsTo($this->listener), 'The queue tried it every time.');
        $this->assertSame(1, DB::table('failed_jobs')->where('payload', 'like', '%'.(string) $this->deliveryRow($subscriptionId)?->public_id.'%')->count());
        $row = $this->deliveryRow($subscriptionId);
        $this->assertNotNull($row);
        $this->assertSame('failed', $row->state, 'Never left waiting with no job to send it.');
        $this->calls->throwOn($this->listener, null);
        $this->permissions->reach($this->adminId, $row->public_id);
        $this->callOperation('POST', '/api/v1/webhookDeliveries/'.$row->public_id.'/replay', headers: $this->admin)->assertStatus(202);
        $this->settle($subscriptionId);
        $this->assertSame('delivered', $this->deliveryRow($subscriptionId)?->state);
    }

    public function test_two_replays_of_one_delivery_at_once_push_one_job(): void
    {
        [$subscriptionId] = $this->subscribe($this->adminId, $this->admin, [HookName::SignInNewDevice]);
        $this->announce(HookName::SignInNewDevice, ['personId' => $this->ids->next()->value]);
        $this->settle($subscriptionId);
        $row = $this->deliveryRow($subscriptionId);
        $this->assertNotNull($row);
        $read = $this->app->make(WebhookDeliveries::class)->find($row->public_id);
        $this->assertNotNull($read);
        $replay = $this->app->make(ReplayWebhookDelivery::class);

        // Both read the delivery as delivered before either wrote, as two requests at once do.
        $first = $replay($read);
        $second = $replay($read);

        $this->assertInstanceOf(WebhookDelivery::class, $first);
        $this->assertInstanceOf(WebhookDelivery::class, $second);
        $this->assertSame(['waiting', 'waiting'], [$first->state->value, $second->state->value]);
        $this->assertCount(1, $this->jobsOf(DeliverWebhook::class), 'One job, so it is sent once.');
    }

    public function test_a_replay_that_fails_keeps_the_time_the_delivery_was_taken(): void
    {
        [$subscriptionId] = $this->subscribe($this->adminId, $this->admin, [HookName::SignInAddressChanged]);
        $this->announce(HookName::SignInAddressChanged, ['personId' => $this->ids->next()->value]);
        $this->settle($subscriptionId);
        $delivered = DB::table('hook_deliveries')->where('id', $this->deliveryRow($subscriptionId)?->id)->value('delivered_at');
        $this->assertNotNull($delivered);
        $row = $this->deliveryRow($subscriptionId);
        $this->assertNotNull($row);
        $this->calls->answer($this->listener, ...array_fill(0, QueuePayloads::TRIES, new OutboundAnswer(503)));
        $this->permissions->reach($this->adminId, $row->public_id);

        $this->callOperation('POST', '/api/v1/webhookDeliveries/'.$row->public_id.'/replay', headers: $this->admin)->assertStatus(202);
        $this->settle($subscriptionId);

        $after = DB::table('hook_deliveries')->where('id', $row->id)->first();
        $this->assertNotNull($after);
        $this->assertSame('failed', $after->state);
        $this->assertSame($delivered, $after->delivered_at, 'That it was taken is not erased.');
        $subscriptionRowId = (int) DB::table('webhook_subscriptions')->where('public_id', $subscriptionId)->value('id');
        $this->assertArrayHasKey($subscriptionRowId, $this->app->make(WebhookDeliveries::class)->lastDeliveredAt([$subscriptionRowId]), 'The subscription still had a delivery taken.');
    }

    public function test_a_delivery_whose_kept_body_no_longer_reads_is_never_posted_and_is_failed_for_good_with_one_error(): void
    {
        $log = new MemoryLogger;
        $this->app->when(WebhookSender::class)->needs(LoggerInterface::class)->give(static fn (): MemoryLogger => $log);
        [$subscriptionId] = $this->subscribe($this->adminId, $this->admin, [HookName::PluginChanged], true);
        $pluginId = $this->ids->next()->value;
        $hookId = $this->announce(HookName::PluginChanged, ['pluginId' => $pluginId, 'capability' => 'messageTransportInterface', 'state' => 'off', 'installed' => false, 'keysChanged' => false], changedFields: ['state']);
        $this->runCommand('queue:work', ['--queue' => $this->queue, '--once' => true, '--sleep' => 0, '--tries' => 0]);
        $row = $this->deliveryRow($subscriptionId);
        $this->assertNotNull($row);
        $written = json_decode((string) DB::table('hook_deliveries')->where('id', $row->id)->value('body'), true);
        $this->assertIsArray($written);
        // The shape the code writes, under a hook and an id the code no longer knows, as a body kept from before a
        // rename of its hook holds; the rename's own test stores one as the code before it wrote it.
        $old = json_encode(['id' => $hookId, 'name' => 'outsideSystem.changed', 'version' => 1, 'happenedAt' => $written['happenedAt'], 'ids' => ['outsideSystemId' => $pluginId], 'changedFields' => ['state'], 'facts' => ['capability' => 'messageTransport', 'state' => 'off', 'installed' => false, 'keysChanged' => false]], JSON_THROW_ON_ERROR);
        $this->app->make(WorkingStore::class)->write(WorkingTable::HookDeliveries, static fn (Builder $deliveries): int => $deliveries->where('id', $row->id)->update(['body' => $old]));

        $this->settle($subscriptionId);

        $this->assertSame([], $this->calls->callsTo($this->listener), 'Never posted.');
        $after = $this->deliveryRow($subscriptionId);
        $this->assertNotNull($after);
        $this->assertSame(['failed', 0, null], [$after->state, (int) $after->attempts, $after->next_attempt_at], 'Failed for good, with no try made.');
        $this->assertSame([], DB::table('failed_jobs')->where('payload', 'like', '%'.$row->public_id.'%')->pluck('id')->all(), 'Its job ended without failing.');
        $errors = array_values(array_filter($log->entries(), static fn (array $entry): bool => $entry['level'] === 'error'));
        $this->assertSame(['Webhook delivery not sent: what was kept of it no longer reads'], array_column($errors, 'message'), 'One error line.');
        $this->assertSame($row->public_id, $errors[0]['context']['deliveryId'] ?? null);
        $this->assertStringNotContainsString($pluginId, (string) json_encode($log->entries()), 'The log holds nothing of the body.');
        $this->permissions->reach($this->adminId, $row->public_id);
        $read = $this->callOperation('GET', '/api/v1/webhookDeliveries/'.$row->public_id, headers: $this->admin)->assertStatus(200)->assertJsonPath('state', 'failed');
        $this->assertArrayNotHasKey('body', (array) $read->json(), 'The log reads it without its body.');

        $this->callOperation('POST', '/api/v1/webhookDeliveries/'.$row->public_id.'/replay', headers: $this->admin)->assertStatus(202);
        $this->settle($subscriptionId);

        $this->assertSame([], $this->calls->callsTo($this->listener), 'Nor is a replay of it posted.');
        $this->assertSame('failed', $this->deliveryRow($subscriptionId)?->state);
    }

    public function test_a_delivery_goes_on_the_queue_of_deliveries_and_the_fan_out_on_the_queue_of_internal_jobs(): void
    {
        [$subscriptionId] = $this->subscribe($this->adminId, $this->admin, [HookName::RoleGranted]);

        $this->announce(HookName::RoleGranted, ['personId' => $this->ids->next()->value]);

        $this->assertSame([$this->queue], array_values(array_unique(array_map(static fn (object $job): string => (string) DB::table('jobs')->where('id', $job->id)->value('queue'), $this->jobsOf(FanOutHook::class)))));
        $this->runCommand('queue:work', ['--queue' => $this->queue, '--once' => true, '--sleep' => 0, '--tries' => 0]);
        $row = $this->deliveryRow($subscriptionId);
        $this->assertNotNull($row);
        $job = $this->jobOfDelivery($row->public_id);
        $this->assertNotNull($job, 'The delivery waits on the queue of deliveries.');
        [$exit] = $this->runCommand('queue:work', ['--queue' => $this->queue, '--once' => true, '--sleep' => 0, '--tries' => 0]);
        $this->assertSame(0, $exit);
        $this->assertSame([], $this->calls->callsTo($this->listener), 'A worker of internal jobs never calls out.');
        $this->workAll();
        $this->assertCount(1, $this->calls->callsTo($this->listener));
    }

    /**
     * Let workers take every job of the test's queues, moving the clock to each retry, until nothing
     * waits for the subscription's delivery.
     *
     * @param  string  $subscriptionId  The subscription.
     */
    private function settle(string $subscriptionId): void
    {
        for ($round = 0; $round <= QueuePayloads::TRIES + 1; $round++) {
            $this->workAll();
            $row = $this->deliveryRow($subscriptionId);
            $job = $row === null ? null : $this->jobOfDelivery($row->public_id);
            if ($job === null) {
                return;
            }
            $this->travelTo(now()->setTimestamp(max((int) $job->available_at, now()->getTimestamp())));
        }
        $this->fail('The delivery settles within its tries.');
    }
}
