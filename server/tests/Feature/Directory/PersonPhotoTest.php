<?php

declare(strict_types=1);

namespace Tests\Feature\Directory;

use App\Models\Files\StoredFile;
use App\Models\People\PersonPhoto;
use App\Services\People\PersonPhotos;
use Illuminate\Support\Facades\DB;

/**
 * A person's photo through the operations (docs/design.md MEM-13, SEC-17, SEC-62): kept with its type read
 * from its bytes and encrypted, one at a time, the one before removed with it; read back as an attachment
 * nothing may store; removed with its file before its record; refused for a file of another type; and
 * not found for another person, with nothing kept for them.
 */
final class PersonPhotoTest extends DirectoryTestCase
{
    public function test_a_photo_is_kept_by_its_bytes_replaces_the_one_before_and_is_read_back_as_an_attachment_never_stored(): void
    {
        [$person, $as] = $this->signedIn();
        $path = $this->personPath($person, 'photo');
        $this->callOperationWithBody('PUT', $path, self::PNG.random_bytes(900), 'image/gif', $as)->assertStatus(200);
        $picture = self::PNG.random_bytes(2000);

        $kept = $this->callOperationWithBody('PUT', $path, $picture, 'application/octet-stream', $as)->assertStatus(200);

        $this->assertSame(['personId', 'type', 'sizeBytes', 'keptAt'], array_keys((array) $kept->json()));
        $this->assertSame(['png', strlen($picture)], [$kept->json('type'), $kept->json('sizeBytes')], 'Its type is read from its bytes, never from what it is said to be.');
        $photo = $this->stored(PersonPhoto::class)->where('person_id', $person->id)->sole();
        $file = $this->stored(StoredFile::class)->where('purpose', PersonPhotos::PURPOSE)->where('owner_id', $photo->id)->sole();
        $this->assertNotNull($file->encrypted_key, 'A photo replaced leaves one file, kept encrypted.');

        $read = $this->callOperation('GET', $path, headers: $as)->assertStatus(200);
        $this->assertSame($picture, $read->streamedContent());
        $this->assertSame('no-store', $read->headers->get('Cache-Control'));
        $this->assertStringStartsWith('attachment;', (string) $read->headers->get('Content-Disposition'));
        $this->assertSame('nosniff', $read->headers->get('X-Content-Type-Options'));
    }

    public function test_a_file_that_is_no_picture_is_refused_and_so_is_a_field_in_the_query(): void
    {
        [$person, $as] = $this->signedIn();
        $path = $this->personPath($person, 'photo');

        $this->callOperationWithBody('PUT', $path, '%PDF-1.7 not a picture', 'image/png', $as)->assertStatus(422)->assertJsonPath('error.code', 'fileRefused');
        $this->callOperationWithBody('PUT', $path.'?name=me', self::PNG.random_bytes(100), 'image/png', $as)->assertStatus(400)->assertJsonPath('error.fields.name', 'The operation takes no such field.');

        $this->assertSame(0, $this->stored(PersonPhoto::class)->where('person_id', $person->id)->count(), 'A refused picture leaves no photo record.');
        $this->callOperation('GET', $path, headers: $as)->assertStatus(404);
    }

    public function test_another_persons_photo_is_not_found_and_nothing_is_kept_or_removed_for_them(): void
    {
        [, $as] = $this->signedIn();
        $other = $this->people->person();
        $theirs = $this->photo($other);

        $this->callOperation('GET', $this->personPath($other, 'photo'), headers: $as)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->callOperationWithBody('PUT', $this->personPath($other, 'photo'), self::PNG.random_bytes(100), 'image/png', $as)->assertStatus(404);
        $this->callOperation('DELETE', $this->personPath($other, 'photo'), headers: $as)->assertStatus(404);

        $file = $this->app->make(PersonPhotos::class)->fileOf($other);
        $this->assertNotNull($file);
        $this->assertSame(strlen($theirs), $file->size_bytes);
    }

    public function test_a_photo_removed_loses_its_file_and_then_its_record(): void
    {
        [$person, $as] = $this->signedIn();
        $this->photo($person);
        $photo = $this->stored(PersonPhoto::class)->where('person_id', $person->id)->sole();

        $this->callOperation('DELETE', $this->personPath($person, 'photo'), headers: $as)->assertStatus(204);

        $this->assertSame(0, $this->stored(PersonPhoto::class)->whereKey($photo->id)->count());
        $this->assertSame(0, $this->stored(StoredFile::class)->where('purpose', PersonPhotos::PURPOSE)->where('owner_id', $photo->id)->count());
        $this->callOperation('DELETE', $this->personPath($person, 'photo'), headers: $as)->assertStatus(404);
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
}
