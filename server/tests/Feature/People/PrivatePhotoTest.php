<?php

declare(strict_types=1);

namespace Tests\Feature\People;

use App\Contracts\People\PersonMerger;
use App\Enums\Catalogue\Permission;
use App\Models\Files\StoredFile;
use App\Models\People\Person;
use App\Models\People\PersonPrivatePhoto;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\IntegrationKeys\KeyGrantRules;
use App\Services\People\PersonPhotos;
use App\Services\People\PersonPrivatePhotos;
use App\Support\Files\FileRefused;
use App\Support\IntegrationKeys\MadeKey;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;

/**
 * A person's private photo through the operations (docs/design.md MEM-13, MEM-18, SEC-10, SEC-17):
 * kept by an admin who holds the permission apart, with a live second factor, of a person whose name they
 * may see, as the photo a person gives is kept, one at a time; never kept by anyone of their own record,
 * whatever they hold, never removed by the person, never kept by a key or with a personal token, and
 * removed by no operation at all; read back by the person, by an admin who looks people up and by a key
 * that may, each key's pull an export, and answered not found,
 * as an id that names nobody, to another member, a household's payer and its other adult and a guardian,
 * and refused to a visitor; and carried by a merge as the photo a person gives is. That an instructor is
 * not given it by the person is the roster's test.
 */
