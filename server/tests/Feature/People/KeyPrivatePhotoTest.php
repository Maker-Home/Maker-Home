<?php

declare(strict_types=1);

namespace Tests\Feature\People;

use App\Console\Commands\Test\FrontendCredentials;
use App\Contracts\People\PersonRecords;
use App\Enums\Catalogue\Permission;
use App\Models\People\Person;
use App\Models\People\PersonPrivatePhoto;
use App\Services\Audit\MigrationWindow;
use App\Services\IntegrationKeys\KeyColumns;
use App\Services\People\PersonPrivatePhotos;
use App\Support\IntegrationKeys\MadeKey;
use Database\Fixtures\FrontendFixture;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\IntegrationKeys\KeyColumnChecks;
use Tests\Support\IntegrationKeys\KeysAlone;

/**
 * An integration key sets a person's private photo (docs/design.md MEM-13, API-22, AUD-1): a key given
 * the permission keeps the photo, and the record names the key as who took it and no person, with the key
 * as its audit entry's actor; a photo set again by a person names the person alone. The key is given only
 * to a reader who may see integration keys. A key acts within its maker's authority, so it never sets its
 * maker's own. A key without the permission is refused. A person's photo names the person, and so does one
 * by a personal token and one by the frontend's key beside a person's token. Until the migration that
 * keeps the key has run, a key is refused and a person's photo is taken.
 */
