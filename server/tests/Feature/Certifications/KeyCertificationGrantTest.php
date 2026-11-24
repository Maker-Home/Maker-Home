<?php

declare(strict_types=1);

namespace Tests\Feature\Certifications;

use App\Enums\Catalogue\Permission;
use App\Models\Certifications\CertificationGrant;
use App\Models\Certifications\CertificationHolding;
use Illuminate\Support\Facades\DB;
use Tests\Support\IntegrationKeys\KeyActs;
use Tests\Support\IntegrationKeys\KeyColumnChecks;
use Tests\Support\IntegrationKeys\KeysAlone;

/**
 * An integration key grants and revokes a certification (docs/design.md CERT-4, CERT-9, API-22, AUD-1): a
 * key given the permissions grants one by hand and revokes a holding, and the grant and the revocation name
 * the key and no person, with the key as the audit entry's actor. A repeat of the grant grants once. The
 * key is given only to a reader who may see integration keys. A key without the permission is refused. A
 * person's grant names the person, and so does one by a personal token and one by the frontend's key beside
 * a person's token. A key's grant is recorded as a key's read of personal data. Until the migration that keeps the key has run, a key is refused and a person's grant is
 * taken.
 */
final class KeyCertificationGrantTest extends CertificationsTestCase
{
    use KeyActs;

    /** What granting and revoking ask, and reading what was done. */
    private const array GRANTING = [Permission::CertificationsCertificationHoldingCreate, Permission::CertificationsCertificationHoldingRevoke, Permission::CertificationsCertificationHoldingView, Permission::CertificationsCertificationView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView];

    public function test_a_key_grants_once_and_revokes_in_its_own_name_and_shows_it_only_to_a_reader_who_may_see_keys(): void
    {
        $this->freezeTime();
        $keeper = $this->keeper();
        $id = $this->certification($keeper['headers']);
        $person = $this->people->person();
        $made = KeysAlone::make($this->app, $this->people, self::GRANTING);
        $headers = KeysAlone::headers($made);

        $first = $this->grant($headers, $person, $id)->assertStatus(200);
        $second = $this->grant($headers, $person, $id)->assertStatus(200);
        $this->assertSame($first->json(), $second->json(), 'The repeat answers the first.');
        $holdingId = (string) $first->json('id');
        $this->callOperationFromRead('POST', '/api/v1/certificationHoldings/'.$holdingId.'/revoke', ['reason' => 'Ran the saw without its guard.'], KeysAlone::headers($made))->assertStatus(200)->assertJsonPath('state', 'revoked');

        $holding = $this->stored(CertificationHolding::class)->where('public_id', $holdingId)->sole();
        $grant = $this->stored(CertificationGrant::class)->where('certification_holding_id', $holding->id)->sole();
        $this->assertSame([null, $made->key->id], [$grant->granted_by_person_id, $grant->granted_by_integration_key_id], 'One grant, in the key\'s name.');
        $this->assertSame([null, $made->key->id], [$holding->revoked_by_person_id, $holding->revoked_by_integration_key_id]);
        $this->assertActorIsTheKey($grant->public_id, $made);
        $this->assertActorIsTheKey($holdingId, $made);
        KeyColumnChecks::assertHeld($this, $this->app, 'certification_grants', $grant->id, 'granted', $person->id);
        KeyColumnChecks::assertHeld($this, $this->app, 'certification_holdings', $holding->id, 'revoked', $person->id);
        $seeing = KeysAlone::make($this->app, $this->people, [...self::GRANTING, Permission::SystemIntegrationKeyView]);
        $this->callOperation('GET', '/api/v1/certificationHoldings/'.$holdingId, headers: KeysAlone::headers($seeing))->assertStatus(200)
            ->assertJsonPath('lastGrant.grantedByIntegrationKeyId', $made->key->public_id)->assertJsonPath('revocation.revokedByIntegrationKeyId', $made->key->public_id)->assertJsonPath('lastGrant.grantedBy', null);
        $this->callOperation('GET', '/api/v1/certificationHoldings/'.$holdingId, headers: $keeper['headers'])->assertStatus(200)
            ->assertJsonMissingPath('lastGrant.grantedByIntegrationKeyId')->assertJsonMissingPath('revocation.revokedByIntegrationKeyId');
    }

