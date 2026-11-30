<?php

declare(strict_types=1);

namespace Tests\Feature\Broadcasts;

use App\Console\Commands\Test\FrontendCredentials;
use App\Enums\Catalogue\Permission;
use App\Models\Broadcasts\Broadcast;
use App\Services\Audit\MigrationWindow;
use App\Services\IntegrationKeys\KeyColumns;
use App\Support\IntegrationKeys\MadeKey;
use Database\Fixtures\FrontendFixture;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\IntegrationKeys\KeyColumnChecks;
use Tests\Support\IntegrationKeys\KeysAlone;

/**
 * An integration key makes a broadcast and orders its send (docs/design.md MSG-4, MSG-7, API-22, AUD-1): a key
 * given the permissions makes a broadcast and orders its send as an admin does, and the broadcast names the key and
 * no person as who made it and who ordered the send, with the key as its audit entries' actor. A repeat
 * makes one broadcast and sets the same send. Who ordered it is given as the key only to a reader who may see
 * integration keys, and a canceled send clears both columns of who ordered it. A key without the permission
 * is refused. A person's broadcast and send are unchanged and name the person, and so does a personal token and
 * the frontend's key beside a person's token. Until the migration that keeps the key has run, a key is
 * refused and a person's broadcast and send are taken.
 */
final class KeyBroadcastTest extends BroadcastsTestCase
{
    public function test_a_key_makes_a_broadcast_once_and_the_broadcast_names_the_key_as_its_maker(): void
    {
        $this->freezeTime();
        $made = $this->key();
        $body = $this->body();
        $headers = KeysAlone::headers($made);

        $first = $this->callOperation('POST', '/api/v1/broadcasts', $body, $headers)->assertStatus(201)->assertJsonPath('status', 'draft');
        $second = $this->callOperation('POST', '/api/v1/broadcasts', $body, $headers)->assertStatus(201);

        $this->assertSame($first->json('id'), $second->json('id'), 'The repeat answers the first.');
        $this->assertSame(1, DB::table('broadcasts')->where('name', $body['name'])->count());
        $broadcast = $this->broadcast((string) $first->json('id'));
        $this->assertSame([null, $made->key->id], [$broadcast->made_by_person_id, $broadcast->made_by_integration_key_id]);
        $this->assertActorIsTheKey($broadcast->public_id, $made);
        KeyColumnChecks::assertHeld($this, $this->app, 'broadcasts', $broadcast->id, 'made', $this->people->person()->id);
    }

    public function test_a_key_orders_a_send_once_shown_only_to_a_reader_who_may_see_keys_and_a_cancel_clears_both(): void
    {
        $this->freezeTime();
        $list = $this->lists->subscribed();
        $this->lists->subscribedTo($list);
        $broadcast = $this->broadcasts->draft([$list]);
        $made = $this->key();
        $headers = KeysAlone::headers($made);
        $at = now()->addHour()->toIso8601String();

        $first = $this->send($broadcast, $headers, $at)->assertStatus(202)->assertJsonPath('status', 'scheduled')->assertJsonPath('sendOrderedBy', null);
        $second = $this->send($broadcast, $headers, $at)->assertStatus(202);

        $this->assertSame($first->json('sendAt'), $second->json('sendAt'), 'The repeat sets the same send.');
        $stored = $this->broadcast($broadcast->public_id);
        $this->assertSame([null, $made->key->id], [$stored->ordered_by_person_id, $stored->ordered_by_integration_key_id]);
        $this->assertActorIsTheKey($broadcast->public_id, $made);
        KeyColumnChecks::assertHeld($this, $this->app, 'broadcasts', $broadcast->id, 'ordered', $this->people->person()->id);
        [, $seeing] = $this->signedIn([...self::ADMIN, Permission::SystemIntegrationKeyView]);
        [, $unseeing] = $this->signedIn(self::ADMIN);
        $this->callOperation('GET', '/api/v1/broadcasts/'.$broadcast->public_id, headers: $seeing)->assertStatus(200)->assertJsonPath('sendOrderedByIntegrationKey.id', $made->key->public_id);
        $this->callOperation('GET', '/api/v1/broadcasts/'.$broadcast->public_id, headers: $unseeing)->assertStatus(200)->assertJsonPath('sendOrderedByIntegrationKey.id', $made->key->public_id);

        $this->callOperationFromRead('POST', '/api/v1/broadcasts/'.$broadcast->public_id.'/cancelSend', headers: $seeing)->assertStatus(200)->assertJsonPath('status', 'draft')->assertJsonPath('sendOrderedByIntegrationKey', null);

        $canceled = $this->broadcast($broadcast->public_id);
        $this->assertSame([null, null], [$canceled->ordered_by_person_id, $canceled->ordered_by_integration_key_id], 'A canceled send names nobody as its orderer.');
    }

