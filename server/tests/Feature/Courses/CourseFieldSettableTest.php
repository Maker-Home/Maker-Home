<?php

declare(strict_types=1);

namespace Tests\Feature\Courses;

use App\Enums\Catalogue\Permission;
use App\Enums\Courses\InstructorEditableField;
use App\Enums\People\ProfileFieldVisibility;
use App\Models\Courses\Course;
use App\Models\People\Person;
use App\Services\Courses\Courses;
use App\Support\Courses\EditableFieldItem;
use Illuminate\Support\Facades\DB;
use Tests\ApiTestCase;
use Tests\Support\IntegrationKeys\KeysAlone;

/**
 * Which of a course's fields a caller may set for a person, as the person's read answers it for the course
 * it names (docs/design.md EVT-1, MEM-13, PRM-5): the one decider's answer, which the set through the
 * course keeps to. A guide on the course's list is answered exactly the listed fields for their student;
 * a person who is not their student, an instructor of another course and a retired course are answered
 * none; an admin who sets each field for every person is answered each field whose own set they hold and
 * whose class they see, and the set takes exactly those, names the course in the audit trail and stamps
 * the holding that gave each field; a personal token is its person and a key is answered as its
 * permissions allow, with its maker's record its own. A read that names no course is answered null and reads nothing of
 * courses, and one that names a course costs the same however long its list.
 */
final class CourseFieldSettableTest extends CourseFieldsTestCase
{
    /** What an admin holds who sets every field a course may list for every person, and sees them. */
    private const array SETS_EVERY_FIELD = [Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::MembersDateOfBirthView, Permission::MembersDateOfBirthEdit, Permission::MembersLegalNameEdit, Permission::MembersPersonEdit, Permission::MembersPersonSendEmailConfirmationLink, Permission::MembersPrivatePhotoEdit, Permission::EventsCourseView];

