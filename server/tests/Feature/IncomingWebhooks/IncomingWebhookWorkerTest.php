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
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Tests\Support\FakeActorContext;

/**
 * The job that works the webhook queue (docs/design.md OPS-13, INT-9, PAY-54, D164): the calls about one
 * record are processed in the order they arrived, and a failed one holds the later ones until it is
 * replayed; calls about two records do not wait for each other; a call proven only by asking back is
 * proven by the job first, and one its sender does not confirm is refused and holds nothing; and a second
 * arrival of an event proven by asking back is named by its sender's id, as the door names one, and is
 * taken without being worked again; one proven by asking back that names no sender's id is its plugin's
 * fault, and waits unworked.
 */
final class IncomingWebhookWorkerTest extends IncomingWebhooksTestCase
{
    public function test_two_calls_about_one_record_are_processed_in_the_order_they_arrived(): void
    {
        $plugin = $this->receiver();
        $this->signed($plugin, ['record' => 'r1', 'id' => 'first'])->assertStatus(204);
        $this->signed($plugin, ['record' => 'r1', 'id' => 'second'])->assertStatus(204);

        $this->assertSame(2, $this->workCalls($plugin->id));

        $this->assertSame(['first', 'second'], $this->script->processed[$plugin->name()]);
        $this->assertSame([['processed', 1], ['processed', 1]], array_map(static fn (\stdClass $row): array => [$row->state, (int) $row->attempts], $this->rows($plugin)));
        $this->assertSame('"second"', DB::table('plugin_store_entries')->where('plugin_id', $plugin->recordId)->where('key', 'lastProcessed')->value('value'));
        $entry = DB::table('audit_entries')->where('record_type', 'pluginStoreEntry')->orderByDesc('sequence')->first();
        $this->assertNotNull($entry);
        $this->assertSame(['job', 'queuedJob:workIncomingWebhooks'], [$entry->actor_origin, $entry->cause]);
    }

    public function test_a_failed_first_call_holds_the_second_and_a_replay_processes_it_and_releases_the_second(): void
    {
        $plugin = $this->receiver();
        $this->script->failProcessing($plugin->name(), 'first');
        $this->signed($plugin, ['record' => 'r2', 'id' => 'first'])->assertStatus(204);
        $this->signed($plugin, ['record' => 'r2', 'id' => 'second'])->assertStatus(204);

        $this->workCalls($plugin->id);

        $this->assertSame([], $this->script->processed[$plugin->name()] ?? []);
        $rows = $this->rows($plugin);
        $this->assertSame([['failed', 1, 'The outside system is down.'], ['waiting', 0, null]], array_map(static fn (\stdClass $row): array => [$row->state, (int) $row->attempts, $row->last_error], $rows));
        $this->assertSame([], DB::table('plugin_store_entries')->where('plugin_id', $plugin->recordId)->pluck('value')->all(), 'Nothing a failed call did is kept.');

        $this->script->failProcessing($plugin->name(), 'first', false);
        [$adminId, $as] = $this->person([Permission::SystemIncomingWebhookReplay, Permission::SystemIncomingWebhookRefuse]);
        $this->permissions->reach($adminId, $this->publicIdOf($rows[0]));
        $this->callOperation('POST', '/api/v1/incomingWebhooks/'.$rows[0]->public_id.'/replay', headers: $as)->assertStatus(202)->assertJsonPath('state', 'waiting');
        $this->workCalls($plugin->id);

        $this->assertSame(['first', 'second'], $this->script->processed[$plugin->name()]);
        $this->assertSame([['processed', 2], ['processed', 1]], array_map(static fn (\stdClass $row): array => [$row->state, (int) $row->attempts], $this->rows($plugin)));
    }

    public function test_calls_about_two_records_do_not_wait_for_each_other(): void
    {
        $plugin = $this->receiver();
        $this->script->failProcessing($plugin->name(), 'held');
        $this->signed($plugin, ['record' => 'held-record', 'id' => 'held'])->assertStatus(204);
        $this->signed($plugin, ['record' => 'other-record', 'id' => 'free'])->assertStatus(204);

        $this->workCalls($plugin->id);

        $this->assertSame(['free'], $this->script->processed[$plugin->name()]);
    }

