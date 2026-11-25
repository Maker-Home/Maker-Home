<?php

declare(strict_types=1);

namespace Tests\Feature\People;

use App\Enums\Catalogue\Permission;
use App\Http\Middleware\LimitRequestSize;
use App\Models\Files\StoredFile;
use App\Models\People\Person;
use App\Models\People\PersonPhoto;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\People\PersonPhotos;
use App\Support\IntegrationKeys\MadeKey;
use Illuminate\Support\Facades\DB;

/**
 * A person's photo through the operations (docs/design.md MEM-13, SEC-17, SEC-62, AUD-2, REP-7): kept with
 * its type read from its bytes and its width and height from its own header, encrypted, one at a time,
 * the one before removed with it; read back as an attachment nothing may store, by whoever sees the
 * person's profile and nobody else; removed with its file before its record; refused for a file of
 * another type, too large, too wide or with no header to read; and refused for another person, with
 * nothing kept for them. A key's pull of a photo is one export, and a role's read of another person's
 * photo one sensitive read.
 */
final class PersonPhotoTest extends PersonProfileTestCase
{
    public function test_a_photo_is_kept_by_its_bytes_replaces_the_one_before_and_is_read_back_as_an_attachment_never_stored(): void
    {
        [$person, $as] = $this->signedIn();
        $path = $this->personPath($person, 'photo');
        $this->callOperationWithBody('PUT', $path, self::png(4, 4).random_bytes(900), 'image/gif', $this->withTagOf('/api/v1/people/'.$person->public_id, $as))->assertStatus(200);
        $picture = self::png(6, 3).random_bytes(2000);

        $kept = $this->callOperationWithBody('PUT', $path, $picture, 'application/octet-stream', $this->withTagOf('/api/v1/people/'.$person->public_id, $as))->assertStatus(200);

        $kept->assertJsonPath('id', $person->public_id)->assertJsonPath('hasPhoto', true);
        $this->assertSame($this->callOperation('GET', '/api/v1/people/'.$person->public_id, headers: $as)->json('etag'), $kept->json('etag'), 'The person is answered with the tag their read now gives.');
        $photo = $this->stored(PersonPhoto::class)->where('person_id', $person->id)->sole();
        $file = $this->stored(StoredFile::class)->where('purpose', PersonPhotos::PURPOSE)->where('owner_id', $photo->id)->sole();
        $this->assertSame(['png', strlen($picture)], [$file->file_type->value, $file->size_bytes], 'Its type is read from its bytes, never from what it is said to be.');
        $this->assertNotNull($file->encrypted_key, 'A photo replaced leaves one file, kept encrypted.');

        $read = $this->callOperation('GET', $path, headers: $as)->assertStatus(200);
        $this->assertSame($picture, $read->streamedContent());
        $this->assertSame('no-store', $read->headers->get('Cache-Control'));
        $this->assertStringStartsWith('attachment;', (string) $read->headers->get('Content-Disposition'));
        $this->assertSame('nosniff', $read->headers->get('X-Content-Type-Options'));
    }

    public function test_a_jpeg_and_a_webp_are_kept_and_a_gif_is_refused(): void
    {
        [$person, $as] = $this->signedIn();
        $path = $this->personPath($person, 'photo');

        $this->callOperationWithBody('PUT', $path, self::jpeg(640, 480), 'image/jpeg', $this->withTagOf('/api/v1/people/'.$person->public_id, $as))->assertStatus(200);
        $this->assertSame('jpeg', $this->keptType($person));
        $this->callOperationWithBody('PUT', $path, self::webp(480, 640), 'image/webp', $this->withTagOf('/api/v1/people/'.$person->public_id, $as))->assertStatus(200);
        $this->assertSame('webp', $this->keptType($person));
        $gif = 'GIF89a'.pack('vv', 2, 2)."\x80\0\0\0\0\0\xFF\xFF\xFF,\0\0\0\0\x02\0\x02\0\0\x02\x02D\x01\0;";
        $this->callOperationWithBody('PUT', $path, $gif, 'image/gif', $this->withTagOf('/api/v1/people/'.$person->public_id, $as))->assertStatus(422)->assertJsonPath('error.code', 'fileRefused');

        $this->assertSame('webp', $this->app->make(PersonPhotos::class)->fileOf($person)?->file_type->value, 'A refused picture leaves the photo kept before.');
    }