final class PrivatePhotoTest extends PersonProfileTestCase
{
    public function test_an_admin_who_holds_the_permission_keeps_and_replaces_it_and_the_person_and_an_admin_read_it_back(): void
    {
        $person = $this->people->withSignIn();
        [, $admin] = $this->signedIn([Permission::MembersPrivatePhotoEdit, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $path = $this->personPath($person, 'privatePhoto');
        $this->callOperationWithBody('PUT', $path, self::png(4, 4).random_bytes(700), 'image/png', $this->withTagOf('/api/v1/people/'.$person->public_id, $admin))->assertStatus(200);
        $picture = self::jpeg(640, 480).random_bytes(900);

        $kept = $this->callOperationWithBody('PUT', $path, $picture, 'application/octet-stream', $this->withTagOf('/api/v1/people/'.$person->public_id, $admin))->assertStatus(200);

        $kept->assertJsonPath('id', $person->public_id);
        $this->assertNotNull($kept->json('privatePhoto'), 'The person is answered with their private photo on record.');
        $photo = $this->stored(PersonPrivatePhoto::class)->where('person_id', $person->id)->sole();
        $file = $this->stored(StoredFile::class)->where('purpose', PersonPrivatePhotos::PURPOSE)->where('owner_id', $photo->id)->sole();
        $this->assertSame(['jpeg', strlen($picture)], [$file->file_type->value, $file->size_bytes]);
        $this->assertNotNull($file->encrypted_key, 'A photo replaced leaves one file, kept encrypted.');
        [, $asOwn] = $this->signedIn(person: $person);
        foreach (['the person' => $asOwn, 'an admin' => $admin] as $who => $as) {
            $read = $this->callOperation('GET', $path, headers: $as)->assertStatus(200);
            $this->assertSame($picture, $read->streamedContent(), "{$who} is given it.");
            $this->assertSame('no-store', $read->headers->get('Cache-Control'));
        }
        $this->assertNull($this->app->make(PersonPhotos::class)->fileOf($person), 'It is no photo the person gave.');
    }

    public function test_the_person_neither_keeps_nor_removes_their_own_and_removing_the_photo_they_gave_leaves_it(): void
    {
        [$person, $as] = $this->signedIn();
        $theirs = $this->privatePhoto($person);
        $this->photo($person);

        $this->callOperationWithBody('PUT', $this->personPath($person, 'privatePhoto'), self::png(2, 2), 'image/png', $this->withTagOf('/api/v1/people/'.$person->public_id, $as))->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->assertNotSame(204, $this->callOperation('DELETE', $this->personPath($person, 'privatePhoto'), headers: $as)->status(), 'No operation removes it.');
        $this->callOperation('DELETE', $this->personPath($person, 'photo'), headers: $this->withTagOf('/api/v1/people/'.$person->public_id, $as))->assertStatus(200);

        $this->assertSame($theirs, $this->callOperation('GET', $this->personPath($person, 'privatePhoto'), headers: $as)->assertStatus(200)->streamedContent());
    }

    public function test_nobody_sets_their_own_whatever_they_hold(): void
    {
        [$admin, $as] = $this->signedIn([Permission::MembersPrivatePhotoEdit, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);

        $this->callOperationWithBody('PUT', $this->personPath($admin, 'privatePhoto'), self::png(2, 2), 'image/png', $this->withTagOf('/api/v1/people/'.$admin->public_id, $as))->assertStatus(422)->assertJsonPath('error.code', 'ownRecord');

        $this->assertSame(0, $this->stored(PersonPrivatePhoto::class)->where('person_id', $admin->id)->count());
    }

    public function test_keeping_one_asks_a_live_second_factor_and_a_person_whose_name_the_caller_may_see(): void
    {
        $person = $this->people->person();
        $admin = $this->people->withSignIn();
        $this->give($admin, [Permission::MembersPrivatePhotoEdit, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        [, $nameless] = $this->signedIn([Permission::MembersPrivatePhotoEdit]);
        $path = $this->personPath($person, 'privatePhoto');

        $this->callOperationWithBody('PUT', $path, self::png(2, 2), 'image/png', $this->withTagOf('/api/v1/people/'.$person->public_id, $this->callers->signedIn($admin, secondFactor: false)['headers']))->assertStatus(403)->assertJsonPath('error.code', 'secondFactorNeeded');
        $unknown = $this->callOperationWithBody('PUT', '/api/v1/people/'.$this->unknownId()->value.'/privatePhoto', self::png(2, 2), 'image/png', $nameless)->assertStatus(404);
        $this->assertSame($unknown->getContent(), $this->callOperationWithBody('PUT', $path, self::png(2, 2), 'image/png', $this->withTagOf('/api/v1/people/'.$person->public_id, $nameless))->assertStatus(404)->getContent());

        $this->assertSame(0, $this->stored(PersonPrivatePhoto::class)->where('person_id', $person->id)->count());
    }

    public function test_a_key_alone_that_can_look_a_person_up_reads_it_and_leaves_one_export_and_a_personal_token_reads_nobody_elses(): void
    {
        $person = $this->people->person();
        $picture = $this->privatePhoto($person);
        $maker = $this->people->person();
        $this->give($maker, [Permission::SystemIntegrationKeyCreate, Permission::SystemIntegrationKeyDelete, Permission::SystemIntegrationKeyEdit, Permission::SystemIntegrationKeyReplace, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $made = DB::transaction(fn (): MadeKey => $this->app->make(IntegrationKeyService::class)->make('Photo key '.$this->unknownId()->value, [Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView], null, null, $maker->publicId()));
        $exports = fn (): int => DB::table('audit_entries')->where('type', 'sensitiveRead')->where('action', 'exported')->where('record_type', 'integrationKey')->where('record_public_id', $made->key->public_id)->count();
        $before = $exports();
        [, $personal] = $this->signedInWithPersonalToken([Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);

        $this->assertSame($picture, $this->callOperation('GET', $this->personPath($person, 'privatePhoto'), headers: ['MH-Integration-Key' => $made->text->text()])->assertStatus(200)->streamedContent());

        $this->assertSame($before + 1, $exports(), 'A key\'s pull of one is one export.');
        $this->assertNotSame(200, $this->callOperation('GET', $this->personPath($person, 'privatePhoto'), headers: $personal)->status(), 'A personal token carries no role.');
    }

    public function test_no_key_and_no_personal_token_keeps_one(): void
    {
        $person = $this->people->person();
        $maker = $this->people->person();
        $this->give($maker, [Permission::SystemIntegrationKeyCreate, Permission::SystemIntegrationKeyDelete, Permission::SystemIntegrationKeyEdit, Permission::SystemIntegrationKeyReplace, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $made = DB::transaction(fn (): MadeKey => $this->app->make(IntegrationKeyService::class)->make('Photo key '.$this->unknownId()->value, [Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView], null, null, $maker->publicId()));
        $this->assertInstanceOf(Refusal::class, $this->app->make(KeyGrantRules::class)->typeForNamedMaker($maker, [Permission::MembersPrivatePhotoEdit, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView], null), 'A maker gives a key only what the maker holds.');
        [, $personal] = $this->signedInWithPersonalToken([Permission::MembersPrivatePhotoEdit, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $path = $this->personPath($person, 'privatePhoto');

        $this->assertSame(403, $this->callOperationWithBody('PUT', $path, self::png(2, 2), 'image/png', $this->withTagOf('/api/v1/people/'.$person->public_id, ['MH-Integration-Key' => $made->text->text()]))->status(), 'A key that was not given the permission sets none.');
        $this->assertSame(403, $this->callOperationWithBody('PUT', $path, self::png(2, 2), 'image/png', $this->withTagOf('/api/v1/people/'.$person->public_id, $personal))->status(), 'A personal token is shut out by its scope.');

        $this->assertSame(0, $this->stored(PersonPrivatePhoto::class)->where('person_id', $person->id)->count());
    }

    public function test_another_member_a_payer_another_adult_and_a_guardian_are_answered_as_for_an_id_that_names_nobody(): void
    {
        ['adult' => $adult, 'payer' => $payer] = $this->fixture->family();
        ['guardian' => $guardian, 'minor' => $minor] = $this->people->guardianAndMinor();
        $ofAdult = $this->privatePhoto($adult);
        $this->privatePhoto($payer);
        $this->privatePhoto($minor);
        [, $asOther] = $this->signedIn();
        [, $asPayer] = $this->signedIn(person: $payer);
        [, $asAdult] = $this->signedIn(person: $adult);
        [, $asGuardian] = $this->signedIn(person: $guardian);

        foreach (['another member' => [$asOther, $adult], 'the payer' => [$asPayer, $adult], 'another adult' => [$asAdult, $payer], 'a guardian' => [$asGuardian, $minor]] as $who => [$as, $person]) {
            $unknown = $this->callOperation('GET', '/api/v1/people/'.$this->unknownId()->value.'/privatePhoto', headers: $as)->assertStatus(404);
            $read = $this->callOperation('GET', $this->personPath($person, 'privatePhoto'), headers: $as)->assertStatus(404);
            $this->assertSame($unknown->getContent(), $read->getContent(), "{$who} is answered as for an id that names nobody.");
        }
        $this->callOperation('GET', $this->personPath($adult, 'privatePhoto'))->assertStatus(401);
        $this->assertSame(strlen($ofAdult), $this->app->make(PersonPrivatePhotos::class)->fileOf($adult)?->size_bytes);
    }

    public function test_a_merge_keeps_the_kept_persons_and_moves_the_other_where_the_kept_has_none(): void
    {
        $kept = $this->people->person();
        $merged = $this->people->person();
        $keptPicture = $this->privatePhoto($kept);
        $this->privatePhoto($merged);
        $mergedPhoto = $this->stored(PersonPrivatePhoto::class)->where('person_id', $merged->id)->sole();
        $lacking = $this->people->person();
        $giving = $this->people->person();
        $givenPicture = $this->privatePhoto($giving);

        $this->assertInstanceOf(Person::class, $this->app->make(PersonMerger::class)->merge($kept, $merged));
        $this->assertInstanceOf(Person::class, $this->app->make(PersonMerger::class)->merge($lacking, $giving));

        $photos = $this->app->make(PersonPrivatePhotos::class);
        $this->assertSame(strlen($keptPicture), $photos->fileOf($kept)?->size_bytes, 'The kept person\'s stays.');
        $this->assertSame(0, $this->stored(StoredFile::class)->where('purpose', PersonPrivatePhotos::PURPOSE)->where('owner_id', $mergedPhoto->id)->count(), 'The merged one went with its file.');
        $this->assertSame(strlen($givenPicture), $photos->fileOf($lacking)?->size_bytes, 'Where the kept person had none, the other\'s moved to them.');
        $this->assertSame(0, $this->stored(PersonPrivatePhoto::class)->whereIn('person_id', [$merged->id, $giving->id])->count());
    }

    /**
     * Keep a private photo for a person through the service.
     *
     * @param  Person  $person  The person.
     * @return string The photo's bytes.
     */
    private function privatePhoto(Person $person): string
    {
        $bytes = self::png(5, 4).random_bytes(1200);
        $file = new \SplTempFileObject;
        $file->fwrite($bytes);
        $file->rewind();
        $kept = DB::transaction(fn (): StoredFile|FileRefused|Refusal => $this->app->make(PersonPrivatePhotos::class)->put($person, $file));
        $this->assertInstanceOf(StoredFile::class, $kept);

        return $bytes;
    }
}
