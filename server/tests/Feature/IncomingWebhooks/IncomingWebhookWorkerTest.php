<?php

declare(strict_types=1);

namespace Tests\Feature\IncomingWebhooks;

use App\Contracts\ActorContext;
use App\Contracts\NamedLock;
use App\Enums\Catalogue\Permission;
use App\Services\IncomingWebhooks\IncomingWebhookLocks;
use App\Services\IncomingWebhooks\IncomingWebhookWorker;
use App\Support\PublicId;
use App\Support\RateLimits\IpAddress;
use Illuminate\Support\Facades\DB;
use Tests\Support\FakeActorContext;

/**
 * The job that works the webhook queue (docs/design.md OPS-13, INT-9, PAY-54, D164): the calls about one
 * record are processed in the order they arrived, and a failed one holds the later ones until it is
 * replayed; calls about two records do not wait for each other; a call proven only by asking back is
 * proven by the job first, and one its sender does not confirm is refused and holds nothing; and a second
 * arrival of an event proven by asking back is named by its sender's id, as the door names one, and is
 * taken without being worked again.
 */
final class IncomingWebhookWorkerTest extends IncomingWebhooksTestCase
{
    public function test_two_calls_about_one_record_are_processed_in_the_order_they_arrived(): void
    {
        $provider = $this->receiver();
        $this->signed($provider, ['record' => 'r1', 'id' => 'first'])->assertStatus(204);
        $this->signed($provider, ['record' => 'r1', 'id' => 'second'])->assertStatus(204);

        $this->assertSame(2, $this->workCalls($provider->id));

        $this->assertSame(['first', 'second'], $this->script->processed[$provider->name()]);
        $this->assertSame([['processed', 1], ['processed', 1]], array_map(static fn (\stdClass $row): array => [$row->state, (int) $row->attempts], $this->rows($provider)));
        $this->assertSame('"second"', DB::table('provider_store_entries')->where('provider_id', $provider->recordId)->where('key', 'lastProcessed')->value('value'));
        $entry = DB::table('audit_entries')->where('record_kind', 'providerStoreEntry')->orderByDesc('sequence')->first();
        $this->assertNotNull($entry);
        $this->assertSame(['job', 'queuedJob:workIncomingWebhooks'], [$entry->actor_origin, $entry->cause]);
    }

    public function test_a_failed_first_call_holds_the_second_and_a_replay_processes_it_and_releases_the_second(): void
    {
        $provider = $this->receiver();
        $this->script->failProcessing($provider->name(), 'first');
        $this->signed($provider, ['record' => 'r2', 'id' => 'first'])->assertStatus(204);
        $this->signed($provider, ['record' => 'r2', 'id' => 'second'])->assertStatus(204);

        $this->workCalls($provider->id);

        $this->assertSame([], $this->script->processed[$provider->name()] ?? []);
        $rows = $this->rows($provider);
        $this->assertSame([['failed', 1, 'The outside system is down.'], ['waiting', 0, null]], array_map(static fn (\stdClass $row): array => [$row->state, (int) $row->attempts, $row->last_error], $rows));
        $this->assertSame([], DB::table('provider_store_entries')->where('provider_id', $provider->recordId)->pluck('value')->all(), 'Nothing a failed call did is kept.');

        $this->script->failProcessing($provider->name(), 'first', false);
        [$adminId, $as] = $this->person([Permission::SystemIncomingWebhookReplay]);
        $this->permissions->reach($adminId, $this->publicIdOf($rows[0]));
        $this->callOperation('POST', '/api/v1/incomingWebhooks/'.$rows[0]->public_id.'/replays', headers: $as)->assertStatus(202)->assertJsonPath('state', 'waiting');
        $this->workCalls($provider->id);

        $this->assertSame(['first', 'second'], $this->script->processed[$provider->name()]);
        $this->assertSame([['processed', 2], ['processed', 1]], array_map(static fn (\stdClass $row): array => [$row->state, (int) $row->attempts], $this->rows($provider)));
    }

    public function test_calls_about_two_records_do_not_wait_for_each_other(): void
    {
        $provider = $this->receiver();
        $this->script->failProcessing($provider->name(), 'held');
        $this->signed($provider, ['record' => 'held-record', 'id' => 'held'])->assertStatus(204);
        $this->signed($provider, ['record' => 'other-record', 'id' => 'free'])->assertStatus(204);

        $this->workCalls($provider->id);

        $this->assertSame(['free'], $this->script->processed[$provider->name()]);
    }

