<?php

declare(strict_types=1);

namespace Tests\Feature\Hooks;

use App\Contracts\ActorContext;
use App\Contracts\HookAnnouncer;
use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Enums\CredentialType;
use App\Enums\LogContextKey;
use App\Jobs\Hooks\FanOutHook;
use App\Jobs\Hooks\RunHookListener;
use App\Services\Hooks\HookFanOut;
use App\Services\JobQueue\QueuePayloads;
use App\Support\Audit\Actor;
use App\Support\Hooks\HookListeners;
use App\Support\JobQueue\QueuedJobDetails;
use App\Support\PublicId;
use Database\Fixtures\PersonFixture;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Tests\Support\FakeActorContext;
use Tests\Support\Hooks\FailingHookListener;
use Tests\Support\Hooks\HookListenerLog;
use Tests\Support\Hooks\RecordingHookListener;

/**
 * The hook announcer and the fan-out (docs/design.md INT-7, MIG-22): a hook is written with its change
 * and only with it, an import announces nothing, and in the worker each listener runs as a job of its
 * own, so one that throws is tried again and holds up neither another listener nor the change.
 */
final class HookAnnouncerTest extends HooksTestCase
{
    private HookListenerLog $heard;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->heard = new HookListenerLog;
        $this->swap(HookListenerLog::class, $this->heard);
    }

    public function test_a_hook_announced_in_a_change_that_rolls_back_leaves_no_outbox_row_and_no_job(): void
    {
        $personId = $this->ids->next()->value;
        $announcer = $this->app->make(HookAnnouncer::class);

        $this->app->make(ActorContext::class)->actingAs(FakeActorContext::person(), function () use ($announcer, $personId): void {
            DB::beginTransaction();
            $announcer->announce(HookName::PersonCreated, ['personId' => $personId]);
            $this->assertSame(1, DB::table('jobs')->where('queue', $this->queue)->count(), 'The job is pushed in the transaction.');
            DB::rollBack();
        });

        $this->assertSame(0, DB::table('hook_outbox')->whereJsonContains('ids->personId', $personId)->count());
        $this->assertSame(0, DB::table('jobs')->where('queue', $this->queue)->count());
    }

    public function test_a_hook_takes_its_request_id_from_who_acts_and_never_from_an_earlier_job_in_the_same_worker(): void
    {
        Context::add(LogContextKey::RequestId->value, $this->ids->next()->value);
        $announcer = $this->app->make(HookAnnouncer::class);
        // What a worker does before each job: Laravel's Context is made anew, the announcer is not.
        $this->app->forgetScopedInstances();
        $personId = $this->ids->next()->value;

        $this->app->make(ActorContext::class)->actingAs(FakeActorContext::job(), static fn (): bool => DB::transaction(static function () use ($announcer, $personId): bool {
            $announcer->announce(HookName::PersonCreated, ['personId' => $personId]);

            return true;
        }));

        $row = DB::table('hook_outbox')->whereJsonContains('ids->personId', $personId)->first();
        $this->assertNotNull($row);
        $this->assertNull($row->request_id, 'A job that came from no request belongs to none, and not to the job before it.');
    }

    public function test_a_hook_announced_in_a_committed_change_is_one_outbox_row_and_one_fan_out_job(): void
    {
        $personId = $this->ids->next()->value;
        $mergedId = $this->ids->next()->value;

        $hookId = $this->announce(HookName::PersonMerged, ['personId' => $personId, 'mergedPersonId' => $mergedId, 'signInAddressChangeId' => null, 'reason' => 'duplicate'], $personId);

        $row = DB::table('hook_outbox')->where('public_id', $hookId)->first();
        $this->assertNotNull($row);
        $this->assertSame(['person.merged', 1, $personId, null], [$row->name, (int) $row->version, $row->caused_by_person, $row->fanned_out_at]);
        $ids = json_decode((string) $row->ids, true);
        $this->assertIsArray($ids);
        ksort($ids);
        $this->assertSame(['mergedPersonId' => $mergedId, 'personId' => $personId], $ids, 'A key ending in Id is an id; a null one is left out.');
        $this->assertSame(['reason' => 'duplicate'], json_decode((string) $row->details, true), 'Every other key is a fact.');
        $this->assertMatchesRegularExpression(PublicId::PATTERN, (string) $row->request_id);
        $this->assertSame(1, DB::table('jobs')->where('queue', $this->queue)->count());
        $payload = (array) json_decode((string) DB::table('jobs')->where('queue', $this->queue)->value('payload'), true);
        $this->assertSame([FanOutHook::class, 'fanOutHook', $personId], [$payload['displayName'] ?? null, QueuedJobDetails::fromPayload($payload)?->type, QueuedJobDetails::fromPayload($payload)?->forPersonId]);
    }

    public function test_announcing_outside_a_transaction_is_refused_and_writes_nothing(): void
    {
        $personId = $this->ids->next()->value;

        try {
            $this->app->make(HookAnnouncer::class)->announce(HookName::PersonCreated, ['personId' => $personId]);
            $this->fail('A hook is announced only inside a transaction.');
        } catch (\LogicException $exception) {
            $this->assertStringContainsString('outside a transaction', $exception->getMessage());
        }

        $this->assertSame(0, DB::table('hook_outbox')->whereJsonContains('ids->personId', $personId)->count());
        $this->assertSame(0, DB::table('jobs')->where('queue', $this->queue)->count());
    }

    public function test_the_fields_a_change_names_travel_on_the_outbox_row_and_a_name_not_the_apis_is_refused(): void
    {
        $personId = $this->ids->next()->value;

        $hookId = $this->announce(HookName::PersonUpdated, ['personId' => $personId], $personId, ['name', 'dateOfBirth']);

        $this->assertSame(['name', 'dateOfBirth'], json_decode((string) DB::table('hook_outbox')->where('public_id', $hookId)->value('changed_fields'), true));
        foreach ([['date_of_birth'], ['name', 'name']] as $wrong) {
            try {
                $this->announce(HookName::PersonUpdated, ['personId' => $personId], $personId, $wrong);
                $this->fail('A changed field is named once, as the API names it.');
            } catch (\LogicException) {
            }
        }
        $this->assertSame(1, DB::table('hook_outbox')->whereJsonContains('ids->personId', $personId)->count(), 'A refused announcement writes nothing.');
    }

    public function test_an_import_announces_nothing(): void
    {
        $import = new Actor(origin: ActorOrigin::Import, type: ActorType::System, credentialType: CredentialType::None, requestId: null, cause: 'import');
        $person = $this->app->make(ActorContext::class)->actingAs($import, fn (): mixed => $this->app->make(PersonFixture::class)->person());

        $this->assertSame(0, DB::table('hook_outbox')->whereJsonContains('ids->personId', $person->publicId()->value)->count());
        $this->assertSame(0, DB::table('jobs')->where('queue', $this->queue)->count());
        $this->assertSame(1, DB::table('people')->where('public_id', $person->publicId()->value)->count(), 'The record itself is stored.');
    }

    public function test_a_listener_that_throws_is_tried_again_and_holds_up_neither_another_listener_nor_the_change(): void
    {
        $this->freezeTime();
        $listeners = $this->app->make(HookListeners::class);
        $listeners->listen(HookName::PersonCreated, FailingHookListener::class);
        $listeners->listen(HookName::PersonCreated, RecordingHookListener::class);
        $actingId = $this->ids->next()->value;

        $person = $this->app->make(ActorContext::class)->actingAs(FakeActorContext::person($actingId, $this->ids->next()->value), fn (): mixed => $this->app->make(PersonFixture::class)->person());
        $this->assertSame(1, DB::table('people')->where('public_id', $person->publicId()->value)->count(), 'The change that announced is made.');

        $this->work();
        $this->assertCount(count($listeners->of(HookName::PersonCreated)), $this->jobsOf(RunHookListener::class), 'Each listener is a job of its own, the parts\' own and the two here.');
        $this->workAll();

        $recorded = $this->heard->of(RecordingHookListener::class);
        $this->assertCount(1, $recorded, 'The other listener ran though the first one threw.');
        $this->assertSame([HookName::PersonCreated, ['personId' => $person->publicId()->value], $actingId], [$recorded[0]->name, $recorded[0]->ids, $recorded[0]->causedByPersonId]);
        $this->assertCount(1, $this->heard->of(FailingHookListener::class));
        // The failing listener's job alone: a part's own listener may wait too, such as the link that
        // confirms the person's typed address, which waits for an email transport where none is on.
        $failing = fn (): array => array_values(array_filter($this->jobsOf(RunHookListener::class), static fn (object $job): bool => str_contains($job->payload, 'FailingHookListener')));
        $waiting = $failing();
        $this->assertCount(1, $waiting, 'The failing listener waits to be tried again.');
        $this->assertSame(1, (int) $waiting[0]->attempts);
        $this->assertSame(QueuePayloads::BACKOFF_SECONDS[0], (int) $waiting[0]->available_at - now()->getTimestamp());
        $this->assertSame(1, DB::table('people')->where('public_id', $person->publicId()->value)->count(), 'The change stays made.');

        for ($attempt = 2; $attempt <= QueuePayloads::TRIES; $attempt++) {
            $this->travelTo(now()->setTimestamp((int) $failing()[0]->available_at));
            $this->workAll();
        }
        $this->assertCount(QueuePayloads::TRIES, $this->heard->of(FailingHookListener::class));
        $this->assertSame([], $failing());
        $this->assertSame(1, DB::table('failed_jobs')->where('queue', $this->queue)->where('payload', 'like', '%"type":"runHookListener"%')->where('payload', 'like', '%FailingHookListener%')->count(), 'It ends as a failed job a person can see and retry.');
        $this->assertCount(1, $this->heard->of(RecordingHookListener::class));
    }

    public function test_a_hook_fanned_out_twice_gives_each_listener_and_subscription_one_job(): void
    {
        $this->app->make(HookListeners::class)->listen(HookName::RoleGranted, RecordingHookListener::class);
        [$adminId, $as] = $this->person([Permission::SystemWebhookSubscriptionCreate, Permission::SystemWebhookSubscriptionDelete, Permission::SystemWebhookSubscriptionEdit]);
        [$subscriptionId] = $this->subscribe($adminId, $as, [HookName::RoleGranted]);

        $hookId = $this->announce(HookName::RoleGranted, ['personId' => $this->ids->next()->value]);
        (new FanOutHook($hookId))->handle($this->app->make(HookFanOut::class));
        $this->work();

        // Other parts listen for the hook too, each with a job of its own; this listener has one.
        $this->assertCount(1, array_filter($this->jobsOf(RunHookListener::class), static fn (object $job): bool => str_contains($job->payload, 'RecordingHookListener')), 'One listener job, though it was fanned out twice.');
        $this->assertSame(1, DB::table('hook_deliveries')->whereIn('webhook_subscription_id', DB::table('webhook_subscriptions')->select('id')->where('public_id', $subscriptionId))->count());
        $delivery = $this->deliveryRow($subscriptionId);
        $this->assertNotNull($delivery);
        $this->assertSame(1, DB::table('jobs')->where('queue', $this->deliveryQueue)->where('payload', 'like', '%'.$delivery->public_id.'%')->count(), 'One delivery job.');
        $this->assertNotNull(DB::table('hook_outbox')->where('public_id', $hookId)->value('fanned_out_at'));
    }
}