    public function test_a_guide_is_answered_exactly_the_listed_fields_for_their_student_and_none_for_another(): void
    {
        $field = $this->profileField(ProfileFieldVisibility::Admin);
        $items = [self::item(InstructorEditableField::EmergencyContact), self::item(InstructorEditableField::PrivatePhoto), new EditableFieldItem(InstructorEditableField::ProfileField, $field->key), self::item(InstructorEditableField::DateOfBirth)];
        [$course, , $guide, $student] = $this->guided($items);
        $this->give($guide, [Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $stranger = $this->member(null);
        $as = $this->live($guide);

        $read = $this->readPerson($student, $as, 'course='.$course->public_id)->assertStatus(200)->assertHeader('Cache-Control', 'no-store');

        $this->assertSame(['course' => $course->public_id, 'settable' => [['field' => 'emergencyContact'], ['field' => 'privatePhoto'], ['field' => 'profileField', 'profileFieldKey' => $field->key], ['field' => 'dateOfBirth']]], ApiTestCase::withoutTags($read->json('courseFields')), 'The listed fields, in the list\'s order, by name alone.');
        $this->assertSame(['course' => $course->public_id, 'settable' => []], ApiTestCase::withoutTags($this->readPerson($stranger, $as, 'course='.$course->public_id)->assertStatus(200)->json('courseFields')), 'Nothing for a person who is not their student.');
        $this->assertSame(['course' => $course->public_id, 'settable' => []], ApiTestCase::withoutTags($this->readPerson($guide, $as, 'course='.$course->public_id)->assertStatus(200)->json('courseFields')), 'Nothing for their own record.');
    }

    public function test_an_instructor_of_another_course_asking_with_this_course_is_answered_none(): void
    {
        [$course, , , $student] = $this->guided([self::item(InstructorEditableField::DateOfBirth)]);
        [$other, $otherClass, $otherGuide] = $this->guided([self::item(InstructorEditableField::EmergencyContact)]);
        $this->registered($otherClass, $student);
        $as = $this->live($otherGuide);

        $this->assertSame([], $this->readPerson($student, $as, 'course='.$course->public_id)->assertStatus(200)->json('courseFields.settable'), 'Not on this course\'s list, they set nothing through it.');
        $this->assertSame([['field' => 'emergencyContact']], ApiTestCase::withoutTags($this->readPerson($student, $as, 'course='.$other->public_id)->assertStatus(200)->json('courseFields.settable')), 'Through their own course, its list.');
        $this->setFields($student, $course, ['dateOfBirth' => '1990-04-05'], $as)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
    }

    public function test_a_retired_course_and_an_unknown_one_are_answered_none_and_no_course_null(): void
    {
        [$course, , $guide, $student] = $this->guided([self::item(InstructorEditableField::DateOfBirth)]);
        [, $admin] = $this->signedIn(self::SETS_EVERY_FIELD);
        $unknown = $this->unknownId()->value;

        $this->assertNull($this->readPerson($student, $admin)->assertStatus(200)->json('courseFields'), 'No course named, null.');
        $this->assertSame(['course' => $unknown, 'settable' => []], ApiTestCase::withoutTags($this->readPerson($student, $admin, 'course='.$unknown)->assertStatus(200)->json('courseFields')), 'An id that names no course tells nothing, and the read stands.');
        $this->assertSame([['field' => 'dateOfBirth']], ApiTestCase::withoutTags($this->readPerson($student, $this->live($guide), 'course='.$course->public_id)->json('courseFields.settable')));

        $this->app->make(Courses::class)->retire($this->stored(Course::class)->whereKey($course->id)->sole());

        $this->assertSame([], $this->readPerson($student, $admin, 'course='.$course->public_id)->assertStatus(200)->json('courseFields.settable'), 'A retired course gives nothing, even to an admin.');
        $this->setFields($student, $course, ['dateOfBirth' => '1990-04-05'], $admin)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
    }

    public function test_an_admin_not_on_the_list_is_answered_each_field_they_set_for_everyone_and_the_set_keeps_to_it(): void
    {
        $seen = $this->profileField(ProfileFieldVisibility::Profile);
        [$course, , , $student] = $this->guided([self::item(InstructorEditableField::PrivatePhoto), self::item(InstructorEditableField::DateOfBirth), self::item(InstructorEditableField::EmergencyContact), new EditableFieldItem(InstructorEditableField::ProfileField, $seen->key)]);
        [, $everything] = $this->signedIn(self::SETS_EVERY_FIELD);
        [, $photoOnly] = $this->signedIn([Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::MembersPrivatePhotoEdit, Permission::EventsCourseView]);
        $noCourse = KeysAlone::headers(KeysAlone::make($this->app, $this->people, [Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::MembersPersonEdit, Permission::MembersPersonSendEmailConfirmationLink]));

        $this->assertSame([['field' => 'privatePhoto'], ['field' => 'dateOfBirth'], ['field' => 'emergencyContact'], ['field' => 'profileField', 'profileFieldKey' => $seen->key]], ApiTestCase::withoutTags($this->readPerson($student, $everything, 'course='.$course->public_id)->assertStatus(200)->json('courseFields.settable')), 'Every field, each by its own set.');
        $this->assertSame([['field' => 'privatePhoto']], ApiTestCase::withoutTags($this->readPerson($student, $photoOnly, 'course='.$course->public_id)->assertStatus(200)->json('courseFields.settable')), 'Only the field whose own set they hold.');
        $this->assertSame([], $this->readPerson($student, $noCourse, 'course='.$course->public_id)->assertStatus(200)->json('courseFields.settable'), 'Nothing from a course they may not read.');

        $this->setFields($student, $course, ['dateOfBirth' => '1990-04-05'], $photoOnly)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->setPhoto($student, $photoOnly)->assertStatus(200);
        $this->setFields($student, $course, ['dateOfBirth' => '1990-04-05', 'emergencyContact' => ['name' => 'Sample Contact', 'phone' => '+15555550111']], $everything)->assertStatus(200);
        $stored = $this->stored(Person::class)->whereKey($student->id)->sole();
        $this->assertSame(['1990-04-05', 'Sample Contact'], [$stored->date_of_birth, $stored->emergency_contact_name]);
        $named = $this->throughCourses($student->public_id, 'setPersonCourseFields');
        $this->assertNotSame([], $named, 'The set is audited.');
        $this->assertSame(array_fill(0, count($named), $course->public_id), $named, 'Each change names the course, though they are not on its list.');
    }

    public function test_the_set_stamps_only_the_holding_of_each_field_it_takes_and_nothing_when_it_is_refused(): void
    {
        [$course, , , $student] = $this->guided([self::item(InstructorEditableField::PrivatePhoto), self::item(InstructorEditableField::DateOfBirth)]);
        [$admin, $as] = $this->signedIn([Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::MembersDateOfBirthView, Permission::MembersDateOfBirthEdit, Permission::MembersLegalNameEdit, Permission::EventsCourseView]);
        $this->give($admin, [Permission::MembersPrivatePhotoEdit]);
        $photo = (int) DB::table('role_grants')->where('person_id', $admin->id)->max('id');
        $unlisted = $this->profileField()->key;
        $stamped = static fn (): bool => DB::table('role_grant_uses')->where('role_grant_id', $photo)->exists();

        $this->setFields($student, $course, ['dateOfBirth' => '1990-04-05', 'profileFields' => [['fieldKey' => $unlisted, 'value' => 'Medium']]], $as)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->assertFalse($stamped(), 'A refused set stamps no holding of a field\'s own set.');

        $this->setFields($student, $course, ['dateOfBirth' => '1990-04-05'], $as)->assertStatus(200);
        $this->assertFalse($stamped(), 'Setting the date of birth stamps nothing of the private photo\'s own set.');
    }

    public function test_a_key_is_answered_nothing_for_its_maker_and_may_set_nothing_of_theirs_through_a_course(): void
    {
        [$course, , , $student] = $this->guided([self::item(InstructorEditableField::PrivatePhoto), self::item(InstructorEditableField::DateOfBirth), self::item(InstructorEditableField::EmergencyContact)]);
        $made = KeysAlone::make($this->app, $this->people, self::SETS_EVERY_FIELD);
        $maker = $this->stored(Person::class)->where('public_id', $made->key->made_by_person)->sole();

        $this->assertSame([], $this->readPerson($maker, KeysAlone::headers($made), 'course='.$course->public_id)->assertStatus(200)->json('courseFields.settable'), 'Its maker\'s record is its own.');
        $this->setFields($maker, $course, ['dateOfBirth' => '1990-04-05'], KeysAlone::headers($made))->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->assertSame($maker->date_of_birth, $this->stored(Person::class)->whereKey($maker->id)->sole()->date_of_birth);
        $this->assertSame([['field' => 'privatePhoto'], ['field' => 'dateOfBirth'], ['field' => 'emergencyContact']], ApiTestCase::withoutTags($this->readPerson($student, KeysAlone::headers($made), 'course='.$course->public_id)->assertStatus(200)->json('courseFields.settable')), 'Any other person as before.');
    }

    public function test_a_caller_is_not_answered_a_field_whose_class_they_do_not_see(): void
    {
        [$course, , , $student] = $this->guided([self::item(InstructorEditableField::DateOfBirth), self::item(InstructorEditableField::EmergencyContact)]);
        $as = KeysAlone::headers(KeysAlone::make($this->app, $this->people, [Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::MembersDateOfBirthEdit, Permission::MembersLegalNameEdit, Permission::EventsCourseView]));

        $this->assertSame([], $this->readPerson($student, $as, 'course='.$course->public_id)->assertStatus(200)->json('courseFields.settable'), 'Nobody is offered to write a value they cannot read back.');
        $this->setFields($student, $course, ['dateOfBirth' => '1990-04-05'], $as)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->assertSame($student->date_of_birth, $this->stored(Person::class)->whereKey($student->id)->sole()->date_of_birth);
    }

    public function test_a_personal_token_is_answered_as_its_person_and_a_key_as_its_permissions_allow(): void
    {
        [$course, , $guide, $student] = $this->guided([self::item(InstructorEditableField::DateOfBirth), self::item(InstructorEditableField::EmergencyContact)]);
        $keyAsAdmin = KeysAlone::make($this->app, $this->people, [Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::MembersPersonEdit, Permission::MembersPersonSendEmailConfirmationLink, Permission::EventsCourseView]);
        $keyAsGuide = KeysAlone::make($this->app, $this->people, [Permission::MembersCourseFieldEdit, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::EventsCourseView]);

        $this->assertSame([['field' => 'dateOfBirth'], ['field' => 'emergencyContact']], ApiTestCase::withoutTags($this->readPerson($student, $this->personalToken($guide), 'course='.$course->public_id)->assertStatus(200)->json('courseFields.settable')));
        $this->assertSame([['field' => 'emergencyContact']], ApiTestCase::withoutTags($this->readPerson($student, KeysAlone::headers($keyAsAdmin), 'course='.$course->public_id)->assertStatus(200)->json('courseFields.settable')), 'A key sets what its permission sets for every person.');
        $this->assertSame([], $this->readPerson($student, KeysAlone::headers($keyAsGuide), 'course='.$course->public_id)->assertStatus(200)->json('courseFields.settable'), 'A key is nobody\'s instructor.');
        $this->setFields($student, $course, ['emergencyContact' => ['name' => 'Sample Contact', 'phone' => '+15555550111']], KeysAlone::headers($keyAsAdmin))->assertStatus(200);
    }

    public function test_a_read_without_a_course_reads_nothing_of_courses_and_one_with_a_course_costs_the_same_however_long_its_list(): void
    {
        [$short, , $guide, $student] = $this->guided([new EditableFieldItem(InstructorEditableField::ProfileField, $this->profileField()->key)]);
        [$long, $longClass] = $this->guided([self::item(InstructorEditableField::DateOfBirth), self::item(InstructorEditableField::EmergencyContact), self::item(InstructorEditableField::PrivatePhoto), new EditableFieldItem(InstructorEditableField::ProfileField, $this->profileField()->key), new EditableFieldItem(InstructorEditableField::ProfileField, $this->profileField()->key)]);
        $this->teach($longClass, [$guide]);
        $this->registered($longClass, $student);
        [, $admin] = $this->signedIn(self::SETS_EVERY_FIELD);
        $guideAs = $this->live($guide);

        $this->assertSame([], $this->courseStatements(fn (): mixed => $this->readPerson($student, $admin)->assertStatus(200)), 'Without a course, nothing of courses is read.');
        foreach (['an admin' => $admin, 'a guide' => $guideAs] as $who => $as) {
            $this->readPerson($student, $as, 'course='.$short->public_id)->assertStatus(200);
            $few = $this->statementsOf(fn (): mixed => $this->readPerson($student, $as, 'course='.$short->public_id)->assertStatus(200));
            $many = $this->statementsOf(fn (): int => count((array) $this->readPerson($student, $as, 'course='.$long->public_id)->assertStatus(200)->json('courseFields.settable')));
            $this->assertCount(5, (array) $this->readPerson($student, $as, 'course='.$long->public_id)->json('courseFields.settable'), "For {$who}, the longer list whole.");
            $this->assertSame($few, $many, "For {$who}, a longer list costs no more.");
        }
    }

    /**
     * The statements some work runs that read a course or its list of fields.
     *
     * @param  \Closure(): mixed  $work  The work.
     * @return list<string>
     */
    private function courseStatements(\Closure $work): array
    {
        $seen = [];
        DB::listen(static function (object $query) use (&$seen): void {
            $seen[] = (string) $query->sql;
        });
        $before = count($seen);
        $work();

        return array_values(array_filter(array_slice($seen, $before), static fn (string $sql): bool => str_contains($sql, '"courses"') || str_contains($sql, 'course_editable_fields')));
    }

    /**
     * How many statements some work runs.
     *
     * @param  \Closure(): mixed  $work  The work.
     */
    private function statementsOf(\Closure $work): int
    {
        $count = 0;
        DB::listen(static function () use (&$count): void {
            $count++;
        });
        $before = $count;
        $work();

        return $count - $before;
    }
}
