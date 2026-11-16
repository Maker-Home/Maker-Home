<?php

declare(strict_types=1);

namespace Tests\Feature\IncomingWebhooks;

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use Tests\Support\Integrations\ScriptedPlugin;

/**
 * The operation listIncomingWebhooks (docs/design.md INT-9, OPS-13): every stored call, the newest first,
 * by plugin and by state, without the bodies; a call that was not proven is listed as refused, with why; it asks for a recent
 * reauthentication.
 */
final class ListIncomingWebhooksTest extends IncomingWebhooksTestCase
{
    public function test_every_call_of_a_plugin_is_listed_the_newest_first_without_its_body(): void
    {
        $plugin = $this->receiver();
        $this->signed($plugin, ['record' => 'r1', 'id' => 'kept'])->assertStatus(204);
        $this->sendCall($plugin->id, '{"record":"r1","id":"forged"}', [ScriptedPlugin::SIGNATURE => 'wrong'])->assertStatus(401);
        [, $as] = $this->person([Permission::SystemIncomingWebhookView]);

        $all = $this->callOperation('GET', '/api/v1/incomingWebhooks?pluginId='.$plugin->id->value, headers: $as);
        $refused = $this->callOperation('GET', '/api/v1/incomingWebhooks?state=refused&pluginId='.$plugin->id->value, headers: $as);
        $failed = $this->callOperation('GET', '/api/v1/incomingWebhooks?state=failed&pluginId='.$plugin->id->value, headers: $as);
        $waiting = $this->callOperation('GET', '/api/v1/incomingWebhooks?state=waiting&pluginId='.$plugin->id->value, headers: $as);
        $nobody = $this->callOperation('GET', '/api/v1/incomingWebhooks?pluginId='.$this->ids->next()->value, headers: $as);

        $all->assertStatus(200)->assertJsonCount(2, 'items')->assertJsonPath('items.0.state', 'refused')->assertJsonPath('items.1.state', 'waiting')
            ->assertJsonPath('items.1.pluginId', $plugin->id->value)->assertJsonPath('items.0.lastError', 'Not proven: The signature is not valid.');
        $this->assertArrayNotHasKey('body', (array) $all->json('items.0'));
        $this->assertStringNotContainsString('kept', (string) $all->getContent());
        $this->assertSame('no-store', $all->headers->get('Cache-Control'));
        $refused->assertJsonCount(1, 'items');
        $failed->assertJsonCount(0, 'items');
        $waiting->assertJsonCount(1, 'items');
        $nobody->assertStatus(200)->assertJsonCount(0, 'items');
    }

    public function test_it_asks_for_a_recent_reauthentication_and_refuses_what_its_declarations_refuse(): void
    {
        [, $as] = $this->person([Permission::SystemIncomingWebhookView]);
        [, $plain] = $this->person();
        [, $personal] = $this->person([Permission::SystemIncomingWebhookView], TokenScope::PersonalToken);
        $this->reauthentications->given = false;

        $this->callOperation('GET', '/api/v1/incomingWebhooks', headers: $as)->assertStatus(403)->assertJsonPath('error.code', 'reauthenticationNeeded');
        $this->reauthentications->given = true;
        $this->callOperation('GET', '/api/v1/incomingWebhooks')->assertStatus(401);
        $this->callOperation('GET', '/api/v1/incomingWebhooks', headers: $plain)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('GET', '/api/v1/incomingWebhooks', headers: $personal)->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');
        $this->callOperation('GET', '/api/v1/incomingWebhooks?state=rejected', headers: $as)->assertStatus(400);
        $this->callOperation('GET', '/api/v1/incomingWebhooks?body=1', headers: $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['body']]]);
        $this->assertSame('recent', $this->reauthentications->asked[0][0]->value);
    }
}