    public function test_a_key_without_the_permission_is_refused_and_a_persons_broadcast_and_send_name_the_person(): void
    {
        $this->freezeTime();
        $unable = KeysAlone::make($this->app, $this->people, [Permission::MessagesBroadcastView]);
        [$admin, $as] = $this->signedIn(self::ADMIN);
        $list = $this->lists->subscribed();
        $this->lists->subscribedTo($list);
        $draft = $this->broadcasts->draft([$list]);

        $this->callOperation('POST', '/api/v1/broadcasts', $this->body(), KeysAlone::headers($unable))->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->send($draft, KeysAlone::headers($unable))->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->assertNull($this->broadcast($draft->public_id)->send_at, 'Nothing is sent.');
        $id = (string) $this->createBroadcast($as, $this->body())->assertStatus(201)->json('id');
        $this->send($draft, $as)->assertStatus(202)->assertJsonPath('sendOrderedBy.id', $admin->public_id);

        $this->assertSame([$admin->id, null], $this->makers($id));
        $this->assertSame([$admin->id, null], $this->orderers($draft));
    }

    public function test_a_personal_token_and_the_frontends_key_beside_a_persons_token_each_record_the_person(): void
    {
        $this->freezeTime();
        $list = $this->lists->subscribed();
        $this->lists->subscribedTo($list);
        $first = $this->broadcasts->draft([$list]);
        $second = $this->broadcasts->draft([$list]);
        // The holder signs in once, with a second factor, so the role's powers are live for their personal token.
        [$holder] = $this->signedIn(self::ADMIN);
        $token = $this->callers->withPersonalToken($holder)['headers'];
        $given = FrontendCredentials::fresh();
        $this->app->make(FrontendFixture::class)->registered($given->clientId, $given->clientSecret, $given->frontendKey, 'https://frontend-'.bin2hex(random_bytes(4)).'.example.org/signIn/return');
        [$beside, $as] = $this->signedIn(self::ADMIN);
        $withKey = [...$as, 'MH-Integration-Key' => $given->frontendKey];

        $byToken = (string) $this->createBroadcast($token, $this->body())->assertStatus(201)->json('id');
        $byBeside = (string) $this->createBroadcast($withKey, $this->body())->assertStatus(201)->json('id');
        $this->send($first, $token)->assertStatus(202);
        $this->send($second, $withKey)->assertStatus(202);

        $this->assertSame([$holder->id, null], $this->makers($byToken), 'A personal token makes a broadcast as its person.');
        $this->assertSame([$beside->id, null], $this->makers($byBeside));
        $this->assertSame([$holder->id, null], $this->orderers($first));
        $this->assertSame([$beside->id, null], $this->orderers($second));
    }

