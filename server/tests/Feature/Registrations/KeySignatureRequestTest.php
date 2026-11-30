<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Enums\Catalogue\Permission;
use App\Enums\Registrations\SignatureRequestStatus;
use App\Models\Registrations\SignatureRequest;
use App\Services\Audit\MigrationWindow;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\IntegrationKeys\KeyColumns;
use App\Services\Registrations\SignatureRequests;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Support\Facades\DB;
use Tests\Support\IntegrationKeys\KeyColumnChecks;
use Tests\Support\IntegrationKeys\KeysAlone;

/**
 * An integration key makes a signature request for a person (docs/design.md MEM-22, AGR-6, API-22,
 * AUD-1): a key given the permission to record paper forms shows a code or emails the link as an admin
 * does, and the request names the key as who made it and no person, with the key as its audit entry's
 * actor. A repeat of the same press makes one. The key is given only to a reader who may see integration
 * keys. The request stays open while the key still holds the permission, so the person signs through it,
 * and ends once the key is revoked. A key without the permission is refused, and nothing is made. Until the
 * migration that keeps the key has run, a key is refused and an admin's press is taken.
 */
final class KeySignatureRequestTest extends PersonSignatureRequestsTestCase
{
    public function test_a_key_makes_a_code_and_a_link_named_as_their_maker_once_and_the_person_signs(): void
    {
        $this->freezeTime();
        $person = $this->people->withSignIn();
        $made = KeysAlone::make($this->app, $this->people, [Permission::MembersAgreementSignatureEdit, Permission::MembersPaperSignatureCreate, Permission::MembersSignatureRequestCreate, Permission::MembersSignatureRequestView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::SystemIntegrationKeyView]);
        $headers = KeysAlone::headers($made);
        $key = 'key-press-'.$this->unknownId()->value;

        $first = $this->pressFor($person, $headers, key: $key)->assertStatus(201)->assertHeader('Cache-Control', 'no-store')->assertJsonPath('status', 'open')
            ->assertJsonPath('createdBy', null)->assertJsonPath('createdByIntegrationKey.id', $made->key->public_id);
        $repeat = $this->pressFor($person, $headers, key: $key)->assertStatus(201);
        $this->assertSame([$first->json('id'), $first->json('secret')], [$repeat->json('id'), $repeat->json('secret')], 'The repeat answers the first.');
        $this->emailFor($person, $headers)->assertStatus(201)->assertJsonPath('delivery', 'email')->assertJsonPath('createdByIntegrationKey.id', $made->key->public_id);

        $this->assertSame(2, $this->stored(SignatureRequest::class)->where('person_id', $person->id)->count());
        $stored = $this->storedRequest($first);
        $this->assertSame([null, $made->key->id], [$stored->made_by_person_id, $stored->made_by_integration_key_id]);
        $entry = DB::table('audit_entries')->where('record_public_id', $stored->public_id)->orderBy('sequence')->first();
        $this->assertNotNull($entry);
        $this->assertSame(['integrationKey', $made->key->public_id, null], [$entry->actor_type, $entry->actor_integration_key_id, $entry->actor_person_id]);
        KeyColumnChecks::assertHeld($this, $this->app, 'signature_requests', $stored->id, 'made', $person->id);
        $this->signFor($first)->assertStatus(200)->assertJsonPath('status', 'signed');
    }

    public function test_the_key_is_given_only_to_a_reader_who_may_see_keys_and_the_request_ends_once_the_key_is_revoked(): void
    {
        $this->freezeTime();
        $person = $this->people->withSignIn();
        $made = KeysAlone::make($this->app, $this->people, [Permission::MembersAgreementSignatureEdit, Permission::MembersPaperSignatureCreate, Permission::MembersSignatureRequestCreate, Permission::MembersSignatureRequestView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $unable = KeysAlone::make($this->app, $this->people, [Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);

        $this->pressFor($person, KeysAlone::headers($unable))->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->assertSame(0, $this->stored(SignatureRequest::class)->where('person_id', $person->id)->count(), 'Nothing refused is made.');
        $first = $this->pressFor($person, KeysAlone::headers($made))->assertStatus(201)->assertJsonPath('createdBy', null)->assertJsonPath('createdByIntegrationKey.id', $made->key->public_id);
        $stored = $this->storedRequest($first);
        $this->assertSame([$stored->id => SignatureRequestStatus::Open], $this->app->make(SignatureRequests::class)->statusesOf([$stored]));

        $keys = $this->app->make(IntegrationKeyService::class);
        DB::transaction(static function () use ($keys, $made): void {
            $keys->revoke($made->key);
        });

        $this->assertSame([$stored->id => SignatureRequestStatus::Ended], $this->app->make(SignatureRequests::class)->statusesOf([$stored]), 'A revoked key lets nobody sign.');
    }

    public function test_while_the_column_is_pending_a_key_is_refused_and_an_admins_press_is_taken(): void
    {
        $this->freezeTime();
        ['admin' => $admin, 'as' => $as, 'person' => $person] = $this->onboarding();
        $made = KeysAlone::make($this->app, $this->people, [Permission::MembersAgreementSignatureEdit, Permission::MembersPaperSignatureCreate, Permission::MembersSignatureRequestCreate, Permission::MembersSignatureRequestView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        DB::beginTransaction();
        try {
            $this->app->make(MigrationWindow::class)->during(static function (): void {
                DB::statement('ALTER TABLE signature_requests DROP COLUMN made_by_integration_key_id');
            });
            $this->app->instance(KeyColumns::class, new KeyColumns($this->app->make(ConnectionResolverInterface::class)));

            $this->pressFor($person, KeysAlone::headers($made))->assertStatus(503)->assertJsonPath('error.code', 'unavailable')
                ->assertJsonPath('error.message', "You can't make signature requests with an integration key until the update finishes.");
            $made = $this->pressFor($person, $as)->assertStatus(201)->assertJsonPath('createdBy.id', $admin->public_id);
            $this->assertSame($admin->id, $this->storedRequest($made)->made_by_person_id);
        } finally {
            DB::rollBack();
        }
    }
}