    public function test_a_keys_grant_is_recorded_once_as_a_keys_read_of_personal_data(): void
    {
        $this->freezeTime();
        $keeper = $this->keeper();
        $id = $this->certification($keeper['headers']);
        $made = KeysAlone::make($this->app, $this->people, self::GRANTING);

        $this->grant(KeysAlone::headers($made), $this->people->person(), $id)->assertStatus(200);

        $this->assertSame(1, DB::table('audit_entries')->where('type', 'sensitiveRead')->where('action', 'exported')->where('record_type', 'integrationKey')->where('record_public_id', $made->key->public_id)->count());
    }

    public function test_a_key_without_the_permission_is_refused_and_a_persons_grant_names_the_person(): void
    {
        $this->freezeTime();
        $keeper = $this->keeper();
        $id = $this->certification($keeper['headers']);
        $person = $this->people->person();
        $unable = KeysAlone::make($this->app, $this->people, [Permission::CertificationsCertificationHoldingView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);

        $this->grant(KeysAlone::headers($unable), $person, $id)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->assertSame(0, $this->stored(CertificationHolding::class)->where('person_id', $person->id)->count(), 'Nothing is granted.');
        $holdingId = (string) $this->grant($keeper['headers'], $person, $id)->assertStatus(200)->json('id');

        $this->assertSame([$keeper['person']->id, null], $this->granters($holdingId));
    }

    public function test_a_keys_grant_to_a_person_who_does_not_meet_the_requirements_is_refused_and_nothing_is_written(): void
    {
        $this->freezeTime();
        $keeper = $this->keeper();
        $id = $this->certification($keeper['headers'], ['requirements' => [['type' => 'identityCheck']]]);
        $person = $this->people->person();
        $made = KeysAlone::make($this->app, $this->people, self::GRANTING);

        $this->grant(KeysAlone::headers($made), $person, $id)->assertStatus(422)->assertJsonPath('error.code', 'requirementsNotMet');

        $this->assertSame(0, $this->stored(CertificationHolding::class)->where('person_id', $person->id)->count(), 'Nothing is granted.');
    }

    public function test_a_personal_token_and_the_frontends_key_beside_a_persons_token_each_record_the_person(): void
    {
        $this->freezeTime();
        $keeper = $this->keeper($this->personWithFactor());
        $id = $this->certification($keeper['headers']);
        $token = $this->callers->withPersonalToken($keeper['person'])['headers'];

        $byToken = (string) $this->grant($token, $this->people->person(), $id)->assertStatus(200)->json('id');
        $byFrontend = (string) $this->grant($this->besideFrontendKey($keeper['headers']), $this->people->person(), $id)->assertStatus(200)->json('id');

        $this->assertSame([$keeper['person']->id, null], $this->granters($byToken));
        $this->assertSame([$keeper['person']->id, null], $this->granters($byFrontend));
    }

    public function test_while_the_column_is_pending_a_key_is_refused_and_a_persons_grant_is_taken(): void
    {
        $this->freezeTime();
        $keeper = $this->keeper();
        $id = $this->certification($keeper['headers']);
        $made = KeysAlone::make($this->app, $this->people, self::GRANTING);

        $this->whileColumnPending('certification_grants', 'granted_by_integration_key_id', function () use ($keeper, $id, $made): void {
            $refused = $this->people->person();
            $this->grant(KeysAlone::headers($made), $refused, $id)->assertStatus(503)->assertJsonPath('error.code', 'unavailable')
                ->assertJsonPath('error.message', "You can't grant certifications with an integration key until the update finishes.");
            $this->assertSame(0, $this->stored(CertificationHolding::class)->where('person_id', $refused->id)->count());
            $holdingId = (string) $this->grant($keeper['headers'], $this->people->person(), $id)->assertStatus(200)->json('id');
            $holding = $this->stored(CertificationHolding::class)->where('public_id', $holdingId)->sole();
            $this->assertSame($keeper['person']->id, $this->stored(CertificationGrant::class)->where('certification_holding_id', $holding->id)->sole()->granted_by_person_id);
        });
    }

    /**
     * Who the one grant of a holding records as having granted it: the person and the key.
     *
     * @param  string  $holdingId  The holding's public id.
     * @return array{0: ?int, 1: ?int}
     */
    private function granters(string $holdingId): array
    {
        $holding = $this->stored(CertificationHolding::class)->where('public_id', $holdingId)->sole();
        $grant = $this->stored(CertificationGrant::class)->where('certification_holding_id', $holding->id)->sole();

        return [$grant->granted_by_person_id, $grant->granted_by_integration_key_id];
    }
}
