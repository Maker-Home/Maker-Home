<?php

declare(strict_types=1);

namespace Tests\Feature\Hardware;

use App\Enums\Catalogue\Permission;
use App\Models\Hardware\Hardware;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Services\Hardware\HardwareAnswers;
use App\Services\Hardware\HardwareService;
use App\Support\IntegrationKeys\MadeKey;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\IntegrationKeys\KeyActsTestCase;
use Tests\Support\IntegrationKeys\KeyColumnChecks;
use Tests\Support\IntegrationKeys\KeysAlone;

/**
 * An integration key adds hardware and starts its set-up (docs/design.md HW-3, R586, API-22, AUD-1): a key
 * given the permission to manage hardware adds a piece, once for a repeat with the same idempotency key,
 * and starts a set-up again, and the piece names the key as who added it and who started its set-up, and
 * no person, with the key as its audit entry's actor. The key a set-up code brings is made by the person
 * who started it, or for a code a key started by that key's maker. The key is given only to a reader who
 * may see integration keys. A key without the permission is refused. A person's piece names the person,
 * and so does one added by a personal token and one by the frontend's key beside a person's token. Until
 * the migration that keeps the key has run, a key is refused and a person's piece is taken.
 */
final class KeyHardwareTest extends KeyActsTestCase
{
    public function test_a_key_adds_a_piece_once_and_it_names_the_key_and_no_person(): void
    {
        $made = $this->hardwareKey();
        $headers = KeysAlone::headers($made);

        $first = $this->add($headers)->assertStatus(201)->assertHeader('Cache-Control', 'no-store')->assertJsonPath('hardware.addedBy', null);
        $second = $this->add($headers)->assertStatus(201);

        $this->assertSame($first->json(), $second->json(), 'The repeat answers the first.');
        $piece = $this->stored(Hardware::class)->where('public_id', $first->json('hardware.id'))->sole();
        $this->assertSame([null, $made->key->id, null, $made->key->id], [$piece->added_by_person_id, $piece->added_by_integration_key_id, $piece->set_up_by_person_id, $piece->set_up_by_integration_key_id]);
        $this->assertSame(1, $this->stored(Hardware::class)->where('added_by_integration_key_id', $made->key->id)->count());
        $this->assertActorIsTheKey($piece->public_id, $made);
        $maker = $this->makerOf($made);
        KeyColumnChecks::assertHeld($this, $this->app, 'hardware', $piece->id, 'added', $maker->id);
        KeyColumnChecks::assertHeld($this, $this->app, 'hardware', $piece->id, 'set_up', $maker->id);
    }

    public function test_a_piece_set_up_from_a_keys_code_gets_a_key_made_by_that_keys_maker(): void
    {
        $made = $this->hardwareKey();
        $added = $this->add(KeysAlone::headers($made))->assertStatus(201);
        $pieceId = (string) $added->json('hardware.id');

        $this->callOperation('POST', '/api/v1/hardwareKeys', ['code' => (string) $added->json('setUp.code')])->assertStatus(201);

        $piece = $this->stored(Hardware::class)->where('public_id', $pieceId)->sole();
        $hardwareKey = $this->stored(IntegrationKey::class)->where('hardware_id', $piece->id)->whereNull('revoked_at')->sole();
        $this->assertSame($this->makerOf($made)->public_id, $hardwareKey->made_by_person);
    }

    public function test_a_key_starts_a_set_up_again_and_the_piece_names_the_key(): void
    {
        $made = $this->hardwareKey();
        [$admin, $as] = $this->signedIn([Permission::AccessHardwareManage]);
        $added = $this->add($as)->assertStatus(201);
        $pieceId = (string) $added->json('hardware.id');

        $this->callOperation('POST', '/api/v1/hardware/'.$pieceId.'/setUps', headers: KeysAlone::headers($made))->assertStatus(201)->assertHeader('Cache-Control', 'no-store');

        $piece = $this->stored(Hardware::class)->where('public_id', $pieceId)->sole();
        $this->assertSame([$admin->id, null], [$piece->added_by_person_id, $piece->added_by_integration_key_id], 'A person\'s piece names the person.');
        $this->assertSame([null, $made->key->id], [$piece->set_up_by_person_id, $piece->set_up_by_integration_key_id]);
        $this->assertActorIsTheKey($pieceId, $made);
    }

