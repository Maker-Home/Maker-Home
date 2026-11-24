<?php

declare(strict_types=1);

namespace Tests\Feature\Courses;

use App\Enums\Catalogue\Area as PermissionArea;
use App\Enums\Catalogue\Level;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Certifications\GrantMethod;
use App\Enums\Courses\InstructorEditableField;
use App\Enums\Courses\RosterScope;
use App\Enums\People\ProfileFieldType;
use App\Enums\People\ProfileFieldVisibility;
use App\Enums\Permissions\GivenWithin;
use App\Models\Certifications\Certification;
use App\Models\Certifications\CertificationHolding;
use App\Models\Courses\Course;
use App\Models\People\Person;
use App\Models\People\PersonPrivatePhoto;
use App\Models\People\ProfileFieldValue;
use App\Services\Certifications\CertificationHoldings;
use App\Services\Certifications\CertificationPermissions;
use App\Services\Certifications\Certifications;
use App\Services\Certifications\CertificationSources;
use App\Services\Courses\Courses;
use App\Support\ActedBy;
use App\Support\Certifications\CertificationFacts;
use App\Support\Certifications\CertificationPermissionSet;
use App\Support\Courses\EditableFieldItem;
use App\Support\Permissions\AreaLevels;
use App\Support\Refusal;
use Tests\Support\IntegrationKeys\KeysAlone;

/**
 * Setting a student's fields that their course lists (docs/design.md EVT-1, MEM-13, PRM-5): a guide who
 * holds members.courseField.set within the course sets the private photo through setPersonPrivatePhoto and
 * the date of birth, the emergency contact and the organization's fields through setPersonCourseFields,
 * each change audited naming the course. A field the course does not list, a person who is not their
 * student, a course that is not theirs and their own record are refused; held everywhere it gives
 * nothing; a role limited to the course held by a person who is no instructor of it sets nothing; a revoked
 * certification ends it at the next call, and so does one that expired while the guide stays on the list;
 * with the second factor not live the guide reads and sets nothing; a retired course reaches no one beyond
 * its registrants; a key sets nothing, and the guide's personal token does what the guide may. A set equal
 * to the value stored, a value of the organization's fields too, is taken and kept in the history.
 */
final class CourseFieldSetTest extends CourseFieldsTestCase
{
    public function test_a_guide_sets_each_listed_field_of_a_student_each_change_naming_the_course(): void
    {
        $field = $this->profileField(ProfileFieldVisibility::Admin);
        [$course, , $guide, $student] = $this->guided([self::item(InstructorEditableField::PrivatePhoto), self::item(InstructorEditableField::DateOfBirth), self::item(InstructorEditableField::EmergencyContact), new EditableFieldItem(InstructorEditableField::ProfileField, $field->key)]);
        $as = $this->live($guide);

        $this->setPhoto($student, $as)->assertStatus(200);
        $set = $this->setFields($student, $course, [
            'dateOfBirth' => '1990-04-05',
            'emergencyContact' => ['name' => 'Sample Contact', 'phone' => '+15555550111', 'relationship' => 'Sibling'],
            'profileFields' => [['fieldKey' => $field->key, 'value' => 'Medium']],
        ], $as)->assertStatus(200)->assertHeader('Cache-Control', 'no-store');

        $set->assertJsonPath('dateOfBirth', '1990-04-05')->assertJsonPath('emergencyContact.name', 'Sample Contact')->assertJsonPath('adminFields.0.value', 'Medium');
        $stored = $this->stored(Person::class)->whereKey($student->id)->sole();
        $this->assertSame(['1990-04-05', 'Sample Contact'], [$stored->date_of_birth, $stored->emergency_contact_name]);
        $photo = $this->stored(PersonPrivatePhoto::class)->where('person_id', $student->id)->sole();
        $this->assertSame($guide->id, $photo->taken_by_person_id);
        $value = $this->stored(ProfileFieldValue::class)->where('person_id', $student->id)->where('profile_field_id', $field->id)->sole();
        foreach ([[$photo->public_id, 'setPersonPrivatePhoto'], [$student->public_id, 'setPersonCourseFields'], [$value->public_id, 'setPersonCourseFields']] as [$record, $operation]) {
            $named = $this->throughCourses($record, $operation);
            $this->assertNotSame([], $named, "{$operation} is audited.");
            $this->assertSame(array_fill(0, count($named), $course->public_id), $named, "Each change of {$operation} names the course.");
        }
    }

