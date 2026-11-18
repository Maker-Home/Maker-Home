<?php

declare(strict_types=1);

namespace Tests\Feature\Directory;

use App\Contracts\People\PersonMerger;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Models\Files\StoredFile;
use App\Models\People\Person;
use App\Models\People\PersonOrientationPhoto;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\People\PersonOrientationPhotos;
use App\Services\People\PersonPhotos;
use App\Support\Files\FileRefused;
use App\Support\IntegrationKeys\MadeKey;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;

/**
 * A person's orientation photo through the operations (docs/design.md MEM-13, MEM-18, SEC-10, SEC-17):
 * kept by an admin who holds the permission apart, with a live second factor, of a person whose name they
 * may see, as the photo a person gives is kept, one at a time; never kept by anyone of their own record,
 * whatever they hold, never removed by the person, never kept by a key or with a personal token, and
 * removed by no operation at all; read back by the person, by an admin who looks people up and by a key
 * that may, each key's pull an export, and answered not found,
 * as an id that names nobody, to another member, a household's payer and its other adult and a guardian,
 * and refused to a visitor; and carried by a merge as the photo a person gives is. That an instructor is
 * not given it by the person is the roster's test.
 */
final class OrientationPhotoTest extends DirectoryTestCase
{
    public function test_an_admin_who_holds_the_permission_keeps_and_replaces_it_and_the_person_and_an_admin_read_it_back(): void
    {
        $person = $this->people->withSignIn();
        [, $admin] = $this->signedIn([Permission::MembersOrientationPhotoSet, Permission::MembersPersonView]);
        $path = $this->personPath($person, 'orientationPhoto');
        $this->callOperationWithBody('PUT', $path, self::png(4, 4).random_bytes(700), 'image/png', $admin)->assertStatus(200);
        $picture = self::jpeg(640, 480).random_bytes(900);

        $kept = $this->callOperationWithBody('PUT', $path, $picture, 'application/octet-stream', $admin)->assertStatus(200);

        $this->assertSame(['personId', 'type', 'sizeBytes', 'keptAt'], array_keys((array) $kept->json()));
        $this->assertSame(['jpeg', strlen($picture)], [$kept->json('type'), $kept->json('sizeBytes')]);
        $photo = $this->stored(PersonOrientationPhoto::class)->where('person_id', $person->id)->sole();
        $this->assertNotNull($this->stored(StoredFile::class)->where('purpose', PersonOrientationPhotos::PURPOSE)->where('owner_id', $photo->id)->sole()->encrypted_key, 'A photo replaced leaves one file, kept encrypted.');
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
        $theirs = $this->orientationPhoto($person);
        $this->photo($person);

        // The permission is given through the relationship instructor too, so a caller without it is answered as for a record not there.
        $this->callOperationWithBody('PUT', $this->personPath($person, 'orientationPhoto'), self::png(2, 2), 'image/png', $as)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->assertNotSame(204, $this->callOperation('DELETE', $this->personPath($person, 'orientationPhoto'), headers: $as)->status(), 'No operation removes it.');
        $this->callOperation('DELETE', $this->personPath($person, 'photo'), headers: $as)->assertStatus(204);

        $this->assertSame($theirs, $this->callOperation('GET', $this->personPath($person, 'orientationPhoto'), headers: $as)->assertStatus(200)->streamedContent());
    }

    public function test_nobody_sets_their_own_whatever_they_hold(): void
    {
        [$admin, $as] = $this->signedIn([Permission::MembersOrientationPhotoSet, Permission::MembersPersonView]);

        $this->callOperationWithBody('PUT', $this->personPath($admin, 'orientationPhoto'), self::png(2, 2), 'image/png', $as)->assertStatus(422)->assertJsonPath('error.code', 'ownRecord');

        $this->assertSame(0, $this->stored(PersonOrientationPhoto::class)->where('person_id', $admin->id)->count());
    }

    public function test_keeping_one_asks_a_live_second_factor_and_a_person_whose_name_the_caller_may_see(): void
    {
        $person = $this->people->person();
        $admin = $this->people->withSignIn();
        $this->give($admin, [Permission::MembersOrientationPhotoSet, Permission::MembersPersonView]);
        [, $nameless] = $this->signedIn([Permission::MembersOrientationPhotoSet]);
        $path = $this->personPath($person, 'orientationPhoto');

        $this->callOperationWithBody('PUT', $path, self::png(2, 2), 'image/png', $this->callers->signedIn($admin, secondFactor: false)['headers'])->assertStatus(403)->assertJsonPath('error.code', 'secondFactorNeeded');
        $unknown = $this->callOperationWithBody('PUT', '/api/v1/people/'.$this->unknownId()->value.'/orientationPhoto', self::png(2, 2), 'image/png', $nameless)->assertStatus(404);
        $this->assertSame($unknown->getContent(), $this->callOperationWithBody('PUT', $path, self::png(2, 2), 'image/png', $nameless)->assertStatus(404)->getContent());

        $this->assertSame(0, $this->stored(PersonOrientationPhoto::class)->where('person_id', $person->id)->count());
    }

