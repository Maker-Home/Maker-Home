<?php

declare(strict_types=1);

namespace Tests\Feature\IncomingWebhooks;

use App\Contracts\NamedLock;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\PluginState;
use App\Jobs\IncomingWebhooks\PurgeIncomingWebhooks;
use App\Services\IncomingWebhooks\IncomingWebhookReplays;
use App\Services\IncomingWebhooks\IncomingWebhookRows;
use App\Services\Integrations\PluginAdministration;
use App\Support\IncomingWebhooks\IncomingWebhookRow;
use App\Support\IncomingWebhooks\IncomingWebhookSettings;
use App\Support\PublicId;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Integrations\ScriptedPlugin;

/**
 * The operation replayIncomingWebhook (docs/design.md OPS-13, INT-9): a stored call waits again and the
 * job for its record is pushed; a refused call is given a record of its own and proven again, and stays
 * refused where its plugin cannot ask back; a call whose plugin is off is not played again, and a replay
 * holds the plugin's lock on storing calls; another person's call is not found.
 *
 * Its tests that take seconds are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
final class ReplayIncomingWebhookTest extends IncomingWebhooksTestCase
{
    public function test_a_processed_call_replayed_waits_again_and_processing_it_again_has_no_further_effect(): void
    {
        $plugin = $this->receiver();
        $this->signed($plugin, ['record' => 'r1', 'id' => 'again'])->assertStatus(204);
        $this->workCalls($plugin->id);
        $id = $this->idOf($this->rows($plugin)[0]);
        [$adminId, $as] = $this->person([Permission::SystemIncomingWebhookReplay, Permission::SystemIncomingWebhookRefuse]);
        $this->permissions->reach($adminId, $id);

        $response = $this->callOperation('POST', '/api/v1/incomingWebhooks/'.$id->value.'/replay', headers: $as);

        $response->assertStatus(202)->assertJsonPath('state', 'waiting')->assertJsonPath('attempts', 1);
        $this->assertArrayNotHasKey('body', (array) $response->json());
        $this->assertSame('no-store', $response->headers->get('Cache-Control'));
        $this->assertSame(1, $this->workCalls($plugin->id), 'The same job as at its arrival is pushed for its record.');
        $this->assertSame(['processed', 2], [$this->rows($plugin)[0]->state, (int) $this->rows($plugin)[0]->attempts]);
    }

    public function test_a_replay_repeated_with_the_same_idempotency_key_pushes_one_job(): void
    {
        $plugin = $this->receiver();
        $this->signed($plugin, ['record' => 'r4', 'id' => 'once'])->assertStatus(204);
        $this->workCalls($plugin->id);
        $id = $this->idOf($this->rows($plugin)[0]);
        [$adminId, $as] = $this->person([Permission::SystemIncomingWebhookReplay, Permission::SystemIncomingWebhookRefuse]);
        $this->permissions->reach($adminId, $id);
        $headers = [...$as, 'Idempotency-Key' => 'replayIncomingWebhook-'.$id->value];

        $first = $this->callOperation('POST', '/api/v1/incomingWebhooks/'.$id->value.'/replay', headers: $headers)->assertStatus(202);
        $again = $this->callOperation('POST', '/api/v1/incomingWebhooks/'.$id->value.'/replay', headers: $headers)->assertStatus(202);

        $this->assertSame($first->json(), $again->json());
        $this->assertSame(1, $this->workCalls($plugin->id), 'One job, however often the same press is sent.');
        $this->assertSame(['processed', 2], [$this->rows($plugin)[0]->state, (int) $this->rows($plugin)[0]->attempts]);
    }

    public function test_a_refused_call_keeps_nothing_and_cannot_be_replayed(): void
    {
        $plugin = $this->receiver();
        $this->sendCall($plugin->id, '{"record":"r2","id":"forged"}', [ScriptedPlugin::SIGNATURE => 'wrong'])->assertStatus(401);
        $id = $this->idOf($this->rows($plugin)[0]);
        [$adminId, $as] = $this->person([Permission::SystemIncomingWebhookReplay, Permission::SystemIncomingWebhookRefuse]);
        $this->permissions->reach($adminId, $id);

        $response = $this->callOperation('POST', '/api/v1/incomingWebhooks/'.$id->value.'/replay', headers: $as);
        $this->workCalls($plugin->id);

        $this->assertAnswersAsDeclared($response);
        $response->assertStatus(409)->assertJsonPath('error.code', 'callNotKept');
        $row = $this->rows($plugin)[0];
        $this->assertSame(['refused', null, null], [$row->state, $row->record_key, $row->kept_body]);
        $this->assertSame([], $this->script->processed[$plugin->name()] ?? []);
    }

    public function test_a_replay_that_meets_a_purge_since_its_call_was_read_leaves_the_call_as_the_purge_left_it(): void
    {
        $plugin = $this->receiver();
        $this->signed($plugin, ['record' => 'raced', 'id' => 'raced', 'senderId' => 'evt-'.$this->ids->next()->value])->assertStatus(204);
        $this->workCalls($plugin->id);
        $read = $this->app->make(IncomingWebhookRows::class)->find((string) $this->rows($plugin)[0]->public_id);
        $this->assertNotNull($read);
        $this->assertNotNull($read->body);
        $this->travel(IncomingWebhookSettings::DEFAULT_KEEP_DAYS + 1)->days();
        $this->app->call([new PurgeIncomingWebhooks, 'handle']);

        $replayed = DB::transaction(fn (): IncomingWebhookRow|Refusal => $this->app->make(IncomingWebhookReplays::class)->replay($read));

        $this->assertInstanceOf(Refusal::class, $replayed);
        $this->assertSame(RefusalCode::CallNotKept, $replayed->code);
        $this->assertSame('What was kept of this call was cleared once it was done with, so it cannot be retried.', $replayed->message);
        $this->assertSame(['processed', null], [$this->rows($plugin)[0]->state, $this->rows($plugin)[0]->kept_body], 'It is not left waiting with no body.');
        $this->assertSame(0, DB::table('jobs')->where('payload', 'like', '%'.$plugin->id->value.'%')->count());
    }

    public function test_another_persons_call_is_not_found_and_an_undeclared_field_is_refused(): void
    {
        $plugin = $this->receiver();
        $this->signed($plugin, ['record' => 'r3', 'id' => 'mine'])->assertStatus(204);
        $id = $this->idOf($this->rows($plugin)[0]);
        [$adminId, $as] = $this->person([Permission::SystemIncomingWebhookReplay, Permission::SystemIncomingWebhookRefuse]);
        [, $other] = $this->person([Permission::SystemIncomingWebhookReplay, Permission::SystemIncomingWebhookRefuse]);
        $this->permissions->reach($adminId, $id);

        $this->callOperation('POST', '/api/v1/incomingWebhooks/'.$id->value.'/replay', headers: $other)->assertStatus(404);
        $this->callOperation('POST', '/api/v1/incomingWebhooks/'.$id->value.'/replay', ['force' => true], $as)
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['force']]]);
        $this->assertSame('waiting', $this->rows($plugin)[0]->state);
    }

    public function test_a_call_whose_plugin_is_switched_off_is_not_played_again(): void
    {
        $plugin = $this->receiver();
        $this->signed($plugin, ['record' => 'r4', 'id' => 'off'])->assertStatus(204);
        $this->workCalls($plugin->id);
        $this->enable($this->placePlugin());
        $this->enable($plugin->name(), PluginState::Off);
        $id = $this->idOf($this->rows($plugin)[0]);
        [$adminId, $as] = $this->person([Permission::SystemIncomingWebhookReplay, Permission::SystemIncomingWebhookRefuse]);
        $this->permissions->reach($adminId, $id);

        $response = $this->callOperation('POST', '/api/v1/incomingWebhooks/'.$id->value.'/replay', headers: $as);

        $this->assertAnswersAsDeclared($response);
        $response->assertStatus(409)->assertJsonPath('error.code', 'pluginSwitchedOff');
        $this->assertSame('processed', $this->rows($plugin)[0]->state, 'Nothing waits for a plugin that is off, where nothing would work it.');
        $this->assertSame(0, $this->workCalls($plugin->id), 'No job is pushed.');
    }

    #[Group('slow')]
    public function test_a_replay_waits_for_a_change_of_its_plugins_state_and_is_answered_unavailable_past_the_wait(): void
    {
        $plugin = $this->receiver();
        $this->signed($plugin, ['record' => 'r5', 'id' => 'held'])->assertStatus(204);
        $this->workCalls($plugin->id);
        $id = $this->idOf($this->rows($plugin)[0]);
        [$adminId, $as] = $this->person([Permission::SystemIncomingWebhookReplay, Permission::SystemIncomingWebhookRefuse]);
        $this->permissions->reach($adminId, $id);
        config(['database.connections.otherChange' => config('database.connections.'.config('database.default'))]);
        $otherChange = DB::connection('otherChange');
        $otherChange->beginTransaction();
        $this->assertTrue($this->app->make(NamedLock::class)->takeForTransaction(PluginAdministration::storingCallsLock((int) $plugin->recordId), 0, $otherChange));

        $held = $this->callOperation('POST', '/api/v1/incomingWebhooks/'.$id->value.'/replay', headers: $as);
        $otherChange->rollBack();

        $this->assertAnswersAsDeclared($held);
        $held->assertStatus(503)->assertJsonPath('error.code', 'unavailable');
        $this->assertSame('processed', $this->rows($plugin)[0]->state);
        $this->assertSame(0, $this->workCalls($plugin->id));
    }

    /**
     * A stored row's public id.
     *
     * @param  \stdClass  $row  The row.
     */
    private function idOf(\stdClass $row): PublicId
    {
        $id = PublicId::fromText((string) $row->public_id);
        $this->assertInstanceOf(PublicId::class, $id);

        return $id;
    }
}