    public function test_a_value_that_does_not_fit_its_type_is_refused_by_its_place_in_the_course_fields_and_nothing_is_set(): void
    {
        $field = $this->profileField(type: ProfileFieldType::Number);
        [$course, , $guide, $student] = $this->guided([self::item(InstructorEditableField::DateOfBirth), new EditableFieldItem(InstructorEditableField::ProfileField, $field->key)]);
        $before = $this->stored(Person::class)->whereKey($student->id)->sole()->date_of_birth;

        $this->setFields($student, $course, ['dateOfBirth' => '1990-04-05', 'profileFields' => [['fieldKey' => $field->key, 'value' => '12']]], $this->live($guide))
            ->assertStatus(400)->assertJsonPath('error.fields', ['profileFields.0.value' => 'Enter a number, such as 12 or 3.5.']);

        $this->assertSame($before, $this->stored(Person::class)->whereKey($student->id)->sole()->date_of_birth);
        $this->assertSame(0, $this->stored(ProfileFieldValue::class)->where('person_id', $student->id)->count());
    }

    public function test_a_field_not_listed_a_person_not_their_student_a_course_not_theirs_and_their_own_record_are_refused(): void
    {
        [$course, , $guide, $student] = $this->guided([self::item(InstructorEditableField::DateOfBirth)]);
        [$other] = $this->guided([self::item(InstructorEditableField::DateOfBirth), self::item(InstructorEditableField::PrivatePhoto)]);
        $stranger = $this->member(null);
        $as = $this->live($guide);

        $this->setFields($student, $course, ['emergencyContact' => ['name' => 'Not listed', 'phone' => '+15555550112']], $as)->assertStatus(403)
            ->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', Permission::MembersCourseFieldEdit->value);
        $this->setPhoto($student, $as)->assertStatus(403)->assertJsonPath('error.permission', Permission::MembersPrivatePhotoEdit->value);
        $this->setFields($student, $other, ['dateOfBirth' => '1990-04-05'], $as)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->setFields($student, $this->unknownId()->value, ['dateOfBirth' => '1990-04-05'], $as)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->setFields($stranger, $course, ['dateOfBirth' => '1990-04-05'], $as)->assertStatus(404);
        $this->setPhoto($stranger, $as)->assertStatus(404);
        // The caller is never their own student, so the step for records refuses their own before the operation is reached.
        $this->setFields($guide, $course, ['dateOfBirth' => '1990-04-05'], $as)->assertStatus(403)->assertJsonPath('error.permission', Permission::MembersCourseFieldEdit->value);

        $this->assertSame([$student->date_of_birth, $stranger->date_of_birth, $guide->date_of_birth], [$this->stored(Person::class)->whereKey($student->id)->sole()->date_of_birth, $this->stored(Person::class)->whereKey($stranger->id)->sole()->date_of_birth, $this->stored(Person::class)->whereKey($guide->id)->sole()->date_of_birth]);
        $this->assertNull($this->stored(Person::class)->whereKey($student->id)->sole()->emergency_contact_name);
        $this->assertSame(0, $this->stored(PersonPrivatePhoto::class)->whereIn('person_id', [$student->id, $stranger->id])->count());
    }

