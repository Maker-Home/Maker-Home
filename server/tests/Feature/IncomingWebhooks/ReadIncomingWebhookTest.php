<?php

declare(strict_types=1);

namespace Tests\Feature\IncomingWebhooks;

use App\Enums\Catalogue\Permission;
use App\Support\PublicId;

/**
 * The operation readIncomingWebhook (INT-9): one stored call with its body as it arrived;
 * a call the caller cannot reach is answered as one that does not exist.
 */
final class ReadIncomingWebhookTest extends IncomingWebhooksTestCase
{
    public function test_a_stored_call_is_read_with_its_body(): void
    {
        $plugin = $this->receiver();
        $this->signed($plugin, ['record' => 'r1', 'id' => 'read-me'])->assertStatus(204);
        $id = $this->idOf($this->rows($plugin)[0]);
        [$adminId, $as] = $this->person([Permission::SystemIncomingWebhookView]);
        $this->permissions->authorize($adminId, $id);

        $response = $this->callOperation('GET', '/api/v1/incomingWebhooks/'.$id->value, headers: $as);

        $response->assertStatus(200)->assertJsonPath('id', $id->value)->assertJsonPath('pluginId', $plugin->id->value)
            ->assertJsonPath('state', 'waiting')->assertJsonPath('attempts', 0)->assertJsonPath('body', (string) json_encode(['record' => 'r1', 'id' => 'read-me']));
        $this->assertSame('no-store', $response->headers->get('Cache-Control'));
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
