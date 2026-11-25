<?php

declare(strict_types=1);

namespace Tests\Feature\Courses;

use App\Enums\Catalogue\Permission;
use App\Enums\Courses\RosterScope;
use App\Models\Files\StoredFile;
use App\Models\People\Person;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\IntegrationKeys\KeyGrantRules;
use App\Services\People\PersonPhotos;
use App\Services\People\PersonPrivatePhotos;
use App\Services\Registrations\Registrations;
use App\Support\ActedBy;
use App\Support\Api\RecordTag;
use App\Support\Files\FileRefused;
use App\Support\IntegrationKeys\MadeKey;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;
use Tests\Support\Files\LocalStorageInTest;
use Tests\Support\IntegrationKeys\KeysAlone;

/**
 * What an instructor reads of a student by the relationship `student` alone (docs/design.md EVT-1,
 * PRM-15, MEM-13, SEC-10): the person's id, display name, whether they gave a photo and the record of
 * their private photo, and nothing else of the member roll; the legal name only to a caller who may
 * record their ID check; both photos. A person who is no student is refused. The relationship holds only
 * while the second factor is live, for a personal token of the instructor too, and never for a key the
 * instructor made. The clock stands still in each test.
 */
final class StudentReadsTest extends StudentsTestCase
{
    use LocalStorageInTest;