    public function test_held_everywhere_or_by_a_role_limited_to_the_course_without_teaching_it_it_sets_nothing(): void
    {
        [$course, , , $student] = $this->guided([self::item(InstructorEditableField::DateOfBirth), self::item(InstructorEditableField::PrivatePhoto)]);
        [, $whole] = $this->signedIn([Permission::MembersCourseFieldEdit, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $outsider = $this->member(null);
        $this->limitedRole($outsider, $course);
        $this->give($outsider, [Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $outside = $this->live($outsider);

        foreach (['held everywhere' => $whole, 'a role limited to the course by no instructor of it' => $outside] as $who => $as) {
            $this->assertSame(403, $this->setFields($student, $course, ['dateOfBirth' => '1990-04-05'], $as)->getStatusCode(), $who);
            $this->assertSame(403, $this->setPhoto($student, $as)->getStatusCode(), $who);
        }
        $this->assertSame($student->date_of_birth, $this->stored(Person::class)->whereKey($student->id)->sole()->date_of_birth);
        $this->assertSame(0, $this->stored(PersonPrivatePhoto::class)->where('person_id', $student->id)->count());
    }

    public function test_a_certification_that_carries_only_it_everywhere_gives_nothing_and_is_granted_to_nobody(): void
    {
        $certification = $this->app->make(Certifications::class)->create(new CertificationFacts('Fields everywhere '.bin2hex(random_bytes(3)), '', null, null, 30, 30, [], null, null, true));
        $levels = [];
        foreach (PermissionArea::cases() as $area) {
            $levels[$area->value] = Level::None;
        }
        $this->assertNotInstanceOf(Refusal::class, $this->app->make(CertificationPermissions::class)->set($certification, new CertificationPermissionSet(new AreaLevels($levels), [Permission::MembersCourseFieldEdit], GivenWithin::Everywhere), ActedBy::system()));
        [$granter] = $this->signedIn([Permission::MembersCourseFieldEdit, Permission::CertificationsCertificationHoldingCreate, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);

        $this->assertSame([], $this->app->make(CertificationSources::class)->givings($certification), 'Held everywhere, it gives nothing.');
        $granted = $this->app->make(CertificationHoldings::class)->grant($this->member(null), $certification, GrantMethod::Hand, ActedBy::person($granter), 'Checked.');
        $this->assertInstanceOf(Refusal::class, $granted);
        $this->assertSame(RefusalCode::PermissionNotHeld, $granted->code);
    }

    public function test_after_the_certification_is_revoked_it_is_refused_at_the_next_call(): void
    {
        [$course, , $guide, $student] = $this->guided([self::item(InstructorEditableField::DateOfBirth)]);
        $as = $this->live($guide);
        $this->setFields($student, $course, ['dateOfBirth' => '1990-04-05'], $as)->assertStatus(200);

        $this->unlisted($course, $guide);

        $this->assertGreaterThanOrEqual(400, $this->setFields($student, $course, ['dateOfBirth' => '1991-04-05'], $as)->getStatusCode());
        $this->assertSame('1990-04-05', $this->stored(Person::class)->whereKey($student->id)->sole()->date_of_birth);
    }

    public function test_a_key_sets_nothing_and_the_guides_personal_token_does_what_the_guide_may(): void
    {
        [$course, , $guide, $student] = $this->guided([self::item(InstructorEditableField::DateOfBirth), self::item(InstructorEditableField::PrivatePhoto)]);
        $key = KeysAlone::make($this->app, $this->people, [Permission::MembersCourseFieldEdit, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);

        $this->setFields($student, $course, ['dateOfBirth' => '1990-04-05'], KeysAlone::headers($key))->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->assertGreaterThanOrEqual(400, $this->setPhoto($student, KeysAlone::headers($key))->getStatusCode());
        $this->assertSame($student->date_of_birth, $this->stored(Person::class)->whereKey($student->id)->sole()->date_of_birth);

        $token = $this->personalToken($guide);
        $this->setFields($student, $course, ['dateOfBirth' => '1990-04-05'], $token)->assertStatus(200);
        $this->setPhoto($student, $token)->assertStatus(200);
        $this->assertSame('1990-04-05', $this->stored(Person::class)->whereKey($student->id)->sole()->date_of_birth);
    }

    public function test_a_set_equal_to_the_value_stored_is_taken_and_kept_in_the_history(): void
    {
        [$course, , $guide, $student] = $this->guided([self::item(InstructorEditableField::DateOfBirth), self::item(InstructorEditableField::EmergencyContact)]);
        $as = $this->live($guide);
        $contact = ['name' => 'Sample Contact', 'phone' => '+15555550111', 'relationship' => 'Sibling'];
        $this->setFields($student, $course, ['dateOfBirth' => '1990-04-05', 'emergencyContact' => $contact], $as)->assertStatus(200);
        $before = count($this->changesOf($student->public_id, 'setPersonCourseFields'));

        $this->setFields($student, $course, ['dateOfBirth' => '1990-04-05', 'emergencyContact' => $contact], $as)->assertStatus(200);

        $entries = array_slice($this->changesOf($student->public_id, 'setPersonCourseFields'), $before);
        $this->assertCount(1, $entries, 'The confirmation is one entry of the person\'s history.');
        foreach (['dateOfBirth', 'emergencyContactName', 'emergencyContactPhone'] as $field) {
            $this->assertArrayHasKey($field, $entries[0], "It names {$field}, set to the value it held.");
        }
        $this->assertSame([null, $course->public_id], $entries[0]['throughCourses']);
        $this->assertSame('1990-04-05', $this->stored(Person::class)->whereKey($student->id)->sole()->date_of_birth);
    }

    public function test_with_the_second_factor_not_live_a_guide_reads_and_sets_nothing(): void
    {
        [$course, , $guide, $student] = $this->guided([self::item(InstructorEditableField::DateOfBirth), self::item(InstructorEditableField::PrivatePhoto)]);
        $as = $this->notLive($guide);

        $read = (array) $this->readPerson($student, $as)->assertStatus(403)->assertJsonPath('error.code', 'secondFactorNeeded')->json();
        $this->assertArrayNotHasKey('dateOfBirth', $read);
        $this->setFields($student, $course, ['dateOfBirth' => '1990-04-05'], $as)->assertStatus(403)->assertJsonPath('error.code', 'secondFactorNeeded');
        $this->setPhoto($student, $as)->assertStatus(403)->assertJsonPath('error.code', 'secondFactorNeeded');

        $this->assertSame($student->date_of_birth, $this->stored(Person::class)->whereKey($student->id)->sole()->date_of_birth);
        $this->assertSame(0, $this->stored(PersonPrivatePhoto::class)->where('person_id', $student->id)->count());
    }

    public function test_after_the_instructor_certification_expires_on_the_list_the_guide_reads_and_sets_nothing_listed(): void
    {
        [$course, , $guide, $student] = $this->guided([self::item(InstructorEditableField::DateOfBirth), self::item(InstructorEditableField::EmergencyContact), self::item(InstructorEditableField::PrivatePhoto)]);
        $certification = $this->stored(Certification::class)->whereKey($this->stored(Course::class)->whereKey($course->id)->sole()->instructor_certification_id)->sole();
        [, $admin] = $this->signedIn([Permission::SystemGlobalAdmin]);
        $this->callOperationFromRead('PATCH', '/api/v1/certifications/'.$certification->public_id, ['validityDays' => 10, 'renewalOpensDays' => 0], $admin)->assertStatus(200);
        $this->travelTo(now()->addDays(12));
        $this->assertNull($this->stored(CertificationHolding::class)->where('certification_id', $certification->id)->where('person_id', $guide->id)->sole()->revoked_at, 'Never taken off the list.');
        $as = $this->live($guide);

        $read = (array) $this->readPerson($student, $as)->json();
        $this->assertArrayNotHasKey('dateOfBirth', $read, 'An expired certification gives no listed field.');
        $this->assertArrayNotHasKey('emergencyContact', $read, 'An expired certification gives no listed field.');
        $this->setFields($student, $course, ['dateOfBirth' => '1990-04-05'], $as)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->setPhoto($student, $as)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');

        $this->assertSame($student->date_of_birth, $this->stored(Person::class)->whereKey($student->id)->sole()->date_of_birth);
        $this->assertSame(0, $this->stored(PersonPrivatePhoto::class)->where('person_id', $student->id)->count());
        $this->travelBack();
    }

    public function test_a_retired_course_reaches_no_one_beyond_its_registrants(): void
    {
        [$course, , $guide] = $this->guided([self::item(InstructorEditableField::DateOfBirth)]);
        $this->scope($course, RosterScope::NotCompleted);
        $waiting = $this->member(null);
        $as = $this->live($guide);
        $this->assertArrayHasKey('dateOfBirth', (array) $this->readPerson($waiting, $as)->assertStatus(200)->json(), 'Before it is retired, a member who has not completed it is reached.');

        $this->app->make(Courses::class)->retire($this->stored(Course::class)->whereKey($course->id)->sole());

        $this->assertArrayNotHasKey('dateOfBirth', (array) $this->readPerson($waiting, $as)->json(), 'A retired course reads as registered.');
        $this->assertGreaterThanOrEqual(400, $this->setFields($waiting, $course, ['dateOfBirth' => '1990-04-05'], $as)->getStatusCode());
        $this->assertSame($waiting->date_of_birth, $this->stored(Person::class)->whereKey($waiting->id)->sole()->date_of_birth);
    }

    public function test_a_confirmed_value_of_the_organizations_field_is_kept_in_the_history(): void
    {
        $field = $this->profileField(ProfileFieldVisibility::Profile);
        [$course, , $guide, $student] = $this->guided([new EditableFieldItem(InstructorEditableField::ProfileField, $field->key)]);
        $as = $this->live($guide);
        $sent = ['profileFields' => [['fieldKey' => $field->key, 'value' => 'Medium']]];
        $this->setFields($student, $course, $sent, $as)->assertStatus(200);
        $value = $this->stored(ProfileFieldValue::class)->where('person_id', $student->id)->where('profile_field_id', $field->id)->sole();
        $before = count($this->changesOf($value->public_id, 'setPersonCourseFields'));

        $this->setFields($student, $course, $sent, $as)->assertStatus(200)->assertJsonPath('profileFields.0.value', 'Medium');

        $entries = array_slice($this->changesOf($value->public_id, 'setPersonCourseFields'), $before);
        $this->assertCount(1, $entries, 'The confirmation is one entry of the value\'s history.');
        $this->assertSame([null, $course->public_id], $entries[0]['throughCourses']);
        $this->assertSame(1, $this->stored(ProfileFieldValue::class)->where('person_id', $student->id)->where('profile_field_id', $field->id)->count(), 'The value is kept, not added again.');
    }
}
