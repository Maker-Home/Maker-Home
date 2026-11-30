<?php

declare(strict_types=1);

namespace Tests\Feature\Hardware;

use App\Enums\Catalogue\Permission;
use App\Models\Hardware\Hardware;
use App\Services\Hardware\HardwareAnswers;
use App\Services\Hardware\HardwareService;
use App\Support\IntegrationKeys\MadeKey;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\IntegrationKeys\KeyActsTestCase;
use Tests\Support\IntegrationKeys\KeyColumnChecks;
use Tests\Support\IntegrationKeys\KeysAlone;

/**
 * An integration key adds hardware (docs/design.md HW-3, API-22, AUD-1): a key given the permission to
 * manage hardware adds a piece, once for a repeat with the same idempotency key, and the piece names the
 * key as who added it, and no person, with the key as its audit entry's actor. The key is given only to a
 * reader who may see integration keys. A key without the permission is refused. A person's piece names the person,
 * and so does one added by a personal token and one by the frontend's key beside a person's token. Until
 * the migration that keeps the key has run, a key is refused and a person's piece is taken.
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

    public function test_a_key_without_the_permission_is_refused_and_nothing_is_added(): void
    {
        $made = $this->key([Permission::AccessHardwareView, Permission::AccessHardwareReleaseView]);
        $before = $this->stored(Hardware::class)->count();

        $this->add(KeysAlone::headers($made))->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');

        $this->assertSame($before, $this->stored(Hardware::class)->count());
    }

    public function test_a_person_a_personal_token_and_the_frontends_key_beside_a_persons_token_each_name_the_person(): void
    {
        [$admin, $as] = $this->signedIn([Permission::AccessHardwareCreate, Permission::AccessHardwareDelete, Permission::AccessHardwareEdit, Permission::AccessHardwareEndDemonstration, Permission::AccessHardwareInstallRelease, Permission::AccessHardwareStartDemonstration, Permission::AccessHardwareReleaseEdit, Permission::AccessHardwareReleaseDelete, Permission::AccessHardwareView]);
        [$owner, $token] = $this->withPersonalToken([Permission::AccessHardwareCreate, Permission::AccessHardwareDelete, Permission::AccessHardwareEdit, Permission::AccessHardwareEndDemonstration, Permission::AccessHardwareInstallRelease, Permission::AccessHardwareStartDemonstration, Permission::AccessHardwareReleaseEdit, Permission::AccessHardwareReleaseDelete, Permission::AccessHardwareView]);
        [$beside, $besideHeaders] = $this->besideFrontendKey([Permission::AccessHardwareCreate, Permission::AccessHardwareDelete, Permission::AccessHardwareEdit, Permission::AccessHardwareEndDemonstration, Permission::AccessHardwareInstallRelease, Permission::AccessHardwareStartDemonstration, Permission::AccessHardwareReleaseEdit, Permission::AccessHardwareReleaseDelete, Permission::AccessHardwareView]);

        $byPerson = (string) $this->add($as)->assertStatus(201)->assertJsonPath('addedBy.id', $admin->public_id)->json('id');
        $byToken = (string) $this->add($token)->assertStatus(201)->json('id');
        $byFrontend = (string) $this->add($besideHeaders)->assertStatus(201)->json('id');

        $this->assertSame([$admin->id, null], $this->addersOf($byPerson));
        $this->assertSame([$owner->id, null], $this->addersOf($byToken));
        $this->assertSame([$beside->id, null], $this->addersOf($byFrontend));
    }

    public function test_while_the_column_is_pending_a_key_is_refused_and_a_persons_piece_is_taken(): void
    {
        $made = $this->hardwareKey();
        [$admin, $as] = $this->signedIn([Permission::AccessHardwareCreate, Permission::AccessHardwareDelete, Permission::AccessHardwareEdit, Permission::AccessHardwareEndDemonstration, Permission::AccessHardwareInstallRelease, Permission::AccessHardwareStartDemonstration, Permission::AccessHardwareReleaseEdit, Permission::AccessHardwareReleaseDelete, Permission::AccessHardwareView]);

        $this->whileColumnIsPending('hardware', 'added_by_integration_key_id', [HardwareService::class, HardwareAnswers::class], function () use ($made, $as, $admin): void {
            $this->assertUnavailable($this->add(KeysAlone::headers($made)));
            $byPerson = (string) $this->add($as)->assertStatus(201)->json('id');

            $this->assertSame($admin->id, $this->stored(Hardware::class)->where('public_id', $byPerson)->sole()->added_by_person_id);
        });
    }

    /**
     * A key given the permission to manage hardware.
     */
    private function hardwareKey(): MadeKey
    {
        return $this->key([Permission::AccessHardwareCreate, Permission::AccessHardwareDelete, Permission::AccessHardwareEdit, Permission::AccessHardwareEndDemonstration, Permission::AccessHardwareInstallRelease, Permission::AccessHardwareStartDemonstration, Permission::AccessHardwareReleaseEdit, Permission::AccessHardwareReleaseDelete, Permission::AccessHardwareView]);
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