    public function test_a_record_another_worker_is_working_is_left_to_it_and_another_record_is_worked(): void
    {
        $provider = $this->receiver();
        $this->signed($provider, ['record' => 'busy', 'id' => 'waits'])->assertStatus(204);
        $this->signed($provider, ['record' => 'quiet', 'id' => 'goes'])->assertStatus(204);
        DB::table('jobs')->where('payload', 'like', '%'.$provider->id->value.'%')->delete();
        config(['database.connections.otherWorker' => config('database.connections.'.config('database.default'))]);
        $otherWorker = DB::connection('otherWorker');
        $otherWorker->beginTransaction();
        $this->assertTrue($this->app->make(NamedLock::class)->takeForTransaction(IncomingWebhookLocks::work((int) $provider->recordId, 'busy'), 0, $otherWorker));
        $worker = $this->app->make(IncomingWebhookWorker::class);

        [$busy, $quiet] = $this->app->make(ActorContext::class)->actingAs(FakeActorContext::job('queuedJob:workIncomingWebhooks'), static fn (): array => [
            $worker->work($provider->id->value, 'busy', 0.0),
            $worker->work($provider->id->value, 'quiet', 0.0),
        ]);
        $otherWorker->rollBack();

        $this->assertSame(IncomingWebhookWorker::BUSY_RETRY_SECONDS, $busy, 'The job for a record another worker holds is to be tried again.');
        $this->assertNull($quiet);
        $this->assertSame(['goes'], $this->script->processed[$provider->name()]);
        $this->assertSame(['waiting', 'processed'], array_map(static fn (\stdClass $row): string => $row->state, $this->rows($provider)));
    }

    public function test_a_call_proven_only_by_asking_back_is_proven_by_the_job_first_and_one_not_confirmed_holds_nothing(): void
    {
        $provider = $this->receiver(['abilities' => ['carriesEmail', 'asksBack']]);
        $address = '2001:db8:9:'.bin2hex(random_bytes(2)).'::5';
        $this->withServerVariables(['REMOTE_ADDR' => $address]);
        $this->sendCall($provider->id, (string) json_encode(['record' => 'r3', 'id' => 'forged', 'unsigned' => true, 'genuine' => false]))->assertStatus(204);
        $this->sendCall($provider->id, (string) json_encode(['record' => 'r3', 'id' => 'genuine', 'unsigned' => true]))->assertStatus(204);

        $this->workCalls($provider->id);

        $this->assertSame(['genuine'], $this->script->processed[$provider->name()]);
        $rows = $this->rows($provider);
        $this->assertSame(['refused', false, 'Not proven: The sender did not confirm it.'], [$rows[0]->state, (bool) $rows[0]->proven, $rows[0]->last_error]);
        $this->assertSame(['processed', true], [$rows[1]->state, (bool) $rows[1]->proven]);
        $this->assertSame(1, (int) DB::table('security_events')->where('kind', 'badCredential')->where('subject', IpAddress::parse($address)?->countedAs())->sum('count'), 'The call refused when its sender was asked back is counted against the address it came from.');
    }

    public function test_a_second_arrival_of_an_event_proven_by_asking_back_is_taken_and_not_worked_again_and_another_event_is_worked(): void
    {
        $provider = $this->receiver(['abilities' => ['carriesEmail', 'asksBack']]);
        $senderId = 'EvASKED'.bin2hex(random_bytes(4));
        $otherId = 'EvOTHER'.bin2hex(random_bytes(4));
        $event = (string) json_encode(['record' => 'r5', 'id' => 'first', 'unsigned' => true, 'senderId' => $senderId]);
        $this->sendCall($provider->id, $event)->assertStatus(204);
        $this->sendCall($provider->id, $event)->assertStatus(204);
        $this->sendCall($provider->id, (string) json_encode(['record' => 'r5', 'id' => 'other', 'unsigned' => true, 'senderId' => $otherId]))->assertStatus(204);

        $this->workCalls($provider->id);

        $this->assertSame(['first', 'other'], $this->script->processed[$provider->name()], 'The event that arrived twice is worked once, and another event is worked.');
        $rows = $this->rows($provider);
        $this->assertSame(['processed', 'processed', 'processed'], array_column($rows, 'state'), 'The second arrival is taken as done, as the door takes a repeat, and holds nothing.');
        $this->assertSame([$senderId, null, $otherId], array_column($rows, 'sender_call_id'), 'The sender\'s id is kept on the arrival that was worked, as the door keeps it.');
    }

    public function test_an_unsigned_call_of_a_provider_that_cannot_ask_back_is_a_fault_at_the_door(): void
    {
        $provider = $this->receiver();

        $this->sendCall($provider->id, (string) json_encode(['record' => 'r4', 'id' => 'c', 'unsigned' => true]))->assertStatus(503);

        $this->assertSame(['nonsense'], DB::table('provider_faults')->where('provider_id', $provider->recordId)->pluck('kind')->all());
        $this->assertSame([], $this->rows($provider));
    }

    /**
     * A stored row's public id.
     *
     * @param  \stdClass  $row  The row.
     */
    private function publicIdOf(\stdClass $row): PublicId
    {
        $id = PublicId::fromText((string) $row->public_id);
        $this->assertInstanceOf(PublicId::class, $id);

        return $id;
    }
}