    /** The fields of a person given by the relationship alone, read alone. */
    private const array READ_ALONE = ['courseFields', 'displayName', 'etag', 'hasPhoto', 'id', 'nameFields', 'photoKeptAt', 'privatePhoto'];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
        $this->useLocalStorageRoot();
        $this->placeLocalStorage();
    }

    public function test_a_students_read_gives_the_four_fields_and_the_legal_name_only_with_the_id_check_permission(): void
    {
        [$instructor, $student] = $this->taughtStudent();
        $this->privatePhoto($student);

        $read = $this->readPerson($student, $this->live($instructor))->assertStatus(200)->assertHeader('Cache-Control', 'no-store')->json();
        $this->assertIsArray($read);
        $keys = array_keys($read);
        sort($keys);
        $this->assertSame(self::READ_ALONE, $keys, 'Nothing else of the member roll.');
        $this->assertSame([$student->public_id, $student->display_name], [$read['id'], $read['displayName']]);
        $this->assertNotNull($read['privatePhoto'], 'The record of the private photo.');
        $this->assertSame((new RecordTag)->tag(array_diff_key($read, ['etag' => true, 'courseFields' => true]), false), $read['etag'], 'The tag is made from the fields the instructor is given and from no other but the course\'s fields, worked out at each read.');

        $this->give($instructor, [Permission::MembersIdentityCheckCreate]);
        $withCheck = $this->readPerson($student, $this->live($instructor))->assertStatus(200);

        $withCheck->assertJsonPath('legalName', $student->legal_name);
        $this->assertNotSame($read['etag'], $withCheck->json('etag'), 'A field given beyond the class moves the tag of the caller given it.');
        $this->assertArrayNotHasKey('email', (array) $withCheck->json(), 'The rest of the profile stays out.');
    }

    public function test_a_person_who_is_no_student_is_refused(): void
    {
        [$instructor] = $this->taughtStudent();
        $other = $this->member(null);

        $this->readPerson($other, $this->live($instructor))->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
    }

    public function test_without_the_second_factor_live_a_students_read_is_refused_as_an_instructors_is(): void
    {
        [$instructor, $student] = $this->taughtStudent();

        $this->readPerson($student, $this->notLive($instructor))->assertStatus(403)->assertJsonPath('error.code', 'secondFactorNeeded');
    }

    public function test_a_personal_token_of_the_instructor_reads_the_student_and_a_key_they_made_reaches_none(): void
    {
        [$instructor, $student] = $this->taughtStudent();
        $this->give($instructor, [Permission::SystemIntegrationKeyCreate, Permission::SystemIntegrationKeyDelete, Permission::SystemIntegrationKeyEdit, Permission::SystemIntegrationKeyReplace]);
        $this->assertInstanceOf(Refusal::class, $this->app->make(KeyGrantRules::class)->typeForNamedMaker($instructor, [Permission::MembersPersonView, Permission::MembersPersonIdentify, Permission::MembersPersonListView], null), 'Teaching a student gives the instructor nothing to give a key.');
        $made = DB::transaction(fn (): MadeKey => $this->app->make(IntegrationKeyService::class)->make('Key '.bin2hex(random_bytes(6)), [Permission::SystemIntegrationKeyCreate, Permission::SystemIntegrationKeyDelete, Permission::SystemIntegrationKeyEdit, Permission::SystemIntegrationKeyReplace], null, null, $instructor->publicId()));

        $this->readPerson($student, $this->personalToken($instructor))->assertStatus(200)->assertJsonPath('id', $student->public_id);
        $this->assertNotSame(200, $this->readPerson($student, KeysAlone::headers($made))->getStatusCode(), 'No relationship holds for a key.');
        $this->assertNotSame(200, $this->callOperation('GET', '/api/v1/people', headers: KeysAlone::headers($made))->getStatusCode());
    }

    public function test_an_instructor_is_given_both_photos_of_a_student_and_neither_of_anyone_else(): void
    {
        [$instructor, $student] = $this->taughtStudent();
        $other = $this->member(null);
        $privatePhoto = $this->privatePhoto($student);
        $given = $this->givenPhoto($student);
        $this->privatePhoto($other);
        $this->givenPhoto($other);
        $as = $this->live($instructor);

        $this->assertSame($privatePhoto, $this->callOperation('GET', '/api/v1/people/'.$student->public_id.'/privatePhoto', headers: $as)->assertStatus(200)->streamedContent());
        $this->assertSame($given, $this->callOperation('GET', '/api/v1/people/'.$student->public_id.'/photo', headers: $as)->assertStatus(200)->streamedContent());
        $this->callOperation('GET', '/api/v1/people/'.$other->public_id.'/privatePhoto', headers: $as)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('GET', '/api/v1/people/'.$other->public_id.'/photo', headers: $as)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
    }

    public function test_each_photo_read_is_recorded_naming_the_course_and_a_canceled_registrant_is_reached_by_neither(): void
    {
        [$event, $course] = $this->scopedClass(RosterScope::Registered);
        $instructor = $this->member(null);
        $this->teach($event, [$instructor]);
        $student = $this->member(null);
        $this->registered($event, $student);
        $gone = $this->member(null);
        $canceled = $this->registered($event, $gone);
        $this->assertNotInstanceOf(Refusal::class, $this->app->make(Registrations::class)->cancel($canceled, ActedBy::person($gone), false, 'Cannot come.'));
        foreach ([$student, $gone] as $person) {
            $this->privatePhoto($person);
            $this->givenPhoto($person);
        }
        $as = $this->live($instructor);
        $readings = static fn (): array => DB::table('audit_entries')->where('record_public_id', $student->public_id)->where('type', 'sensitiveRead')->orderBy('id')->pluck('changes')->all();
        $before = count($readings());

        foreach (['privatePhoto', 'photo'] as $photo) {
            $this->callOperation('GET', '/api/v1/people/'.$student->public_id.'/'.$photo, headers: $as)->assertStatus(200);
        }

        $recorded = array_slice($readings(), $before);
        $this->assertCount(2, $recorded, 'Each photo read is recorded, as for any other reader who reaches it beyond a relationship.');
        foreach ($recorded as $changes) {
            $this->assertStringContainsString('throughCourses', (string) $changes);
            $this->assertStringContainsString($course->public_id, (string) $changes, 'It names the course the student was reached through.');
        }
        foreach (['privatePhoto', 'photo'] as $photo) {
            $this->callOperation('GET', '/api/v1/people/'.$gone->public_id.'/'.$photo, headers: $as)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        }
        $this->readPerson($gone, $as)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
    }

    /**
     * An instructor of a class, a member who holds no role, and a person registered for it.
     *
     * @return array{0: Person, 1: Person}
     */
    private function taughtStudent(): array
    {
        [$event] = $this->scopedClass(RosterScope::Registered);
        $instructor = $this->member(null);
        $this->teach($event, [$instructor]);
        $student = $this->member(null);
        $this->registered($event, $student);

        return [$instructor, $student];
    }

    /**
     * Keep a private photo for a person.
     *
     * @param  Person  $person  The person.
     * @return string Its bytes.
     */
    private function privatePhoto(Person $person): string
    {
        return $this->kept(fn (\SplFileObject $file): StoredFile|FileRefused|Refusal => $this->app->make(PersonPrivatePhotos::class)->put($person, $file));
    }

    /**
     * Keep the photo a person gives.
     *
     * @param  Person  $person  The person.
     * @return string Its bytes.
     */
    private function givenPhoto(Person $person): string
    {
        return $this->kept(fn (\SplFileObject $file): StoredFile|FileRefused|Refusal => $this->app->make(PersonPhotos::class)->put($person, $file));
    }

    /**
     * Keep a small PNG picture of bytes of its own.
     *
     * @param  \Closure(\SplFileObject): (StoredFile|FileRefused|Refusal)  $keep  How it is kept.
     * @return string Its bytes.
     */
    private function kept(\Closure $keep): string
    {
        $chunk = static fn (string $type, string $data): string => pack('N', strlen($data)).$type.$data.pack('N', crc32($type.$data));
        $bytes = "\x89PNG\r\n\x1A\n".$chunk('IHDR', pack('NNCCCCC', 2, 2, 8, 2, 0, 0, 0)).$chunk('IDAT', (string) gzcompress(str_repeat("\0".str_repeat("\xFF\x80\x00", 2), 2))).$chunk('IEND', '').random_bytes(600);
        $file = new \SplTempFileObject;
        $file->fwrite($bytes);
        $file->rewind();
        $this->assertInstanceOf(StoredFile::class, DB::transaction(static fn (): StoredFile|FileRefused|Refusal => $keep($file)));

        return $bytes;
    }
}
