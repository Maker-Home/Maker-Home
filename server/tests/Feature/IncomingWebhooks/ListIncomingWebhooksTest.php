<?php

declare(strict_types=1);

namespace Tests\Feature\IncomingWebhooks;

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use Tests\Support\Integrations\ScriptedProvider;

/**
 * The operation listIncomingWebhooks (docs/design.md INT-9, OPS-13): every stored call, the newest first,
 * by provider and by state, without the bodies; a call that was not proven is listed as refused, with why; it asks for a recent
 * fresh proof.
 */
final class ListIncomingWebhooksTest extends IncomingWebhooksTestCase
{
    public function test_every_call_of_a_provider_is_listed_the_newest_first_without_its_body(): void
    {
        $provider = $this->receiver();
        $this->signed($provider, ['record' => 'r1', 'id' => 'kept'])->assertStatus(204);
        $this->sendCall($provider->id, '{"record":"r1","id":"forged"}', [ScriptedProvider::SIGNATURE => 'wrong'])->assertStatus(401);
        [, $as] = $this->person([Permission::SystemIncomingWebhookView]);

        $all = $this->callOperation('GET', '/api/v1/incomingWebhooks?providerId='.$provider->id->value, headers: $as);
        $refused = $this->callOperation('GET', '/api/v1/incomingWebhooks?state=refused&providerId='.$provider->id->value, headers: $as);
        $failed = $this->callOperation('GET', '/api/v1/incomingWebhooks?state=failed&providerId='.$provider->id->value, headers: $as);
        $waiting = $this->callOperation('GET', '/api/v1/incomingWebhooks?state=waiting&providerId='.$provider->id->value, headers: $as);
        $nobody = $this->callOperation('GET', '/api/v1/incomingWebhooks?providerId='.$this->ids->next()->value, headers: $as);

        $all->assertStatus(200)->assertJsonCount(2, 'items')->assertJsonPath('items.0.state', 'refused')->assertJsonPath('items.1.state', 'waiting')
            ->assertJsonPath('items.1.providerId', $provider->id->value)->assertJsonPath('items.0.lastError', 'Not proven: The signature is not valid.');
        $this->assertArrayNotHasKey('body', (array) $all->json('items.0'));
        $this->assertStringNotContainsString('kept', (string) $all->getContent());
        $this->assertSame('no-store', $all->headers->get('Cache-Control'));
        $refused->assertJsonCount(1, 'items');
        $failed->assertJsonCount(0, 'items');
        $waiting->assertJsonCount(1, 'items');
        $nobody->assertStatus(200)->assertJsonCount(0, 'items');
    }

    public function test_it_asks_for_a_recent_fresh_proof_and_refuses_what_its_declarations_refuse(): void
    {
        [, $as] = $this->person([Permission::SystemIncomingWebhookView]);
        [, $plain] = $this->person();
        [, $personal] = $this->person([Permission::SystemIncomingWebhookView], TokenScope::PersonalToken);
        $this->proofs->given = false;

        $this->callOperation('GET', '/api/v1/incomingWebhooks', headers: $as)->assertStatus(403)->assertJsonPath('error.code', 'freshProofNeeded');
        $this->proofs->given = true;
        $this->callOperation('GET', '/api/v1/incomingWebhooks')->assertStatus(401);
        $this->callOperation('GET', '/api/v1/incomingWebhooks', headers: $plain)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('GET', '/api/v1/incomingWebhooks', headers: $personal)->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');
        $this->callOperation('GET', '/api/v1/incomingWebhooks?state=rejected', headers: $as)->assertStatus(400);
        $this->callOperation('GET', '/api/v1/incomingWebhooks?body=1', headers: $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['body']]]);
        $this->assertSame('recent', $this->proofs->asked[0][0]->value);
    }
}
