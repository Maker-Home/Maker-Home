<?php

declare(strict_types=1);

namespace Tests\Feature\Permissions;

use App\Contracts\People\ContactDetailsCharge;
use App\Contracts\SignIn\SignInSessions;
use App\Enums\Catalogue\HoldingLimitType;
use App\Enums\Catalogue\Permission;
use App\Enums\Courses\InstructorEditableField;
use App\Enums\IdentityChecks\IdentityDocumentType;
use App\Enums\SignIn\SignInFactor;
use App\Models\Courses\Course;
use App\Models\Events\Event;
use App\Models\Files\StoredFile;
use App\Models\People\Person;
use App\Models\People\PersonPrivatePhoto;
use App\Models\Registrations\Registration;
use App\Services\Courses\CourseEditableFields;
use App\Services\Courses\CourseInstructors;
use App\Services\Events\EventInstructors;
use App\Services\IdentityChecks\IdentityChecks;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\People\LegalNameLocks;
use App\Services\People\PersonPhotos;
use App\Services\People\PersonPrivatePhotos;
use App\Support\ActedBy;
use App\Support\Courses\EditableFieldItem;
use App\Support\Files\FileRefused;
use App\Support\IntegrationKeys\MadeKey;
use App\Support\Permissions\HoldingLimit;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Registrations\RegistrationsTestCase;
use Tests\Support\Files\LocalStorageInTest;
use Tests\Support\People\ChargedPeople;
use Tests\Support\Roles\GivesPermissions;

/**
 * A private photo, a legal name and a date of birth: the limits the code keeps below the permission step
 * (docs/design.md MEM-13, MEM-18, PRM-10, PRM-7, MIG-25). No permission reaches past them: each refusal is
 * held for a caller given All permissions and for one given every permission a role can hold, and on a
 * key's maker's record for a key given every permission. Three tests hold what the code allows, so that no
 * change makes it stricter. And the private photo's own class, `privatePhoto`: the person sees their own, a
 * caller sees anyone's only by the permission to see a private photo, and a roster gives the private photo
 * to an instructor of the class and to such a caller, and to any other reader the photo the person gave.
 */