    public function test_the_key_that_added_a_piece_is_given_only_to_a_reader_who_may_see_integration_keys(): void
    {
        $made = $this->hardwareKey();
        $pieceId = (string) $this->add(KeysAlone::headers($made))->assertStatus(201)->json('hardware.id');
        [, $seeing] = $this->signedIn([Permission::AccessHardwareView, Permission::SystemIntegrationKeyView]);
        [, $unseeing] = $this->signedIn([Permission::AccessHardwareView]);

        $this->callOperation('GET', '/api/v1/hardware/'.$pieceId, headers: $seeing)->assertStatus(200)
            ->assertJsonPath('addedBy', null)->assertJsonPath('addedByIntegrationKeyId', $made->key->public_id);
        $this->callOperation('GET', '/api/v1/hardware/'.$pieceId, headers: $unseeing)->assertStatus(200)
            ->assertJsonPath('addedBy', null)->assertJsonMissingPath('addedByIntegrationKeyId');
    }

    public function test_a_key_without_the_permission_is_refused_and_nothing_is_added(): void
    {
        $made = $this->key([Permission::AccessHardwareView]);
        $before = $this->stored(Hardware::class)->count();

        $this->add(KeysAlone::headers($made))->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');

        $this->assertSame($before, $this->stored(Hardware::class)->count());
    }

    public function test_a_person_a_personal_token_and_the_frontends_key_beside_a_persons_token_each_name_the_person(): void
    {
        [$admin, $as] = $this->signedIn([Permission::AccessHardwareManage]);
        [$owner, $token] = $this->withPersonalToken([Permission::AccessHardwareManage]);
        [$beside, $besideHeaders] = $this->besideFrontendKey([Permission::AccessHardwareManage]);

        $byPerson = (string) $this->add($as)->assertStatus(201)->assertJsonPath('hardware.addedBy.id', $admin->public_id)->json('hardware.id');
        $byToken = (string) $this->add($token)->assertStatus(201)->json('hardware.id');
        $byFrontend = (string) $this->add($besideHeaders)->assertStatus(201)->json('hardware.id');

        $this->assertSame([$admin->id, null], $this->addersOf($byPerson));
        $this->assertSame([$owner->id, null], $this->addersOf($byToken));
        $this->assertSame([$beside->id, null], $this->addersOf($byFrontend));
    }

    public function test_while_the_column_is_pending_a_key_is_refused_and_a_persons_piece_is_taken(): void
    {
        $made = $this->hardwareKey();
        [$admin, $as] = $this->signedIn([Permission::AccessHardwareManage]);

        $this->whileColumnIsPending('hardware', 'added_by_integration_key_id', [HardwareService::class, HardwareAnswers::class], function () use ($made, $as, $admin): void {
            $this->assertUnavailable($this->add(KeysAlone::headers($made)));
            $byPerson = (string) $this->add($as)->assertStatus(201)->json('hardware.id');

            $this->assertSame(0, $this->stored(Hardware::class)->where('set_up_by_integration_key_id', $made->key->id)->count());
            $this->assertSame($admin->id, $this->stored(Hardware::class)->where('public_id', $byPerson)->sole()->added_by_person_id);
        });
    }

    /**
     * A key given the permission to manage hardware.
     */
    private function hardwareKey(): MadeKey
    {
        return $this->key([Permission::AccessHardwareManage]);
    }

    /**
     * Add a reader located nowhere through the API.
     *
     * @param  array<string, string>  $headers  The headers.
     * @return TestResponse<Response>
     */
    private function add(array $headers): TestResponse
    {
        return $this->callOperation('POST', '/api/v1/hardware', ['name' => 'Reader '.substr(hash('sha256', (string) ($headers['Idempotency-Key'] ?? bin2hex(random_bytes(6)))), 0, 8), 'type' => 'reader'], $headers);
    }

    /**
     * Who a piece records as having added it: the person and the key.
     *
     * @param  string  $pieceId  The piece's public id.
     * @return array{0: ?int, 1: ?int}
     */
    private function addersOf(string $pieceId): array
    {
        $piece = $this->stored(Hardware::class)->where('public_id', $pieceId)->sole();

        return [$piece->added_by_person_id, $piece->added_by_integration_key_id];
    }
}
