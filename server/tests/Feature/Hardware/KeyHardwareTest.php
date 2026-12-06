<?php

declare(strict_types=1);

namespace Tests\Feature\Hardware;

use App\Enums\Catalogue\Permission;
use App\Models\Hardware\Hardware;
use App\Support\IntegrationKeys\MadeKey;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\IntegrationKeys\KeyActsTestCase;
use Tests\Support\IntegrationKeys\KeyColumnChecks;
use Tests\Support\IntegrationKeys\KeysAlone;

/**
 * An integration key adds hardware (docs/design.md HW-3, API-22, AUD-1): a key given the permission to manage
 * hardware adds a piece, once for a repeat with the same idempotency key, and the piece names the key as who
 * added it, and no person, with the key as its audit entry's actor. The key is given only to a reader who may
 * see integration keys.
 */
final class KeyHardwareTest extends KeyActsTestCase
{
    public function test_a_key_adds_a_piece_once_and_it_names_the_key_and_no_person(): void
    {
        $made = $this->hardwareKey();
        $headers = KeysAlone::headers($made);

        $first = $this->add($headers)->assertStatus(201)->assertHeader('Cache-Control', 'no-store')->assertJsonPath('addedBy', null);
        $second = $this->add($headers)->assertStatus(201);

        $this->assertSame($first->json(), $second->json(), 'The repeat answers the first.');
        $piece = $this->stored(Hardware::class)->where('public_id', $first->json('id'))->sole();
        $this->assertSame([null, $made->key->id], [$piece->added_by_person_id, $piece->added_by_integration_key_id]);
        $this->assertSame(1, $this->stored(Hardware::class)->where('added_by_integration_key_id', $made->key->id)->count());
        $this->assertActorIsTheKey($piece->public_id, $made);
        $maker = $this->makerOf($made);
        KeyColumnChecks::assertHeld($this, $this->app, 'hardware', $piece->id, 'added', $maker->id);
    }

    public function test_the_key_that_added_a_piece_is_given_only_to_a_reader_who_may_see_integration_keys(): void
    {
        $made = $this->hardwareKey();
        $pieceId = (string) $this->add(KeysAlone::headers($made))->assertStatus(201)->json('id');
        [, $seeing] = $this->signedIn([Permission::AccessHardwareView, Permission::AccessHardwareReleaseView, Permission::SystemIntegrationKeyView]);
        [, $unseeing] = $this->signedIn([Permission::AccessHardwareView, Permission::AccessHardwareReleaseView]);

        $this->callOperation('GET', '/api/v1/hardware/'.$pieceId, headers: $seeing)->assertStatus(200)
            ->assertJsonPath('addedBy', null)->assertJsonPath('addedByIntegrationKey.id', $made->key->public_id);
        $this->callOperation('GET', '/api/v1/hardware/'.$pieceId, headers: $unseeing)->assertStatus(200)
            ->assertJsonPath('addedBy', null)->assertJsonPath('addedByIntegrationKey.id', $made->key->public_id);
    }

    /**
     * A key given the permission to manage hardware.
     */
    private function hardwareKey(): MadeKey
    {
        return $this->key([Permission::AccessHardwareCreate, Permission::AccessHardwareDelete, Permission::AccessHardwareEdit, Permission::AccessHardwareInstallRelease, Permission::AccessHardwareReleaseEdit, Permission::AccessHardwareReleaseDelete, Permission::AccessHardwareView]);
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
}