final class PrivateDetailsTest extends RegistrationsTestCase
{
    use GivesPermissions;
    use LocalStorageInTest;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->useLocalStorageRoot();
        $this->placeLocalStorage();
    }

    public function test_nobody_sets_their_own_private_photo(): void
    {
        foreach ($this->mighty() as $who => [$self, $as]) {
            $this->setPrivatePhoto($self, $as)->assertStatus(422)->assertJsonPath('error.code', 'ownRecord');
            $this->assertSame(0, $this->stored(PersonPrivatePhoto::class)->where('person_id', $self->id)->count(), $who);
        }
    }

    public function test_nobody_changes_their_own_date_of_birth(): void
    {
        foreach ($this->mighty() as $who => [$self, $as]) {
            $before = $this->fresh($self)->date_of_birth;
            $this->dateOfBirth($self, $as)->assertStatus(422)->assertJsonPath('error.code', 'ownRecord');
            $this->assertEquals($before, $this->fresh($self)->date_of_birth, $who);
        }
    }

    public function test_nobody_saves_their_own_age(): void
    {
        foreach ($this->mighty() as [$self, $as]) {
            $this->statedAge($self, $as)->assertStatus(422)->assertJsonPath('error.code', 'ownRecord');
        }
    }

    public function test_nobody_sets_their_own_date_of_birth_through_a_course_they_teach_and_take(): void
    {
        foreach ($this->mighty() as $who => [$self, $as]) {
            [$course, $event] = $this->courseListing([InstructorEditableField::DateOfBirth]);
            $this->teach($event, [$self]);
            $this->registrations->byAdmin($event, $self, $this->people->person());
            $student = $this->people->person();
            $this->registrations->byAdmin($event, $student, $this->people->person());

            $this->courseFields($self, $course, $as)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')
                ->assertJsonPath('error.message', 'You can only set the fields your course lists, for the people you teach in it.');
            $this->courseFields($student, $course, $as)->assertStatus(200);
            $this->assertNotEquals($this->fresh($student)->date_of_birth, $this->fresh($self)->date_of_birth, $who);
        }
    }

    public function test_a_legal_name_an_id_check_accepted_is_not_changed_by_the_general_change_by_anyone(): void
    {
        $locked = $this->people->person();
        $this->checked($locked);
        foreach ($this->mighty() as [, $as]) {
            $this->generalChange($locked, ['legalName' => 'Not By Anyone'], $as)->assertStatus(422)->assertJsonPath('error.code', 'legalNameLocked');
        }
        $this->assertNotSame('Not By Anyone', $this->fresh($locked)->legal_name);
    }

    public function test_nobody_corrects_their_own_locked_legal_name(): void
    {
        foreach ($this->mighty() as [$self, $as]) {
            $this->checked($self);
            $this->legalName($self, $as)->assertStatus(422)->assertJsonPath('error.code', 'ownRecord');
            $this->assertNotSame('Changed Name', $this->fresh($self)->legal_name);
        }
    }

    public function test_nobody_records_their_own_id_check(): void
    {
        foreach ($this->mighty() as [$self, $as]) {
            $this->identityCheck($self, $as)->assertStatus(422)->assertJsonPath('error.code', 'ownRecord');
            $this->assertFalse($this->app->make(LegalNameLocks::class)->isLocked($this->fresh($self)));
        }
    }

    public function test_a_key_given_every_permission_is_refused_each_limit_on_its_makers_record(): void
    {
        [$maker] = $this->holding(self::everyPermissionARoleCanBeGiven());
        $key = $this->keyOf($maker);

        $this->setPrivatePhoto($maker, $key)->assertStatus(422)->assertJsonPath('error.code', 'ownRecord');
        $this->dateOfBirth($maker, $key)->assertStatus(422)->assertJsonPath('error.code', 'ownRecord');
        $this->statedAge($maker, $key)->assertStatus(422)->assertJsonPath('error.code', 'ownRecord');
        $this->identityCheck($maker, $key)->assertStatus(422)->assertJsonPath('error.code', 'ownRecord');
        $this->checked($maker);
        $this->legalName($maker, $key)->assertStatus(422)->assertJsonPath('error.code', 'ownRecord');
    }

    public function test_while_the_import_source_is_in_charge_no_date_of_birth_saved_age_or_legal_name_changes(): void
    {
        $charged = $this->people->person();
        [$course, $event] = $this->courseListing([InstructorEditableField::DateOfBirth]);
        $this->registrations->byAdmin($event, $charged, $this->people->person());
        $this->inCharge($charged);
        foreach ($this->mighty() as [$self, $as]) {
            $this->teach($event, [$self]);
            $this->generalChange($charged, ['legalName' => 'Not While Imported'], $as)->assertStatus(422)->assertJsonPath('error.code', 'inChargeElsewhere');
            $this->statedAge($charged, $as)->assertStatus(422)->assertJsonPath('error.code', 'inChargeElsewhere');
            $this->dateOfBirth($charged, $as)->assertStatus(422)->assertJsonPath('error.code', 'inChargeElsewhere');
            $this->legalName($charged, $as)->assertStatus(422)->assertJsonPath('error.code', 'inChargeElsewhere');
            $this->courseFields($charged, $course, $as)->assertStatus(422)->assertJsonPath('error.code', 'inChargeElsewhere');
        }
        $this->assertEquals($charged->date_of_birth, $this->fresh($charged)->date_of_birth);
        $this->assertSame($charged->legal_name, $this->fresh($charged)->legal_name);
    }

    public function test_a_merge_never_joins_two_records_holding_different_dates_of_birth(): void
    {
        foreach ($this->mighty() as [, $as]) {
            [$kept, $merged] = [$this->people->person(30), $this->people->person(31)];
            $this->merge($kept, $merged, $as)->assertStatus(409)->assertJsonPath('error.code', 'dateOfBirthConflict');
            $this->assertNull($this->fresh($merged)->merged_into_person_id);
        }
    }

    public function test_a_merge_never_joins_two_records_whose_names_differ_where_the_one_merged_away_is_locked(): void
    {
        foreach ($this->mighty() as [, $as]) {
            [$kept, $merged] = [$this->people->person(), $this->people->person()];
            $this->checked($merged);
            $this->merge($kept, $merged, $as)->assertStatus(409)->assertJsonPath('error.code', 'legalNameConflict');
            $this->assertNull($this->fresh($merged)->merged_into_person_id);
        }
    }

    public function test_a_guardian_a_payer_and_another_adult_of_the_household_are_never_given_a_private_photo(): void
    {
        ['payer' => $payer, 'adult' => $adult, 'minor' => $minor] = $this->people->household();
        ['guardian' => $guardian, 'minor' => $ward] = $this->people->guardianAndMinor();
        $this->privatePhoto($minor);
        $this->privatePhoto($ward);
        $allBut = array_values(array_filter(self::everyPermissionARoleCanBeGiven(), static fn (Permission $permission): bool => $permission !== Permission::MembersPrivatePhotoView));

        foreach ([[$payer, $minor], [$adult, $minor], [$guardian, $ward]] as [$related, $whose]) {
            [, $as] = $this->holding($allBut, $related);
            $this->readPrivatePhoto($whose, $as)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        }
    }

    public function test_a_guardian_a_payer_and_another_adult_of_the_household_neither_see_nor_set_a_private_photo_by_their_relationship(): void
    {
        ['payer' => $payer, 'adult' => $adult, 'minor' => $minor] = $this->people->household();
        ['guardian' => $guardian, 'minor' => $ward] = $this->people->guardianAndMinor();
        $this->privatePhoto($minor);
        $this->privatePhoto($ward);

        foreach ([[$payer, $minor], [$adult, $minor], [$guardian, $ward]] as [$related, $whose]) {
            [, $as] = $this->holding([], $related);
            $before = $this->stored(PersonPrivatePhoto::class)->where('person_id', $whose->id)->count();
            $this->readPrivatePhoto($whose, $as)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
            $this->callOperation('GET', '/api/v1/people/'.$whose->public_id, headers: $as)->assertStatus(200)->assertJsonMissingPath('privatePhoto');
            $this->assertContains($this->setPrivatePhoto($whose, $as)->status(), [403, 404]);
            $this->assertSame($before, $this->stored(PersonPrivatePhoto::class)->where('person_id', $whose->id)->count());
        }
    }

    public function test_a_locked_legal_name_is_not_changed_by_the_person_or_their_guardian(): void
    {
        ['guardian' => $guardian, 'minor' => $ward] = $this->people->guardianAndMinor();
        $this->checked($ward);
        [, $asGuardian] = $this->holding([], $guardian);
        $this->generalChange($ward, ['legalName' => 'Not By A Guardian'], $asGuardian)->assertStatus(422)->assertJsonPath('error.code', 'legalNameLocked');

        $self = $this->people->withSignIn();
        $this->checked($self);
        [, $asSelf] = $this->holding([], $self);
        $this->generalChange($self, ['legalName' => 'Not By Themselves'], $asSelf)->assertStatus(422)->assertJsonPath('error.code', 'legalNameLocked');
        $this->assertNotSame('Not By A Guardian', $this->fresh($ward)->legal_name);
        $this->assertNotSame('Not By Themselves', $this->fresh($self)->legal_name);
    }

    public function test_a_private_photo_is_set_while_the_import_source_is_in_charge(): void
    {
        $charged = $this->people->person();
        $this->inCharge($charged);
        [, $as] = $this->holding([Permission::MembersPersonView, Permission::MembersPrivatePhotoEdit]);

        $this->setPrivatePhoto($charged, $as)->assertStatus(200);
        $this->assertSame(1, $this->stored(PersonPrivatePhoto::class)->where('person_id', $charged->id)->count());
    }

    public function test_an_id_check_is_recorded_while_the_import_source_is_in_charge_and_writes_and_locks_the_name(): void
    {
        $charged = $this->people->person();
        $this->inCharge($charged);
        [, $as] = $this->holding([Permission::MembersPersonView, Permission::MembersIdentityCheckCreate]);

        $this->callOperation('POST', '/api/v1/people/'.$charged->public_id.'/identityChecks', ['documentType' => 'passport', 'legalName' => 'Name On The Passport'], $as)->assertStatus(201);
        $this->assertSame('Name On The Passport', $this->fresh($charged)->legal_name);
        $this->assertTrue($this->app->make(LegalNameLocks::class)->isLocked($this->fresh($charged)));
    }

    public function test_two_records_whose_names_differ_are_merged_where_the_one_merged_away_is_not_locked(): void
    {
        [$kept, $merged] = [$this->people->person(), $this->people->person()];
        $this->checked($kept);
        [, $as] = $this->holding(self::everyPermissionARoleCanBeGiven());

        $this->merge($kept, $merged, $as)->assertStatus(200);
        $this->assertSame($kept->id, $this->fresh($merged)->merged_into_person_id);
    }

    public function test_the_person_reads_their_own_private_photo_and_that_one_is_on_record(): void
    {
        $person = $this->people->withSignIn();
        $bytes = $this->privatePhoto($person);
        [, $as] = $this->holding([], $person);

        $this->assertSame($bytes, $this->readPrivatePhoto($person, $as)->assertStatus(200)->streamedContent());
        $this->assertNotNull($this->callOperation('GET', '/api/v1/people/'.$person->public_id, headers: $as)->assertStatus(200)->json('privatePhoto'));
    }

    public function test_a_role_that_reads_people_without_seeing_a_private_photo_reads_neither_the_picture_nor_that_there_is_one(): void
    {
        $person = $this->people->person();
        $this->privatePhoto($person);
        [, $as] = $this->holding([Permission::MembersPersonView]);

        $this->readPrivatePhoto($person, $as)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->callOperation('GET', '/api/v1/people/'.$person->public_id, headers: $as)->assertStatus(200)->assertJsonMissingPath('privatePhoto');
    }

    public function test_a_role_that_sees_a_private_photo_reads_both_the_picture_and_that_there_is_one(): void
    {
        $person = $this->people->person();
        $bytes = $this->privatePhoto($person);
        [, $as] = $this->holding([Permission::MembersPersonView, Permission::MembersPrivatePhotoView]);

        $this->assertSame($bytes, $this->readPrivatePhoto($person, $as)->assertStatus(200)->streamedContent());
        $this->assertNotNull($this->callOperation('GET', '/api/v1/people/'.$person->public_id, headers: $as)->assertStatus(200)->json('privatePhoto'));
    }

    public function test_a_roster_gives_the_private_photo_to_an_instructor_and_to_who_sees_it_and_to_any_other_reader_the_photo_given(): void
    {
        [, $event] = $this->courseListing([]);
        $person = $this->people->person();
        $private = $this->privatePhoto($person);
        $given = $this->givenPhoto($person);
        $registration = $this->registrations->byAdmin($event, $person, $this->people->person());
        $instructor = $this->people->withSignIn();
        $this->teach($event, [$instructor]);
        [, $asInstructor] = $this->holding([], $instructor);
        [, $seesIt] = $this->holding([Permission::EventsEventRosterView, Permission::EventsEventRegistrationView, Permission::MembersPersonView, Permission::MembersPrivatePhotoView]);
        [, $readsRoster] = $this->holding([Permission::EventsEventRosterView, Permission::EventsEventRegistrationView, Permission::MembersPersonView]);

        $this->assertSame($private, $this->rosterPhoto($registration, $asInstructor)->assertStatus(200)->streamedContent());
        $this->assertSame($private, $this->rosterPhoto($registration, $seesIt)->assertStatus(200)->streamedContent());
        $this->assertSame($given, $this->rosterPhoto($registration, $readsRoster)->assertStatus(200)->streamedContent());
    }

    public function test_an_instructor_reads_a_students_private_photo_and_each_read_is_recorded(): void
    {
        [, $event] = $this->courseListing([]);
        $student = $this->people->person();
        $private = $this->privatePhoto($student);
        $registration = $this->registrations->byAdmin($event, $student, $this->people->person());
        $instructor = $this->people->withSignIn();
        $this->teach($event, [$instructor]);
        [, $as] = $this->holding([], $instructor);
        $readings = static fn (): int => DB::table('audit_entries')->where('record_public_id', $student->public_id)->where('type', 'sensitiveRead')->count();
        $before = $readings();

        $this->assertSame($private, $this->readPrivatePhoto($student, $as)->assertStatus(200)->streamedContent());
        $this->assertSame($before + 1, $readings(), 'The read of the private photo is recorded.');
        $this->assertSame($private, $this->rosterPhoto($registration, $as)->assertStatus(200)->streamedContent());
        $this->assertSame($before + 2, $readings(), 'The read on the roster is recorded.');
    }

    public function test_a_key_is_refused_its_makers_date_of_birth_through_a_course_the_maker_teaches_and_takes(): void
    {
        [$course, $event] = $this->courseListing([InstructorEditableField::DateOfBirth]);
        [$maker] = $this->holding(self::everyPermissionARoleCanBeGiven());
        $this->teach($event, [$maker]);
        $this->registrations->byAdmin($event, $maker, $this->people->person());
        $before = $this->fresh($maker)->date_of_birth;

        $this->courseFields($maker, $course, $this->keyOf($maker))->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->assertEquals($before, $this->fresh($maker)->date_of_birth);
    }

    public function test_an_instructor_holding_only_the_courses_permission_sets_a_students_private_photo_and_never_their_own(): void
    {
        [$course, $event] = $this->courseListing([InstructorEditableField::PrivatePhoto]);
        $instructor = $this->people->withSignIn();
        $this->teach($event, [$instructor]);
        $this->registrations->byAdmin($event, $instructor, $this->people->person());
        $student = $this->people->person();
        $this->registrations->byAdmin($event, $student, $this->people->person());
        [, $as] = $this->holding([Permission::MembersCourseFieldEdit], $instructor, new HoldingLimit(HoldingLimitType::Course, $course->public_id));

        $this->setPrivatePhoto($instructor, $as)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->assertSame(0, $this->stored(PersonPrivatePhoto::class)->where('person_id', $instructor->id)->count());
        $this->setPrivatePhoto($student, $as)->assertStatus(200);
        $this->assertSame(1, $this->stored(PersonPrivatePhoto::class)->where('person_id', $student->id)->count());
    }

    /**
     * The two callers no permission reaches past: a person given All permissions, and one given a role that
     * holds every permission a role can be given; each new, signed in with a second factor just proven.
     *
     * @return array<string, array{0: Person, 1: array<string, string>}>
     */
    private function mighty(): array
    {
        return [
            'All permissions' => $this->holding([Permission::SystemGlobalAdmin]),
            'every permission a role can be given' => $this->holding(self::everyPermissionARoleCanBeGiven()),
        ];
    }

    /**
     * A person signed in with a second factor just proven, who holds a role of exactly some permissions.
     *
     * @param  list<Permission>  $permissions  What the role holds; none for no role.
     * @param  ?Person  $person  Who; a new adult with a sign-in when null.
     * @param  ?HoldingLimit  $limit  The limit the role is held under; null for none.
     * @return array{0: Person, 1: array<string, string>} The person, and the header that names them.
     */
    private function holding(array $permissions, ?Person $person = null, ?HoldingLimit $limit = null): array
    {
        $made = $this->callers->signedIn($person);
        $this->app->make(SignInSessions::class)->prove($made['session'], SignInFactor::AuthenticatorCode);
        if ($permissions !== []) {
            $this->givePermissions($made['person'], $permissions, $limit);
        }

        return [$made['person'], $made['headers']];
    }

    /**
     * The header of an integration key a person makes, given every permission a role can be given.
     *
     * @param  Person  $maker  Who makes it, holding those permissions.
     * @return array<string, string>
     */
    private function keyOf(Person $maker): array
    {
        $made = DB::transaction(fn (): MadeKey => $this->app->make(IntegrationKeyService::class)->make('Key '.bin2hex(random_bytes(6)), self::everyPermissionARoleCanBeGiven(), null, null, $maker->publicId()));

        return ['MH-Integration-Key' => $made->text->text()];
    }

    /**
     * A course that lists some fields its instructors may set, and a class of it.
     *
     * @param  list<InstructorEditableField>  $fields  The fields listed.
     * @return array{0: Course, 1: Event}
     */
    private function courseListing(array $fields): array
    {
        $course = $this->ground->twoPriceCourse($this->money(3000), $this->money(4500), $this->money(0));
        $event = $this->events->twoPriceClass($this->ground->area(), $this->category, $course, $this->at(10));
        $stored = $this->stored(Course::class)->whereKey($event->course_id)->sole();
        DB::transaction(function () use ($stored, $fields): void {
            $this->app->make(CourseEditableFields::class)->set($stored, array_map(static fn (InstructorEditableField $field): array => [new EditableFieldItem($field), null], $fields));
        });

        return [$stored, $event];
    }

    /**
     * Make people instructors of a class and its course.
     *
     * @param  Event  $event  The class.
     * @param  list<Person>  $people  The instructors.
     */
    private function teach(Event $event, array $people): void
    {
        $course = $this->stored(Course::class)->whereKey($event->course_id)->sole();
        foreach ($people as $person) {
            $this->app->make(CourseInstructors::class)->add(null, $course, $person);
        }
        $this->assertTrue($this->app->make(EventInstructors::class)->set($event, $people));
    }

    /**
     * Record an ID check of a person, which locks their legal name.
     *
     * @param  Person  $person  The person checked.
     */
    private function checked(Person $person): void
    {
        $this->app->make(IdentityChecks::class)->record($person, IdentityDocumentType::DrivingLicense, ActedBy::person($this->people->person()));
    }

    /**
     * Put a person's details in the import source's charge (MIG-25).
     *
     * @param  Person  $person  The person.
     */
    private function inCharge(Person $person): void
    {
        $this->app->instance(ContactDetailsCharge::class, new ChargedPeople([$person->id]));
    }

    /**
     * Set a person's private photo through the API.
     *
     * @param  Person  $person  The person.
     * @param  array<string, string>  $as  The caller's headers.
     * @return TestResponse<Response>
     */
    private function setPrivatePhoto(Person $person, array $as): TestResponse
    {
        $chunk = static fn (string $type, string $data): string => pack('N', strlen($data)).$type.$data.pack('N', crc32($type.$data));
        $png = "\x89PNG\r\n\x1A\n".$chunk('IHDR', pack('NNCCCCC', 2, 2, 8, 2, 0, 0, 0)).$chunk('IDAT', (string) gzcompress(str_repeat("\0".str_repeat("\xFF\x80\x00", 2), 2))).$chunk('IEND', '');

        return $this->callOperationWithBody('PUT', '/api/v1/people/'.$person->public_id.'/privatePhoto', $png, 'image/png', $this->withTagOf('/api/v1/people/'.$person->public_id, $as));
    }

    /**
     * Read a person's private photo through the API.
     *
     * @param  Person  $person  The person.
     * @param  array<string, string>  $as  The caller's headers.
     * @return TestResponse<Response>
     */
    private function readPrivatePhoto(Person $person, array $as): TestResponse
    {
        return $this->callOperation('GET', '/api/v1/people/'.$person->public_id.'/privatePhoto', headers: $as);
    }

    /**
     * Read the roster's photo of a registration through the API.
     *
     * @param  Registration  $registration  The registration.
     * @param  array<string, string>  $as  The caller's headers.
     * @return TestResponse<Response>
     */
    private function rosterPhoto(Registration $registration, array $as): TestResponse
    {
        return $this->callOperation('GET', '/api/v1/eventRegistrations/'.$registration->public_id.'/photo', headers: $as);
    }

    /**
     * Change a person's date of birth by the correction.
     *
     * @param  Person  $person  The person.
     * @param  array<string, string>  $as  The caller's headers.
     * @return TestResponse<Response>
     */
    private function dateOfBirth(Person $person, array $as): TestResponse
    {
        return $this->callOperation('PUT', '/api/v1/people/'.$person->public_id.'/dateOfBirth', ['dateOfBirth' => $this->people->bornYearsAgo(29)->format('Y-m-d')], $this->withTagOf('/api/v1/people/'.$person->public_id, $as));
    }

    /**
     * Save a person's age by the general change.
     *
     * @param  Person  $person  The person.
     * @param  array<string, string>  $as  The caller's headers.
     * @return TestResponse<Response>
     */
    private function statedAge(Person $person, array $as): TestResponse
    {
        return $this->generalChange($person, ['statedAge' => 'adult'], $as);
    }

    /**
     * The general change of a person.
     *
     * @param  Person  $person  The person.
     * @param  array<string, mixed>  $fields  The fields sent.
     * @param  array<string, string>  $as  The caller's headers.
     * @return TestResponse<Response>
     */
    private function generalChange(Person $person, array $fields, array $as): TestResponse
    {
        return $this->callOperation('PATCH', '/api/v1/people/'.$person->public_id, $fields, $this->withTagOf('/api/v1/people/'.$person->public_id, $as));
    }

    /**
     * Correct a person's legal name, with a reason.
     *
     * @param  Person  $person  The person.
     * @param  array<string, string>  $as  The caller's headers.
     * @return TestResponse<Response>
     */
    private function legalName(Person $person, array $as): TestResponse
    {
        return $this->callOperation('PUT', '/api/v1/people/'.$person->public_id.'/legalName', ['legalName' => 'Changed Name', 'reason' => 'Name changed at marriage.'], $this->withTagOf('/api/v1/people/'.$person->public_id, $as));
    }

    /**
     * Set a person's date of birth through a course.
     *
     * @param  Person  $person  The person.
     * @param  Course  $course  The course.
     * @param  array<string, string>  $as  The caller's headers.
     * @return TestResponse<Response>
     */
    private function courseFields(Person $person, Course $course, array $as): TestResponse
    {
        return $this->callOperation('PATCH', '/api/v1/people/'.$person->public_id.'/courseFields', ['course' => $course->public_id, 'dateOfBirth' => $this->people->bornYearsAgo(27)->format('Y-m-d')], $this->withTagOf('/api/v1/people/'.$person->public_id, $as));
    }

    /**
     * Record an ID check of a person through the API.
     *
     * @param  Person  $person  The person checked.
     * @param  array<string, string>  $as  The caller's headers.
     * @return TestResponse<Response>
     */
    private function identityCheck(Person $person, array $as): TestResponse
    {
        return $this->callOperation('POST', '/api/v1/people/'.$person->public_id.'/identityChecks', ['documentType' => 'passport'], $as);
    }

    /**
     * Merge one person into another through the API.
     *
     * @param  Person  $kept  The record kept.
     * @param  Person  $merged  The record merged away.
     * @param  array<string, string>  $as  The caller's headers.
     * @return TestResponse<Response>
     */
    private function merge(Person $kept, Person $merged, array $as): TestResponse
    {
        return $this->callOperation('POST', '/api/v1/people/'.$kept->public_id.'/merge', ['mergedPersonId' => $merged->public_id], $this->withTagOf('/api/v1/people/'.$kept->public_id, $as));
    }

    /**
     * A person as stored now.
     *
     * @param  Person  $person  The person.
     */
    private function fresh(Person $person): Person
    {
        return $this->stored(Person::class)->whereKey($person->id)->sole();
    }

    /**
     * Keep a private photo for a person through the service.
     *
     * @param  Person  $person  The person.
     * @return string Its bytes.
     */
    private function privatePhoto(Person $person): string
    {
        return $this->kept(fn (\SplFileObject $file): StoredFile|FileRefused|Refusal => $this->app->make(PersonPrivatePhotos::class)->put($person, $file));
    }

    /**
     * Keep the photo a person gives through the service.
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
