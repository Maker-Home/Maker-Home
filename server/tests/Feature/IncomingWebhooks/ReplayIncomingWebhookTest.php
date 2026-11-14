<?php

declare(strict_types=1);

namespace Tests\Feature\IncomingWebhooks;

use App\Enums\Catalogue\Permission;
use App\Support\PublicId;
use App\Support\RateLimits\IpAddress;
use Illuminate\Support\Facades\DB;
use Tests\Support\Integrations\ScriptedPlugin;

/**
 * The operation replayIncomingWebhook (docs/design.md OPS-13, INT-9): a stored call waits again and the
 * job for its record is pushed; a refused call is given a record of its own and proven again, and stays
 * refused where its plugin cannot ask back; another person's call is not found.
 */
final class ReplayIncomingWebhookTest extends IncomingWebhooksTestCase
{
    public function test_a_processed_call_replayed_waits_again_and_processing_it_again_has_no_further_effect(): void
    {
        $plugin = $this->receiver();
        $this->signed($plugin, ['record' => 'r1', 'id' => 'again'])->assertStatus(204);
        $this->workCalls($plugin->id);
        $id = $this->idOf($this->rows($plugin)[0]);
        [$adminId, $as] = $this->person([Permission::SystemIncomingWebhookReplay]);
        $this->permissions->reach($adminId, $id);

        $response = $this->callOperation('POST', '/api/v1/incomingWebhooks/'.$id->value.'/replays', headers: $as);

        $response->assertStatus(202)->assertJsonPath('state', 'waiting')->assertJsonPath('attempts', 1);
        $this->assertArrayNotHasKey('body', (array) $response->json());
        $this->assertSame('no-store', $response->headers->get('Cache-Control'));
        $this->assertSame(1, $this->workCalls($plugin->id), 'The same job as at its arrival is pushed for its record.');
        $this->assertSame(['processed', 2], [$this->rows($plugin)[0]->state, (int) $this->rows($plugin)[0]->attempts]);
    }

    public function test_a_refused_call_replayed_is_proven_again_and_stays_refused_where_its_plugin_cannot_ask_back(): void
    {
        $plugin = $this->receiver();
        $address = '2001:db8:a:'.bin2hex(random_bytes(2)).'::5';
        $this->withServerVariables(['REMOTE_ADDR' => $address]);
        $this->sendCall($plugin->id, '{"record":"r2","id":"forged"}', [ScriptedPlugin::SIGNATURE => 'wrong'])->assertStatus(401);
        $id = $this->idOf($this->rows($plugin)[0]);
        [$adminId, $as] = $this->person([Permission::SystemIncomingWebhookReplay]);
        $this->permissions->reach($adminId, $id);

        $this->callOperation('POST', '/api/v1/incomingWebhooks/'.$id->value.'/replays', headers: $as)->assertStatus(202)->assertJsonPath('state', 'waiting');
        $this->workCalls($plugin->id);

        $row = $this->rows($plugin)[0];
        $this->assertSame(['refused', 'call:'.$id->value], [$row->state, $row->record_key]);
        $this->assertSame([], $this->script->processed[$plugin->name()] ?? []);
        $this->assertSame(2, (int) DB::table('security_events')->where('kind', 'badCredential')->where('subject', IpAddress::parse($address)?->countedAs())->sum('count'), 'Refused at the door and again by the job, whose plugin cannot ask back.');
    }

    public function test_another_persons_call_is_not_found_and_an_undeclared_field_is_refused(): void
    {
        $plugin = $this->receiver();
        $this->signed($plugin, ['record' => 'r3', 'id' => 'mine'])->assertStatus(204);
        $id = $this->idOf($this->rows($plugin)[0]);
        [$adminId, $as] = $this->person([Permission::SystemIncomingWebhookReplay]);
        [, $other] = $this->person([Permission::SystemIncomingWebhookReplay]);
        $this->permissions->reach($adminId, $id);

        $this->callOperation('POST', '/api/v1/incomingWebhooks/'.$id->value.'/replays', headers: $other)->assertStatus(404);
        $this->callOperation('POST', '/api/v1/incomingWebhooks/'.$id->value.'/replays', ['force' => true], $as)
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['force']]]);
        $this->assertSame('waiting', $this->rows($plugin)[0]->state);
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