    public function test_while_the_columns_are_pending_a_key_is_refused_and_a_persons_broadcast_and_send_are_taken(): void
    {
        $this->freezeTime();
        $list = $this->lists->subscribed();
        $this->lists->subscribedTo($list);
        $draft = $this->broadcasts->draft([$list]);
        $made = $this->key();
        [$admin, $as] = $this->signedIn(self::ADMIN);
        DB::beginTransaction();
        try {
            $this->app->make(MigrationWindow::class)->during(static function (): void {
                DB::statement('ALTER TABLE broadcasts DROP COLUMN made_by_integration_key_id');
                DB::statement('ALTER TABLE broadcasts DROP COLUMN ordered_by_integration_key_id');
            });
            $this->app->instance(KeyColumns::class, new KeyColumns($this->app->make(ConnectionResolverInterface::class)));

            $this->callOperation('POST', '/api/v1/broadcasts', $this->body(), KeysAlone::headers($made))->assertStatus(503)->assertJsonPath('error.code', 'unavailable')
                ->assertJsonPath('error.message', "You can't make broadcasts with an integration key until the update finishes.");
            $this->send($draft, KeysAlone::headers($made))->assertStatus(503)->assertJsonPath('error.code', 'unavailable')
                ->assertJsonPath('error.message', "You can't send broadcasts with an integration key until the update finishes.");
            $this->assertNull($this->broadcast($draft->public_id)->send_at);
            $id = (string) $this->createBroadcast($as, $this->body())->assertStatus(201)->json('id');
            $this->send($draft, $as)->assertStatus(202)->assertJsonPath('status', 'scheduled');

            $this->assertSame($admin->id, $this->broadcast($id)->made_by_person_id);
            $this->assertSame($admin->id, $this->broadcast($draft->public_id)->ordered_by_person_id);
        } finally {
            DB::rollBack();
            $this->app->forgetInstance(KeyColumns::class);
        }
    }

    /**
     * A key alone that writes, sends and reads broadcasts.
     */
    private function key(): MadeKey
    {
        return KeysAlone::make($this->app, $this->people, self::ADMIN);
    }

    /**
     * A broadcast's body, named for the test alone, to a list of its own.
     *
     * @return array<string, mixed>
     */
    private function body(): array
    {
        return ['name' => 'Open house '.$this->unknownId()->value, 'channels' => ['email'], 'longVersion' => ['subject' => 'Come by', 'body' => 'We are open.'], 'lists' => [$this->lists->subscribed()->public_id]];
    }

    /**
     * Order a broadcast's send through the API.
     *
     * @param  Broadcast  $broadcast  The broadcast.
     * @param  array<string, string>  $headers  The headers.
     * @param  ?string  $at  When; an hour from now where none is given.
     * @return TestResponse<Response>
     */
    private function send(Broadcast $broadcast, array $headers, ?string $at = null): TestResponse
    {
        return $this->callOperationFromRead('POST', '/api/v1/broadcasts/'.$broadcast->public_id.'/send', ['sendAt' => $at ?? now()->addHour()->toIso8601String()], $headers);
    }

    /**
     * A broadcast as stored, by its id.
     *
     * @param  string  $id  Its public id.
     */
    private function broadcast(string $id): Broadcast
    {
        return $this->stored(Broadcast::class)->where('public_id', $id)->sole();
    }

    /**
     * Who a broadcast records as having made it: the person and the key.
     *
     * @param  string  $id  The broadcast's id.
     * @return array{0: ?int, 1: ?int}
     */
    private function makers(string $id): array
    {
        $stored = $this->broadcast($id);

        return [$stored->made_by_person_id, $stored->made_by_integration_key_id];
    }

    /**
     * Who a broadcast records as having ordered its send: the person and the key.
     *
     * @param  Broadcast  $broadcast  The broadcast.
     * @return array{0: ?int, 1: ?int}
     */
    private function orderers(Broadcast $broadcast): array
    {
        $stored = $this->broadcast($broadcast->public_id);

        return [$stored->ordered_by_person_id, $stored->ordered_by_integration_key_id];
    }

    /**
     * That the newest audit entry of a record names the key as its actor, and no person.
     *
     * @param  string  $recordId  The record's public id.
     * @param  MadeKey  $made  The key.
     */
    private function assertActorIsTheKey(string $recordId, MadeKey $made): void
    {
        $entry = DB::table('audit_entries')->where('record_public_id', $recordId)->orderByDesc('sequence')->first();
        $this->assertNotNull($entry, $recordId);
        $this->assertSame(['integrationKey', $made->key->public_id, null], [$entry->actor_type, $entry->actor_integration_key_id, $entry->actor_person_id], $recordId);
    }
}