    public function test_a_picture_one_byte_over_the_largest_or_wider_or_taller_than_taken_or_with_no_size_in_its_header_is_refused(): void
    {
        [$person, $as] = $this->signedIn();
        $path = $this->personPath($person, 'photo');
        $head = self::png(2, 2);
        $largest = $head.str_repeat("\xA5", max(0, PersonPhotos::MAX_BYTES - strlen($head)));
        $over = $largest."\xA5";

        $this->callOperationWithBody('PUT', $path, $over, 'image/png', $this->withTagOf('/api/v1/people/'.$person->public_id, $as))->assertStatus(422)->assertJsonPath('error.code', 'fileRefused');
        foreach ([[PersonPhotos::MAX_WIDTH + 1, 10], [10, PersonPhotos::MAX_HEIGHT + 1]] as [$width, $height]) {
            $this->callOperationWithBody('PUT', $path, self::png($width, $height), 'image/png', $this->withTagOf('/api/v1/people/'.$person->public_id, $as))->assertStatus(422)->assertJsonPath('error.code', 'fileRefused');
            $this->callOperationWithBody('PUT', $path, self::jpeg($width, $height), 'image/jpeg', $this->withTagOf('/api/v1/people/'.$person->public_id, $as))->assertStatus(422)->assertJsonPath('error.code', 'fileRefused');
        }
        $this->callOperationWithBody('PUT', $path, self::PNG.random_bytes(500), 'image/png', $this->withTagOf('/api/v1/people/'.$person->public_id, $as))->assertStatus(422)->assertJsonPath('error.code', 'fileRefused');
        $this->callOperationWithBody('PUT', $path, "\xFF\xD8\xFF\xE0".random_bytes(500), 'image/jpeg', $this->withTagOf('/api/v1/people/'.$person->public_id, $as))->assertStatus(422)->assertJsonPath('error.code', 'fileRefused');
        $this->assertSame(0, $this->stored(PersonPhoto::class)->where('person_id', $person->id)->count(), 'A refused picture leaves no photo record.');

        $this->callOperationWithBody('PUT', $path, $largest, 'image/png', $this->withTagOf('/api/v1/people/'.$person->public_id, $as))->assertStatus(200);
        $this->assertSame(PersonPhotos::MAX_BYTES, $this->keptFile($person)->size_bytes);
        $this->callOperationWithBody('PUT', $path, self::png(PersonPhotos::MAX_WIDTH, PersonPhotos::MAX_HEIGHT), 'image/png', $this->withTagOf('/api/v1/people/'.$person->public_id, $as))->assertStatus(200);
    }

    public function test_a_body_past_what_one_request_carries_is_too_large_and_keeps_nothing(): void
    {
        [$person, $as] = $this->signedIn();
        $this->settings->set(LimitRequestSize::SETTING, 4000);

        $this->callOperationWithBody('PUT', $this->personPath($person, 'photo'), self::png(3, 3).random_bytes(5000), 'image/png', $this->withTagOf('/api/v1/people/'.$person->public_id, $as))->assertStatus(413)->assertJsonPath('error.code', 'requestTooLarge');

        $this->assertSame(0, $this->stored(PersonPhoto::class)->where('person_id', $person->id)->count());
    }

    public function test_a_file_that_is_no_picture_is_refused_and_so_is_a_field_in_the_query(): void
    {
        [$person, $as] = $this->signedIn();
        $path = $this->personPath($person, 'photo');

        $this->callOperationWithBody('PUT', $path, '%PDF-1.7 not a picture', 'image/png', $this->withTagOf('/api/v1/people/'.$person->public_id, $as))->assertStatus(422)->assertJsonPath('error.code', 'fileRefused');
        $this->callOperationWithBody('PUT', $path.'?name=me', self::png(2, 2), 'image/png', $as)->assertStatus(400)->assertJsonPath('error.fields.name', 'The operation takes no such field.');

        $this->assertSame(0, $this->stored(PersonPhoto::class)->where('person_id', $person->id)->count(), 'A refused picture leaves no photo record.');
        $this->callOperation('GET', $path, headers: $as)->assertStatus(404);
    }

