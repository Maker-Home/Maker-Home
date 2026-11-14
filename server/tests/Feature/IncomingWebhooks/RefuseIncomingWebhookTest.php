<?php

declare(strict_types=1);

namespace Tests\Feature\IncomingWebhooks;

use App\Enums\Catalogue\Permission;
use App\Support\PublicId;
use Illuminate\Support\Facades\DB;

/**
 * The operation refuseIncomingWebhook (docs/design.md OPS-13, INT-15, R213): a failed call an admin gives
 * up is marked refused, holds its record's later calls no more, which then go on, and no longer keeps
 * its provider from being switched off; only a failed call can be given up; another person's call is not
 * found.
 */
final class RefuseIncomingWebhookTest extends IncomingWebhooksTestCase
{
    public function test_a_failed_call_given_up_is_refused_lets_the_calls_it_held_go_on_and_no_longer_keeps_its_provider_on(): void
    {
        $provider = $this->receiver();
        // Another transport in use carries email, so email does not depend on this one (INT-13).
        $this->enable($this->placeProvider());
        $this->script->failProcessing($provider->name(), 'neverWorks');
        $this->signed($provider, ['record' => 'r1', 'id' => 'neverWorks'])->assertStatus(204);
        $this->signed($provider, ['record' => 'r1', 'id' => 'held'])->assertStatus(204);
        $this->workCalls($provider->id);
        $this->assertSame(['failed', 'waiting'], array_map(static fn (\stdClass $row): string => $row->state, $this->rows($provider)));
        $failed = $this->idOf($this->rows($provider)[0]);
        [$adminId, $as] = $this->person([Permission::SystemIncomingWebhookReplay, Permission::SystemProviderManage]);
        $this->permissions->reach($adminId, $failed);
        $this->permissions->reach($adminId, $provider->id);
        $this->callOperation('PUT', '/api/v1/providers/'.$provider->id->value.'/state', ['state' => 'off'], $as)
            ->assertStatus(409)->assertJsonPath('error.code', 'stillDependedOn');

        $response = $this->callOperation('POST', '/api/v1/incomingWebhooks/'.$failed->value.'/refusals', headers: $as);

        $response->assertStatus(200)->assertJsonPath('id', $failed->value)->assertJsonPath('state', 'refused')
            ->assertJsonPath('lastError', fn (string $error): bool => str_starts_with($error, 'Given up by an admin.'));
        $this->assertArrayNotHasKey('body', (array) $response->json());
        $this->assertSame('no-store', $response->headers->get('Cache-Control'));
        $this->assertSame(1, $this->workCalls($provider->id), 'The job for its record is pushed.');
        $this->assertSame(['refused', 'processed'], array_map(static fn (\stdClass $row): string => $row->state, $this->rows($provider)));
        $this->assertSame(['held'], $this->script->processed[$provider->name()] ?? []);
        $this->callOperation('PUT', '/api/v1/providers/'.$provider->id->value.'/state', ['state' => 'off'], $as)->assertStatus(200);
    }

    public function test_only_a_failed_call_is_given_up(): void
    {
        $provider = $this->receiver();
        $this->signed($provider, ['record' => 'r2', 'id' => 'waiting'])->assertStatus(204);
        $waiting = $this->idOf($this->rows($provider)[0]);
        [$adminId, $as] = $this->person([Permission::SystemIncomingWebhookReplay]);
        $this->permissions->reach($adminId, $waiting);

        $this->callOperation('POST', '/api/v1/incomingWebhooks/'.$waiting->value.'/refusals', headers: $as)
            ->assertStatus(409)->assertJsonPath('error.code', 'notFailed');
        $this->workCalls($provider->id);
        $this->callOperation('POST', '/api/v1/incomingWebhooks/'.$waiting->value.'/refusals', headers: $as)
            ->assertStatus(409)->assertJsonPath('error.code', 'notFailed');

        $this->assertSame('processed', $this->rows($provider)[0]->state);
    }

    public function test_it_needs_the_permission_another_persons_call_is_not_found_and_an_undeclared_field_is_refused(): void
    {
        $provider = $this->receiver();
        $this->script->misbehave($provider->name(), 'process', 'throw');
        $this->signed($provider, ['record' => 'r3', 'id' => 'mine'])->assertStatus(204);
        $this->workCalls($provider->id);
        $id = $this->idOf($this->rows($provider)[0]);
        [$adminId, $as] = $this->person([Permission::SystemIncomingWebhookReplay]);
        [, $other] = $this->person([Permission::SystemIncomingWebhookReplay]);
        [, $viewer] = $this->person([Permission::SystemIncomingWebhookView]);
        $this->permissions->reach($adminId, $id);

        $this->callOperation('POST', '/api/v1/incomingWebhooks/'.$id->value.'/refusals')->assertStatus(401);
        $this->callOperation('POST', '/api/v1/incomingWebhooks/'.$id->value.'/refusals', headers: $viewer)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('POST', '/api/v1/incomingWebhooks/'.$id->value.'/refusals', headers: $other)->assertStatus(404);
        $this->callOperation('POST', '/api/v1/incomingWebhooks/'.$this->ids->next()->value.'/refusals', headers: $as)->assertStatus(404);
        $this->callOperation('POST', '/api/v1/incomingWebhooks/'.$id->value.'/refusals', ['why' => 'broken'], $as)
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['why']]]);

        $this->assertSame('failed', $this->rows($provider)[0]->state);
        $this->assertSame(0, DB::table('incoming_webhooks')->where('public_id', $id->value)->where('state', 'refused')->count());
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