    public function test_a_record_another_worker_is_working_is_left_to_it_and_another_record_is_worked(): void
    {
        $plugin = $this->receiver();
        $this->freezeSecond();
        $this->signed($plugin, ['record' => 'busy', 'id' => 'waits'])->assertStatus(204);
        $this->signed($plugin, ['record' => 'quiet', 'id' => 'goes'])->assertStatus(204);
        DB::table('jobs')->where('payload', 'like', '%'.$plugin->id->value.'%')->delete();
        config(['database.connections.otherWorker' => config('database.connections.'.config('database.default'))]);
        $otherWorker = DB::connection('otherWorker');
        $otherWorker->beginTransaction();
        $this->assertTrue($this->app->make(NamedLock::class)->takeForTransaction(IncomingWebhookLocks::work((int) $plugin->recordId, $this->recordKey('busy')), 0, $otherWorker));
        $worker = $this->app->make(IncomingWebhookWorker::class);
        [$busyKey, $quietKey] = [$this->recordKey('busy'), $this->recordKey('quiet')];

        [$busy, $quiet] = $this->app->make(ActorContext::class)->actingAs(FakeActorContext::job('queuedJob:workIncomingWebhooks'), static fn (): array => [
            $worker->work($plugin->id->value, $busyKey, 0.0, 'a-run'),
            $worker->work($plugin->id->value, $quietKey, 0.0, 'another-run'),
        ]);
        $otherWorker->rollBack();

        $this->assertNull($busy, 'The job for a record another worker holds is done: a fresh job is pushed for it.');
        $this->assertNull($quiet);
        $this->assertSame([now()->getTimestamp() + IncomingWebhookWorker::BUSY_RETRY_SECONDS], $this->jobTimes($plugin));
        $this->assertSame(['goes'], $this->script->processed[$plugin->name()]);
        $this->assertSame(['waiting', 'processed'], array_map(static fn (\stdClass $row): string => $row->state, $this->rows($plugin)));
    }

    public function test_a_call_proven_only_by_asking_back_is_proven_by_the_job_first_and_one_not_confirmed_holds_nothing(): void
    {
        $plugin = $this->receiver(['abilities' => ['carriesEmail', 'asksBack']]);
        $address = '2001:db8:9:'.bin2hex(random_bytes(2)).'::5';
        $this->withServerVariables(['REMOTE_ADDR' => $address]);
        $this->sendCall($plugin->id, (string) json_encode(['record' => 'r3', 'id' => 'forged', 'unsigned' => true, 'genuine' => false]))->assertStatus(204);
        $this->sendCall($plugin->id, (string) json_encode(['record' => 'r3', 'id' => 'genuine', 'unsigned' => true]))->assertStatus(204);

        $this->workCalls($plugin->id);

        $this->assertSame(['genuine'], $this->script->processed[$plugin->name()]);
        $rows = $this->rows($plugin);
        $this->assertSame(['refused', false, 'Not proven: The sender did not confirm it.'], [$rows[0]->state, (bool) $rows[0]->proven, $rows[0]->last_error]);
        $this->assertNull($rows[0]->kept_body, 'A call refused when its sender was asked keeps nothing of its body.');
        [$adminId, $as] = $this->person([Permission::SystemIncomingWebhookReplay, Permission::SystemIncomingWebhookRefuse]);
        $this->permissions->reach($adminId, $this->publicIdOf($rows[0]));
        $this->callOperation('POST', '/api/v1/incomingWebhooks/'.$rows[0]->public_id.'/replay', headers: $as)->assertStatus(409)->assertJsonPath('error.code', 'callNotKept');
        $this->assertSame(['processed', true], [$rows[1]->state, (bool) $rows[1]->proven]);
        $this->assertSame(1, (int) DB::table('security_events')->where('type', 'badCredential')->where('subject', IpAddress::parse($address)?->countedAs())->sum('count'), 'The call refused when its sender was asked back is counted against the address it came from.');
    }