    public function test_another_persons_photo_is_refused_and_nothing_is_kept_or_removed_for_them(): void
    {
        [, $as] = $this->signedIn();
        $other = $this->people->person();
        $theirs = $this->photo($other);

        $this->callOperation('GET', $this->personPath($other, 'photo'), headers: $as)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperationWithBody('PUT', $this->personPath($other, 'photo'), self::png(2, 2), 'image/png', $this->withTagOf('/api/v1/people/'.$other->public_id, $as))->assertStatus(403);
        $this->callOperation('DELETE', $this->personPath($other, 'photo'), headers: $this->withTagOf('/api/v1/people/'.$other->public_id, $as))->assertStatus(403);

        $this->assertTheirs($other, $theirs);
    }

    public function test_a_payer_another_adult_and_a_person_under_18_on_the_account_are_not_given_a_photo_nor_change_one(): void
    {
        ['adult' => $adult, 'minor' => $minor, 'payer' => $payer] = $this->fixture->family();
        $ofPayer = $this->photo($payer);
        $ofAdult = $this->photo($adult);
        [, $asPayer] = $this->signedIn(person: $payer);
        [, $asAdult] = $this->signedIn(person: $adult);
        [, $asMinor] = $this->signedIn(person: $minor);

        foreach (['the payer' => [$asPayer, $adult, $ofAdult], 'another adult' => [$asAdult, $payer, $ofPayer], 'a person under 18' => [$asMinor, $adult, $ofAdult]] as $who => [$as, $person, $theirs]) {
            $unknown = $this->callOperation('GET', '/api/v1/people/'.$this->unknownId()->value.'/photo', headers: $as);
            $read = $this->callOperation('GET', $this->personPath($person, 'photo'), headers: $as)->assertStatus(403);
            $this->assertSame($unknown->getContent(), $read->getContent(), "{$who} is answered as for an id that names nobody.");
            $this->callOperationWithBody('PUT', $this->personPath($person, 'photo'), self::png(2, 2), 'image/png', $this->withTagOf('/api/v1/people/'.$person->public_id, $as))->assertStatus(403);
            $this->callOperation('DELETE', $this->personPath($person, 'photo'), headers: $this->withTagOf('/api/v1/people/'.$person->public_id, $as))->assertStatus(403);
            $this->assertTheirs($person, $theirs);
        }
    }

    public function test_a_guardian_keeps_reads_and_removes_a_childs_photo(): void
    {
        ['guardian' => $guardian, 'minor' => $minor] = $this->people->guardianAndMinor();
        [, $as] = $this->signedIn(person: $guardian);
        $path = $this->personPath($minor, 'photo');
        $picture = self::png(5, 5);

        $this->callOperationWithBody('PUT', $path, $picture, 'image/png', $this->withTagOf('/api/v1/people/'.$minor->public_id, $as))->assertStatus(200);
        $this->assertSame($picture, $this->callOperation('GET', $path, headers: $as)->assertStatus(200)->streamedContent());
        $this->callOperation('DELETE', $path, headers: $this->withTagOf('/api/v1/people/'.$minor->public_id, $as))->assertStatus(200)->assertJsonPath('hasPhoto', false);

        $this->assertSame(0, $this->stored(PersonPhoto::class)->where('person_id', $minor->id)->count());
    }

