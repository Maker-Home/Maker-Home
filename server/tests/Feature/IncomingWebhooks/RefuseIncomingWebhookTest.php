<?php

declare(strict_types=1);

namespace Tests\Feature\IncomingWebhooks;

use App\Enums\Catalogue\Permission;
use App\Enums\Integrations\ProviderState;
use App\Services\IncomingWebhooks\IncomingWebhookRows;
use App\Support\IncomingWebhooks\IncomingWebhookSettings;
use App\Support\PublicId;
use Illuminate\Support\Facades\DB;

/**
 * The operation refuseIncomingWebhook (docs/design.md OPS-13, INT-15, R213): a failed call an admin gives
 * up is marked refused, holds its record's later calls no more, which then go on, and no longer keeps
 * its provider from being switched off; it keeps its body whatever its size, names who gave it up, is
 * kept the days of the setting from when it was given up, and can be replayed; a call left waiting by a
 * provider that has no address can be given up too; only those can; another person's call is not found.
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
            ->assertJsonPath('lastError', fn (string $error): bool => str_starts_with($error, "Given up by the admin {$adminId->value}."));
        $this->assertArrayNotHasKey('body', (array) $response->json());
        $this->assertSame('no-store', $response->headers->get('Cache-Control'));
        $this->assertSame(1, $this->workCalls($provider->id), 'The job for its record is pushed.');
        $this->assertSame(['refused', 'processed'], array_map(static fn (\stdClass $row): string => $row->state, $this->rows($provider)));
        $this->assertSame(['held'], $this->script->processed[$provider->name()] ?? []);
        $this->callOperation('PUT', '/api/v1/providers/'.$provider->id->value.'/state', ['state' => 'off'], $as)->assertStatus(200);
    }

    public function test_a_call_given_up_keeps_a_body_larger_than_a_refused_call_keeps_and_is_replayed_and_processed(): void
    {
        $provider = $this->receiver();
        $this->script->failProcessing($provider->name(), 'large');
        $data = ['record' => 'r4', 'id' => 'large', 'padding' => str_repeat('x', IncomingWebhookSettings::DEFAULT_REFUSED_BODY_BYTES)];
        $this->signed($provider, $data)->assertStatus(204);
        $this->workCalls($provider->id);
        $id = $this->idOf($this->rows($provider)[0]);
        [$adminId, $as] = $this->person([Permission::SystemIncomingWebhookReplay, Permission::SystemIncomingWebhookView]);
        $this->permissions->reach($adminId, $id);

        $this->callOperation('POST', '/api/v1/incomingWebhooks/'.$id->value.'/refusals', headers: $as)->assertStatus(200)->assertJsonPath('state', 'refused');
        $read = $this->callOperation('GET', '/api/v1/incomingWebhooks/'.$id->value, headers: $as);
        $this->script->failProcessing($provider->name(), 'large', false);
        $this->callOperation('POST', '/api/v1/incomingWebhooks/'.$id->value.'/replays', headers: $as)->assertStatus(202);
        $this->workCalls($provider->id);

        $read->assertStatus(200)->assertJsonPath('body', (string) json_encode($data));
        $this->assertSame('processed', $this->rows($provider)[0]->state, 'The provider\'s report was kept whole, so the replay works it.');
        $this->assertSame(['large'], $this->script->processed[$provider->name()] ?? []);
    }

    public function test_a_call_that_failed_long_ago_and_is_given_up_now_is_kept_the_days_from_when_it_was_given_up(): void
    {
        $keepDays = IncomingWebhookSettings::DEFAULT_KEEP_DAYS;
        $provider = $this->receiver();
        $this->script->failProcessing($provider->name(), 'old');
        $this->travel(-($keepDays + 10))->days();
        $this->signed($provider, ['record' => 'r5', 'id' => 'old'])->assertStatus(204);
        $this->workCalls($provider->id);
        $this->travelBack();
        $id = $this->idOf($this->rows($provider)[0]);
        [$adminId, $as] = $this->person([Permission::SystemIncomingWebhookReplay]);
        $this->permissions->reach($adminId, $id);
        $this->callOperation('POST', '/api/v1/incomingWebhooks/'.$id->value.'/refusals', headers: $as)->assertStatus(200);
        $rows = $this->app->make(IncomingWebhookRows::class);

        $rows->purge($keepDays);
        $kept = $this->rows($provider);
        $this->travel($keepDays + 1)->days();
        $rows->purge($keepDays);

        $this->assertCount(1, $kept, 'Given up today, it is kept the days from today.');
        $this->assertStringStartsWith("Given up by the admin {$adminId->value}.", (string) $kept[0]->last_error);
        $this->assertSame([], $this->rows($provider), 'Past the days from when it was given up, it is purged.');
    }

    public function test_a_call_left_waiting_by_a_provider_switched_off_while_it_did_not_fit_is_given_up(): void
    {
        $provider = $this->receiver();
        // Another transport in use carries email, so email does not depend on this one (INT-13).
        $this->enable($this->placeProvider());
        $this->signed($provider, ['record' => 'r6', 'id' => 'stranded'])->assertStatus(204);
        $manifest = $this->folders->root.'/'.$provider->name().'/manifest.json';
        $fields = (array) json_decode((string) file_get_contents($manifest), true);
        file_put_contents($manifest, (string) json_encode([...$fields, 'contractVersion' => '9']));
        $this->placeProvider();
        $this->enable($provider->name(), ProviderState::Off);
        $id = $this->idOf($this->rows($provider)[0]);
        [$adminId, $as] = $this->person([Permission::SystemIncomingWebhookReplay]);
        $this->permissions->reach($adminId, $id);

        $response = $this->callOperation('POST', '/api/v1/incomingWebhooks/'.$id->value.'/refusals', headers: $as);

        $response->assertStatus(200)->assertJsonPath('state', 'refused');
        $this->assertSame(['refused'], array_map(static fn (\stdClass $row): string => $row->state, $this->rows($provider)), 'Nothing would ever work it, so it is given up and purged by age.');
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