    public function test_a_second_arrival_of_an_event_proven_by_asking_back_is_taken_and_not_worked_again_and_another_event_is_worked(): void
    {
        $plugin = $this->receiver(['abilities' => ['carriesEmail', 'asksBack']]);
        $senderId = 'EvASKED'.bin2hex(random_bytes(4));
        $otherId = 'EvOTHER'.bin2hex(random_bytes(4));
        $event = (string) json_encode(['record' => 'r5', 'id' => 'first', 'unsigned' => true, 'senderId' => $senderId]);
        $this->sendCall($plugin->id, $event)->assertStatus(204);
        $this->sendCall($plugin->id, $event)->assertStatus(204);
        $this->sendCall($plugin->id, (string) json_encode(['record' => 'r5', 'id' => 'other', 'unsigned' => true, 'senderId' => $otherId]))->assertStatus(204);

        $this->workCalls($plugin->id);

        $this->assertSame(['first', 'other'], $this->script->processed[$plugin->name()], 'The event that arrived twice is worked once, and another event is worked.');
        $rows = $this->rows($plugin);
        $this->assertSame(['processed', 'processed', 'processed'], array_column($rows, 'state'), 'The second arrival is taken as done, as the door takes a repeat, and holds nothing.');
        $this->assertSame([$senderId, null, $otherId], array_column($rows, 'sender_call_id'), 'The sender\'s id is kept on the arrival that was worked, as the door keeps it.');
    }

    public function test_a_second_arrival_proven_by_asking_back_is_marked_proven_only_in_the_write_that_marks_it_processed(): void
    {
        $plugin = $this->receiver(['abilities' => ['carriesEmail', 'asksBack']]);
        $event = (string) json_encode(['record' => 'r10', 'id' => 'again', 'unsigned' => true, 'senderId' => 'EvTWICE'.bin2hex(random_bytes(4))]);
        $this->sendCall($plugin->id, $event)->assertStatus(204);
        $this->sendCall($plugin->id, $event)->assertStatus(204);
        $second = (int) DB::table('incoming_webhooks')->where('plugin_id', $plugin->recordId)->orderByDesc('id')->value('id');
        $writes = [];
        DB::listen(static function (QueryExecuted $query) use ($second, &$writes): void {
            if (str_starts_with($query->sql, 'update "incoming_webhooks"') && end($query->bindings) === $second) {
                $writes[] = $query->sql;
            }
        });

        $this->workCalls($plugin->id);

        $this->assertSame(['processed', true], [$this->rows($plugin)[1]->state, (bool) $this->rows($plugin)[1]->proven]);
        $proving = array_values(array_filter($writes, static fn (string $sql): bool => str_contains($sql, '"proven"')));
        $this->assertCount(1, $proving, 'One write marks the second arrival proven.');
        $this->assertStringContainsString('"state"', $proving[0], 'It is the write that marks it processed, so a worker stopped between two writes never leaves it proven and waiting.');
    }

    public function test_a_call_proven_by_asking_back_that_names_no_sender_s_id_is_its_plugin_s_fault_and_waits_unworked(): void
    {
        $plugin = $this->receiver(['abilities' => ['carriesEmail', 'asksBack']]);
        $this->sendCall($plugin->id, (string) json_encode(['record' => 'r9', 'unsigned' => true]))->assertStatus(204);

        $this->workCalls($plugin->id);

        $this->assertSame([], $this->script->processed[$plugin->name()] ?? [], 'A call no id names could be posted again and worked again, so it is not worked.');
        $this->assertSame(['waiting', false, 1], [$this->rows($plugin)[0]->state, (bool) $this->rows($plugin)[0]->proven, (int) $this->rows($plugin)[0]->ask_tries]);
        $this->assertSame(['nonsense'], DB::table('plugin_faults')->where('plugin_id', $plugin->recordId)->pluck('type')->all());
    }

    public function test_an_unsigned_call_of_a_plugin_that_cannot_ask_back_is_a_fault_at_the_door(): void
    {
        $plugin = $this->receiver();

        $this->sendCall($plugin->id, (string) json_encode(['record' => 'r4', 'id' => 'c', 'unsigned' => true]))->assertStatus(503);

        $this->assertSame(['nonsense'], DB::table('plugin_faults')->where('plugin_id', $plugin->recordId)->pluck('type')->all());
        $this->assertSame([], $this->rows($plugin));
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
