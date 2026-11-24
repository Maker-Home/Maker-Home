<?php

declare(strict_types=1);

namespace Tests\Feature\Courses;

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Courses\InstructorEditableField;
use App\Enums\People\ProfileFieldVisibility;
use App\Services\People\ProfileFields;
use App\Support\Courses\EditableFieldItem;
use App\Support\People\ProfileFieldValueToSet;
use Illuminate\Support\Facades\DB;

/**
 * Reading the fields a course lists (docs/design.md EVT-1, MEM-13, API-25): a guide who may set a field
 * for a student reads that field's present value and no other field of its class: the date of birth
 * without the age saved or whether they are under 18, an organization's field and none of the others beside it, and
 * nothing of the contact details. A field the course does not list is not given, a person who is not their
 * student is not found, and an admin's read is as before. The reading of a listed field is recorded naming
 * the course it was reached through.
 */
final class CourseFieldReadTest extends CourseFieldsTestCase
{
    public function test_the_guide_reads_each_listed_field_and_nothing_else_of_its_class(): void
    {
        $listed = $this->profileField(ProfileFieldVisibility::Profile);
        $unlisted = $this->profileField(ProfileFieldVisibility::Profile);
        [, , $guide, $student] = $this->guided([self::item(InstructorEditableField::DateOfBirth), new EditableFieldItem(InstructorEditableField::ProfileField, $listed->key)]);
        $fields = $this->app->make(ProfileFields::class);
        $this->assertTrue($fields->set($student, [new ProfileFieldValueToSet($listed->key, 'Listed value'), new ProfileFieldValueToSet($unlisted->key, 'Unlisted value')], [VisibilityClass::Profile]));

        $read = (array) $this->readPerson($student, $this->live($guide))->assertStatus(200)->json();

        $this->assertSame($student->date_of_birth, $read['dateOfBirth'] ?? null);
        $this->assertSame([['Listed value']], array_map(static fn (array $value): array => [$value['value'] ?? null], (array) ($read['profileFields'] ?? [])), 'The listed field, and none of the others beside it.');
        foreach (['statedAge', 'under18', 'phone', 'email', 'postalAddress', 'emergencyContact', 'contactPoints', 'guardians', 'standing', 'memberships', 'adminFields', 'legalName'] as $field) {
            $this->assertArrayNotHasKey($field, $read, "{$field} is not given.");
        }
    }

    public function test_a_field_not_listed_is_not_given_a_non_student_is_not_found_and_an_admins_read_is_unchanged(): void
    {
        [, , $guide, $student] = $this->guided([self::item(InstructorEditableField::EmergencyContact)]);
        $stranger = $this->member(null);
        $as = $this->live($guide);

        $read = (array) $this->readPerson($student, $as)->assertStatus(200)->json();
        $this->assertArrayHasKey('emergencyContact', $read, 'The listed field is given.');
        $this->assertArrayNotHasKey('dateOfBirth', $read, 'The course does not list it.');
        $this->readPerson($stranger, $as)->assertStatus(404);

        [, $admin] = $this->signedIn([Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::MembersPersonIdentify, Permission::MembersPersonListView, Permission::MembersDateOfBirthView]);
        $whole = (array) $this->readPerson($student, $admin)->assertStatus(200)->json();
        foreach (['dateOfBirth', 'under18', 'phone', 'email', 'emergencyContact', 'postalAddress', 'profileFields'] as $field) {
            $this->assertArrayHasKey($field, $whole, "An admin is given {$field}.");
        }
    }

    public function test_a_reading_of_a_listed_date_of_birth_names_the_course(): void
    {
        $this->assertReadingNamesTheCourse(InstructorEditableField::DateOfBirth);
    }

    public function test_a_reading_of_a_listed_emergency_contact_names_the_course(): void
    {
        $this->assertReadingNamesTheCourse(InstructorEditableField::EmergencyContact);
    }

    public function test_a_guide_reading_a_student_whose_course_lists_the_private_photo_notes_the_course_once_and_nothing_more(): void
    {
        [$course, , $guide, $student] = $this->guided([self::item(InstructorEditableField::PrivatePhoto), self::item(InstructorEditableField::DateOfBirth)]);
        $before = count($this->readingsOf($student->public_id));

        $read = (array) $this->readPerson($student, $this->live($guide))->assertStatus(200)->json();

        $this->assertArrayHasKey('privatePhoto', $read, 'The private photo\'s record is given.');
        $this->assertSame([$course->public_id], array_slice($this->readingsOf($student->public_id), $before), 'The reading is recorded once, naming the course alone.');
    }

    /**
     * A guide reads a student whose course lists the field: it is given, and the reading is recorded once,
     * naming the course.
     *
     * @param  InstructorEditableField  $field  The field the course lists.
     */
    private function assertReadingNamesTheCourse(InstructorEditableField $field): void
    {
        [$course, , $guide, $student] = $this->guided([self::item($field)]);
        $before = count($this->readingsOf($student->public_id));

        $read = (array) $this->readPerson($student, $this->live($guide))->assertStatus(200)->json();

        $this->assertArrayHasKey($field->value, $read, 'The listed field is given.');
        $this->assertSame([$course->public_id], array_slice($this->readingsOf($student->public_id), $before), "The reading of {$field->value} is recorded once, naming the course.");
    }

    /**
     * The course each recorded reading of a person names as the one it was reached through, in the
     * entries' order; null for a reading that names none.
     *
     * @param  string  $personPublicId  The person's public id.
     * @return list<?string>
     */
    private function readingsOf(string $personPublicId): array
    {
        $named = [];
        foreach (DB::table('audit_entries')->where('record_public_id', $personPublicId)->where('type', 'sensitiveRead')->orderBy('sequence')->pluck('changes')->all() as $changes) {
            $found = null;
            foreach ((array) json_decode((string) $changes, true) as $change) {
                if (is_array($change) && ($change['field'] ?? null) === 'throughCourses') {
                    $found = (string) $change['after'];
                }
            }
            $named[] = $found;
        }

        return $named;
    }
}