    public function test_a_role_that_can_look_a_person_up_is_given_their_photo_with_a_sensitive_read(): void
    {
        $person = $this->people->person();
        $picture = $this->photo($person);
        [, $admin] = $this->signedIn([Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        [, $asOwn] = $this->signedIn(person: $person);

        $this->assertSame(0, $this->sensitiveReads($person->public_id));
        $this->assertSame($picture, $this->callOperation('GET', $this->personPath($person, 'photo'), headers: $admin)->assertStatus(200)->streamedContent());
        $this->assertSame(1, $this->sensitiveReads($person->public_id), 'A role\'s read of another person\'s photo is one sensitive read.');
        $this->callOperation('GET', $this->personPath($person, 'photo'), headers: $asOwn)->assertStatus(200);
        $this->assertSame(1, $this->sensitiveReads($person->public_id), 'A person\'s read of their own photo is none.');
    }

    public function test_a_key_alone_that_can_look_a_person_up_reads_a_photo_and_leaves_one_export(): void
    {
        $person = $this->people->person();
        $picture = $this->photo($person);
        $reader = $this->key([Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $before = $this->exports($reader['id']);

        $this->assertSame($picture, $this->callOperation('GET', $this->personPath($person, 'photo'), headers: $reader['headers'])->assertStatus(200)->streamedContent());

        $this->assertSame($before + 1, $this->exports($reader['id']), 'A key\'s pull of a photo is one export.');
    }

    public function test_a_photo_removed_loses_its_file_and_then_its_record(): void
    {
        [$person, $as] = $this->signedIn();
        $this->photo($person);
        $photo = $this->stored(PersonPhoto::class)->where('person_id', $person->id)->sole();

        $this->callOperation('DELETE', $this->personPath($person, 'photo'), headers: $this->withTagOf('/api/v1/people/'.$person->public_id, $as))->assertStatus(200)->assertJsonPath('hasPhoto', false);

        $this->assertSame(0, $this->stored(PersonPhoto::class)->whereKey($photo->id)->count());
        $this->assertSame(0, $this->stored(StoredFile::class)->where('purpose', PersonPhotos::PURPOSE)->where('owner_id', $photo->id)->count());
        $this->callOperation('DELETE', $this->personPath($person, 'photo'), headers: $this->withTagOf('/api/v1/people/'.$person->public_id, $as))->assertStatus(404);
        $this->callOperation('GET', $this->personPath($person, 'photo'), headers: $as)->assertStatus(404);
    }

    public function test_a_photo_record_that_still_holds_its_file_is_never_deleted_by_itself(): void
    {
        $person = $this->people->person();
        $this->photo($person);
        $photo = $this->stored(PersonPhoto::class)->where('person_id', $person->id)->sole();

        $this->assertThrows(static fn (): ?bool => DB::transaction(static fn (): ?bool => $photo->delete()), \LogicException::class);

        $this->assertSame(1, $this->stored(PersonPhoto::class)->whereKey($photo->id)->count());
    }

    /**
     * Assert that a person's photo is the one they kept, untouched.
     *
     * @param  Person  $person  The person.
     * @param  string  $theirs  Their photo's bytes.
     */
    private function assertTheirs(Person $person, string $theirs): void
    {
        $file = $this->app->make(PersonPhotos::class)->fileOf($person);
        $this->assertNotNull($file);
        $this->assertSame(strlen($theirs), $file->size_bytes);
    }

    /**
     * An integration key given these permissions, made by a person who holds them, with the header that
     * presents it.
     *
     * @param  list<Permission>  $permissions  What it is given.
     * @return array{id: string, headers: array<string, string>}
     */
    private function key(array $permissions): array
    {
        $maker = $this->people->person();
        $this->give($maker, [Permission::SystemIntegrationKeyCreate, Permission::SystemIntegrationKeyDelete, Permission::SystemIntegrationKeyEdit, Permission::SystemIntegrationKeyReplace, ...$permissions]);
        $made = DB::transaction(fn (): MadeKey => $this->app->make(IntegrationKeyService::class)->make('Photo key '.$this->unknownId()->value, $permissions, null, null, $maker->publicId()));

        return ['id' => $made->key->public_id, 'headers' => ['MH-Integration-Key' => $made->text->text()]];
    }

    /**
     * How many exports the trail records of a key.
     *
     * @param  string  $keyId  The key's id.
     */
    private function exports(string $keyId): int
    {
        return DB::table('audit_entries')->where('type', 'sensitiveRead')->where('action', 'exported')->where('record_type', 'integrationKey')->where('record_public_id', $keyId)->count();
    }

    /**
     * How many sensitive reads of a person the trail records of reading their photo.
     *
     * @param  string  $personId  The person's id.
     */
    private function sensitiveReads(string $personId): int
    {
        return DB::table('audit_entries')->where('type', 'sensitiveRead')->where('record_public_id', $personId)->where('operation_id', 'readPersonPhoto')->count();
    }

    /**
     * The file of the photo a person gave.
     *
     * @param  Person  $person  The person.
     */
    private function keptFile(Person $person): StoredFile
    {
        $photo = $this->stored(PersonPhoto::class)->where('person_id', $person->id)->sole();

        return $this->stored(StoredFile::class)->where('purpose', PersonPhotos::PURPOSE)->where('owner_id', $photo->id)->sole();
    }

    /**
     * The type the photo a person gave was kept as, read from its bytes.
     *
     * @param  Person  $person  The person.
     */
    private function keptType(Person $person): string
    {
        return $this->keptFile($person)->file_type->value;
    }
}