    public function test_a_key_alone_that_can_look_a_person_up_reads_it_and_leaves_one_export_and_a_personal_token_reads_nobody_elses(): void
    {
        $person = $this->people->person();
        $picture = $this->orientationPhoto($person);
        $maker = $this->people->person();
        $this->give($maker, [Permission::SystemIntegrationKeyManage, Permission::MembersPersonView]);
        $made = DB::transaction(fn (): MadeKey => $this->app->make(IntegrationKeyService::class)->make('Photo key '.$this->unknownId()->value, [Permission::MembersPersonView], null, null, $maker->publicId()));
        $exports = fn (): int => DB::table('audit_entries')->where('type', 'sensitiveRead')->where('action', 'exported')->where('record_type', 'integrationKey')->where('record_public_id', $made->key->public_id)->count();
        $before = $exports();
        [, $personal] = $this->signedIn([Permission::MembersPersonView], TokenScope::PersonalToken);

        $this->assertSame($picture, $this->callOperation('GET', $this->personPath($person, 'orientationPhoto'), headers: ['MH-Integration-Key' => $made->text->text()])->assertStatus(200)->streamedContent());

        $this->assertSame($before + 1, $exports(), 'A key\'s pull of one is one export.');
        $this->assertNotSame(200, $this->callOperation('GET', $this->personPath($person, 'orientationPhoto'), headers: $personal)->status(), 'A personal token carries no role.');
    }

    public function test_no_key_and_no_personal_token_keeps_one(): void
    {
        $person = $this->people->person();
        $maker = $this->people->person();
        $this->give($maker, [Permission::SystemIntegrationKeyManage, Permission::MembersPersonView]);
        $made = DB::transaction(fn (): MadeKey => $this->app->make(IntegrationKeyService::class)->make('Photo key '.$this->unknownId()->value, [Permission::MembersOrientationPhotoSet, Permission::MembersPersonView], null, null, $maker->publicId()));
        [, $personal] = $this->signedIn([Permission::MembersOrientationPhotoSet, Permission::MembersPersonView], TokenScope::PersonalToken);
        $path = $this->personPath($person, 'orientationPhoto');

        $this->assertSame(403, $this->callOperationWithBody('PUT', $path, self::png(2, 2), 'image/png', ['MH-Integration-Key' => $made->text->text()])->status(), 'A key alone never holds a permission for a person only.');
        $this->assertSame(403, $this->callOperationWithBody('PUT', $path, self::png(2, 2), 'image/png', $personal)->status(), 'A personal token is shut out by its scope.');

        $this->assertSame(0, $this->stored(PersonOrientationPhoto::class)->where('person_id', $person->id)->count());
    }

    public function test_another_member_a_payer_another_adult_and_a_guardian_are_answered_as_for_an_id_that_names_nobody(): void
    {
        ['adult' => $adult, 'payer' => $payer] = $this->fixture->family();
        ['guardian' => $guardian, 'minor' => $minor] = $this->people->guardianAndMinor();
        $ofAdult = $this->orientationPhoto($adult);
        $this->orientationPhoto($payer);
        $this->orientationPhoto($minor);
        [, $asOther] = $this->signedIn();
        [, $asPayer] = $this->signedIn(person: $payer);
        [, $asAdult] = $this->signedIn(person: $adult);
        [, $asGuardian] = $this->signedIn(person: $guardian);

        foreach (['another member' => [$asOther, $adult], 'the payer' => [$asPayer, $adult], 'another adult' => [$asAdult, $payer], 'a guardian' => [$asGuardian, $minor]] as $who => [$as, $person]) {
            $unknown = $this->callOperation('GET', '/api/v1/people/'.$this->unknownId()->value.'/orientationPhoto', headers: $as)->assertStatus(404);
            $read = $this->callOperation('GET', $this->personPath($person, 'orientationPhoto'), headers: $as)->assertStatus(404);
            $this->assertSame($unknown->getContent(), $read->getContent(), "{$who} is answered as for an id that names nobody.");
        }
        $this->callOperation('GET', $this->personPath($adult, 'orientationPhoto'))->assertStatus(401);
        $this->assertSame(strlen($ofAdult), $this->app->make(PersonOrientationPhotos::class)->fileOf($adult)?->size_bytes);
    }

    public function test_a_merge_keeps_the_kept_persons_and_moves_the_other_where_the_kept_has_none(): void
    {
        $kept = $this->people->person();
        $merged = $this->people->person();
        $keptPicture = $this->orientationPhoto($kept);
        $this->orientationPhoto($merged);
        $mergedPhoto = $this->stored(PersonOrientationPhoto::class)->where('person_id', $merged->id)->sole();
        $lacking = $this->people->person();
        $giving = $this->people->person();
        $givenPicture = $this->orientationPhoto($giving);

        $this->assertInstanceOf(Person::class, $this->app->make(PersonMerger::class)->merge($kept, $merged));
        $this->assertInstanceOf(Person::class, $this->app->make(PersonMerger::class)->merge($lacking, $giving));

        $photos = $this->app->make(PersonOrientationPhotos::class);
        $this->assertSame(strlen($keptPicture), $photos->fileOf($kept)?->size_bytes, 'The kept person\'s stays.');
        $this->assertSame(0, $this->stored(StoredFile::class)->where('purpose', PersonOrientationPhotos::PURPOSE)->where('owner_id', $mergedPhoto->id)->count(), 'The merged one went with its file.');
        $this->assertSame(strlen($givenPicture), $photos->fileOf($lacking)?->size_bytes, 'Where the kept person had none, the other\'s moved to them.');
        $this->assertSame(0, $this->stored(PersonOrientationPhoto::class)->whereIn('person_id', [$merged->id, $giving->id])->count());
    }

    /**
     * Keep an orientation photo for a person through the service.
     *
     * @param  Person  $person  The person.
     * @return string The photo's bytes.
     */
    private function orientationPhoto(Person $person): string
    {
        $bytes = self::png(5, 4).random_bytes(1200);
        $file = new \SplTempFileObject;
        $file->fwrite($bytes);
        $file->rewind();
        $kept = DB::transaction(fn (): StoredFile|FileRefused|Refusal => $this->app->make(PersonOrientationPhotos::class)->put($person, $file));
        $this->assertInstanceOf(StoredFile::class, $kept);

        return $bytes;
    }
}