final class KeyPrivatePhotoTest extends PersonProfileTestCase
{
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
    }

    public function test_a_key_sets_a_photo_that_names_the_key_and_a_persons_set_again_names_the_person_alone(): void
    {
        $made = $this->photoKey();
        $person = $this->people->withSignIn();
        [$admin, $as] = $this->signedIn([Permission::MembersPrivatePhotoEdit, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);

        $this->setPhoto($person, KeysAlone::headers($made))->assertStatus(200)->assertHeader('Cache-Control', 'no-store');

        $photo = $this->stored(PersonPrivatePhoto::class)->where('person_id', $person->id)->sole();
        $this->assertSame([null, $made->key->id], [$photo->taken_by_person_id, $photo->taken_by_integration_key_id]);
        $this->assertSame(['integrationKey', $made->key->public_id, null], $this->actorOf($photo->public_id));
        KeyColumnChecks::assertHeld($this, $this->app, 'person_private_photos', $photo->id, 'taken', $admin->id);
        $this->setPhoto($person, $as)->assertStatus(200);
        $again = $this->stored(PersonPrivatePhoto::class)->whereKey($photo->id)->sole();
        $this->assertSame([$admin->id, null], [$again->taken_by_person_id, $again->taken_by_integration_key_id]);
    }

    public function test_the_key_is_given_only_to_a_reader_who_may_see_integration_keys(): void
    {
        $made = $this->photoKey();
        $person = $this->people->withSignIn();
        $this->setPhoto($person, KeysAlone::headers($made))->assertStatus(200);
        [, $seeing] = $this->signedIn([Permission::MembersPrivatePhotoEdit, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::SystemIntegrationKeyView]);
        [, $unseeing] = $this->signedIn([Permission::MembersPrivatePhotoEdit, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);

        $this->read($person, $seeing)->assertJsonPath('privatePhoto.takenBy', null)->assertJsonPath('privatePhoto.takenByIntegrationKey.id', $made->key->public_id);
        $this->read($person, $unseeing)->assertJsonPath('privatePhoto.takenBy', null)->assertJsonPath('privatePhoto.takenByIntegrationKey.id', $made->key->public_id);
    }

    public function test_a_key_never_sets_its_makers_own_photo_and_one_without_the_permission_is_refused(): void
    {
        $made = $this->photoKey();
        $maker = $this->app->make(PersonRecords::class)->find($made->key->made_by_person);
        $this->assertNotNull($maker);
        $unable = KeysAlone::make($this->app, $this->people, [Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $other = $this->people->withSignIn();

        $this->setPhoto($maker, KeysAlone::headers($made))->assertStatus(422)->assertJsonPath('error.code', 'ownRecord');
        $this->setPhoto($other, KeysAlone::headers($unable))->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');

        $this->assertSame(0, $this->stored(PersonPrivatePhoto::class)->whereIn('person_id', [$maker->id, $other->id])->count());
        $this->setPhoto($other, KeysAlone::headers($made))->assertStatus(200);
    }

    public function test_a_person_a_personal_token_and_the_frontends_key_beside_a_persons_token_each_name_the_person(): void
    {
        $permissions = [Permission::MembersPrivatePhotoEdit, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView];
        [$admin, $as] = $this->signedIn($permissions);
        [$owner] = $this->signedIn($permissions);
        [, $token] = $this->signedInWithPersonalToken(person: $owner);
        $given = FrontendCredentials::fresh();
        $this->app->make(FrontendFixture::class)->registered($given->clientId, $given->clientSecret, $given->frontendKey, 'https://frontend-'.bin2hex(random_bytes(4)).'.example.org/signIn/return');
        [$beside, $besideHeaders] = $this->signedIn($permissions);
        $first = $this->people->withSignIn();
        $second = $this->people->withSignIn();
        $third = $this->people->withSignIn();

        $this->setPhoto($first, $as)->assertStatus(200);
        $this->setPhoto($second, $token)->assertStatus(200);
        $this->setPhoto($third, [...$besideHeaders, 'MH-Integration-Key' => $given->frontendKey])->assertStatus(200);

        $this->assertSame([$admin->id, null], $this->takersOf($first));
        $this->assertSame([$owner->id, null], $this->takersOf($second));
        $this->assertSame([$beside->id, null], $this->takersOf($third));
    }

    public function test_while_the_column_is_pending_a_key_is_refused_and_a_persons_photo_is_taken(): void
    {
        $made = $this->photoKey();
        [$admin, $as] = $this->signedIn([Permission::MembersPrivatePhotoEdit, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $person = $this->people->withSignIn();
        $other = $this->people->withSignIn();
        DB::beginTransaction();
        try {
            $this->app->make(MigrationWindow::class)->during(static function (): void {
                DB::statement('ALTER TABLE person_private_photos DROP COLUMN taken_by_integration_key_id');
            });
            $this->app->instance(KeyColumns::class, new KeyColumns($this->app->make(ConnectionResolverInterface::class)));
            $this->app->forgetInstance(PersonPrivatePhotos::class);

            $this->setPhoto($person, KeysAlone::headers($made))->assertStatus(503)->assertJsonPath('error.code', 'unavailable');
            $this->setPhoto($other, $as)->assertStatus(200);

            $this->assertSame(0, $this->stored(PersonPrivatePhoto::class)->where('person_id', $person->id)->count());
            $this->assertSame($admin->id, $this->stored(PersonPrivatePhoto::class)->where('person_id', $other->id)->sole()->taken_by_person_id);
        } finally {
            DB::rollBack();
            $this->app->forgetInstance(KeyColumns::class);
            $this->app->forgetInstance(PersonPrivatePhotos::class);
        }
    }

    /**
     * A key given the permission to set private photos.
     */
    private function photoKey(): MadeKey
    {
        return KeysAlone::make($this->app, $this->people, [Permission::MembersPrivatePhotoEdit, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
    }

    /**
     * Set a person's private photo through the API.
     *
     * @param  Person  $person  The person.
     * @param  array<string, string>  $headers  The headers.
     * @return TestResponse<Response>
     */
    private function setPhoto(Person $person, array $headers): TestResponse
    {
        return $this->callOperationWithBody('PUT', $this->personPath($person, 'privatePhoto'), self::png(4, 4), 'image/png', $this->withTagOf('/api/v1/people/'.$person->public_id, $headers));
    }

    /**
     * Read a person's record as a caller.
     *
     * @param  Person  $person  The person.
     * @param  array<string, string>  $as  The caller's headers.
     * @return TestResponse<Response>
     */
    private function read(Person $person, array $as): TestResponse
    {
        return $this->callOperation('GET', '/api/v1/people/'.$person->public_id, headers: $as)->assertStatus(200);
    }

    /**
     * The actor of a record's newest audit entry: its type, its key and its person.
     *
     * @param  string  $recordId  The record's public id.
     * @return array{0: mixed, 1: mixed, 2: mixed}
     */
    private function actorOf(string $recordId): array
    {
        $entry = DB::table('audit_entries')->where('record_public_id', $recordId)->orderByDesc('sequence')->first();
        $this->assertNotNull($entry);

        return [$entry->actor_type, $entry->actor_integration_key_id, $entry->actor_person_id];
    }

    /**
     * Who a person's photo records as having taken it: the person and the key.
     *
     * @param  Person  $person  The person photographed.
     * @return array{0: ?int, 1: ?int}
     */
    private function takersOf(Person $person): array
    {
        $photo = $this->stored(PersonPrivatePhoto::class)->where('person_id', $person->id)->sole();

        return [$photo->taken_by_person_id, $photo->taken_by_integration_key_id];
    }
}
