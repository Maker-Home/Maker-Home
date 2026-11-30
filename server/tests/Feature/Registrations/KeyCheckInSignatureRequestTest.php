<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Enums\Catalogue\Permission;
use App\Enums\Registrations\SignatureRequestStatus;
use App\Models\Registrations\SignatureRequest;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\Registrations\SignatureRequests;
use Illuminate\Support\Facades\DB;
use Tests\Support\IntegrationKeys\KeyActs;
use Tests\Support\IntegrationKeys\KeysAlone;

/**
 * An integration key makes a signature request for a person who waits on the agreement at a check-in
 * (docs/design.md AGR-6, API-22, AUD-1): a key given the permission to check people in makes one for any
 * class, and the request names the key and no person, with the key as its audit entry's actor. A repeat
 * of the same press makes one. The key is given only to a reader who may see integration keys. The request
 * reads open while the key holds the permission, and ended once the key is revoked. A key without the
 * permission is refused. An instructor's request names the instructor, and so does one by a personal token
 * and one by the frontend's key beside a person's token. Until the migration that keeps the key has run,
 * a key is refused and an instructor's press is taken.
 */
final class KeyCheckInSignatureRequestTest extends SignatureRequestsTestCase
{
    use KeyActs;

    /** What making a request for any class asks. */
    private const array TAKING = [Permission::EventsCheckInSignatureRequestCreate, Permission::EventsCheckInTabletCreate, Permission::EventsCheckInTabletDelete, Permission::EventsCheckInTabletView, Permission::EventsEventCheckInCreate, Permission::EventsEventRegistrationSearchView, Permission::EventsEventRosterView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView];

    public function test_a_key_makes_a_code_once_in_its_own_name_and_it_reads_open_until_the_key_is_revoked(): void
    {
        $this->freezeTime();
        $at = $this->arrivedWaiting();
        $made = KeysAlone::make($this->app, $this->people, [...self::TAKING, Permission::SystemIntegrationKeyView]);
        $headers = KeysAlone::headers($made);

        $first = $this->press($at['checkInId'], $headers, $headers['Idempotency-Key'])->assertStatus(201)->assertJsonPath('status', 'open')
            ->assertJsonPath('createdByIntegrationKey.id', $made->key->public_id)->assertJsonPath('createdBy', null);
        $second = $this->press($at['checkInId'], $headers, $headers['Idempotency-Key'])->assertStatus(201);

        $this->assertSame($first->json(), $second->json(), 'The repeat answers the first, its secret among it.');
        $stored = $this->stored(SignatureRequest::class)->where('made_by_integration_key_id', $made->key->id)->sole();
        $this->assertNull($stored->made_by_person_id);
        $this->assertActorIsTheKey($stored->public_id, $made);
        $this->assertSame([$stored->id => SignatureRequestStatus::Open], $this->app->make(SignatureRequests::class)->statusesOf([$stored]));
        $this->callOperation('GET', '/api/v1/events/'.$at['event']->public_id.'/signatureRequests', headers: $at['as'])->assertStatus(200)
            ->assertJsonPath('items.0.id', $stored->public_id)->assertJsonPath('items.0.createdByIntegrationKey.id', $made->key->public_id);
        DB::transaction(function () use ($made): void {
            $this->app->make(IntegrationKeyService::class)->revoke($made->key->fresh() ?? $made->key);
        });
        $this->assertSame([$stored->id => SignatureRequestStatus::Ended], $this->app->make(SignatureRequests::class)->statusesOf([$stored->fresh() ?? $stored]), 'A revoked key lets nobody sign.');
    }

    public function test_a_key_without_the_permission_is_refused_and_an_instructors_request_names_the_instructor(): void
    {
        $this->freezeTime();
        $at = $this->arrivedWaiting();
        $unable = KeysAlone::make($this->app, $this->people, [Permission::EventsEventRosterView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $before = $this->stored(SignatureRequest::class)->count();

        $this->press($at['checkInId'], KeysAlone::headers($unable))->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->assertSame($before, $this->stored(SignatureRequest::class)->count(), 'Nothing is made.');
        $made = $this->press($at['checkInId'], $at['as'])->assertStatus(201);

        $stored = $this->stored(SignatureRequest::class)->where('public_id', (string) $made->json('id'))->sole();
        $this->assertSame([$at['teacher']->id, null], [$stored->made_by_person_id, $stored->made_by_integration_key_id]);
    }

    public function test_a_personal_token_and_the_frontends_key_beside_a_persons_token_each_record_the_person(): void
    {
        $this->freezeTime();
        $at = $this->arrivedWaiting();
        [$holder, $token] = $this->signedInWithPersonalToken(self::TAKING, $this->personWithFactor());
        [$beside, $as] = $this->signedIn(self::TAKING);

        $byToken = $this->press($at['checkInId'], $token)->assertStatus(201);
        $byFrontend = $this->press($at['checkInId'], $this->besideFrontendKey($as))->assertStatus(201);

        $this->assertSame([$holder->id, null], $this->makers((string) $byToken->json('id')));
        $this->assertSame([$beside->id, null], $this->makers((string) $byFrontend->json('id')));
    }

    public function test_while_the_column_is_pending_a_key_is_refused_and_an_instructors_press_is_taken(): void
    {
        $this->freezeTime();
        $at = $this->arrivedWaiting();
        $made = KeysAlone::make($this->app, $this->people, self::TAKING);

        $this->whileColumnPending('signature_requests', 'made_by_integration_key_id', function () use ($at, $made): void {
            $this->press($at['checkInId'], KeysAlone::headers($made))->assertStatus(503)->assertJsonPath('error.code', 'unavailable')
                ->assertJsonPath('error.message', "You can't make signature requests with an integration key until the update finishes.");
            $made = $this->press($at['checkInId'], $at['as'])->assertStatus(201);

            $this->assertSame($at['teacher']->id, $this->stored(SignatureRequest::class)->where('public_id', (string) $made->json('id'))->sole()->made_by_person_id);
        });
    }

    /**
     * Who a request records as having made it: the person and the key.
     *
     * @param  string  $id  The request's public id.
     * @return array{0: ?int, 1: ?int}
     */
    private function makers(string $id): array
    {
        $stored = $this->stored(SignatureRequest::class)->where('public_id', $id)->sole();

        return [$stored->made_by_person_id, $stored->made_by_integration_key_id];
    }
}
