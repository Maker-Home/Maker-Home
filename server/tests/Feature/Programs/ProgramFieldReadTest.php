<?php

declare(strict_types=1);

namespace Tests\Feature\Programs;

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\People\ProfileFieldVisibility;
use App\Enums\Programs\InstructorEditableField;
use App\Services\People\ProfileFields;
use App\Support\People\ProfileFieldValueToSet;
use App\Support\Programs\EditableFieldItem;

/**
 * Reading the fields a program lists (docs/design.md EVT-1, MEM-13, API-25): a guide who may set a field
 * for a student reads that field's present value and no other field of its class: the date of birth
 * without the age saved or whether they are under 18, an organization's field and none of the others beside it, and
 * nothing of the contact details. A field the program does not list is not given, a person who is not their
 * student is not found, and an admin's read is as before.
 */
final class ProgramFieldReadTest extends ProgramFieldsTestCase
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
        foreach (['statedAge', 'under18', 'phone', 'email', 'postalAddress', 'emergencyContact', 'contactPoints', 'guardians', 'status', 'memberships', 'adminFields', 'legalName'] as $field) {
            $this->assertArrayNotHasKey($field, $read, "{$field} is not given.");
        }
    }

    public function test_a_field_not_listed_is_not_given_a_non_student_is_refused_and_an_admins_read_is_unchanged(): void
    {
        [, , $guide, $student] = $this->guided([self::item(InstructorEditableField::EmergencyContact)]);
        $stranger = $this->member(null);
        $as = $this->live($guide);

        $read = (array) $this->readPerson($student, $as)->assertStatus(200)->json();
        $this->assertArrayHasKey('emergencyContact', $read, 'The listed field is given.');
        $this->assertArrayNotHasKey('dateOfBirth', $read, 'The program does not list it.');
        $this->readPerson($stranger, $as)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');

        [, $admin] = $this->signedIn([Permission::MembersPersonView, Permission::MembersPersonIdentify, Permission::MembersPersonListView]);
        $whole = (array) $this->readPerson($student, $admin)->assertStatus(200)->json();
        foreach (['dateOfBirth', 'under18', 'phone', 'email', 'emergencyContact', 'postalAddress', 'profileFields'] as $field) {
            $this->assertArrayHasKey($field, $whole, "An admin is given {$field}.");
        }
    }

    public function test_a_listed_date_of_birth_is_given(): void
    {
        $this->assertListedFieldIsGiven(InstructorEditableField::DateOfBirth);
    }

    public function test_a_listed_emergency_contact_is_given(): void
    {
        $this->assertListedFieldIsGiven(InstructorEditableField::EmergencyContact);
    }

    public function test_a_guide_reading_a_student_whose_program_lists_the_private_photo_is_given_it(): void
    {
        [, , $guide, $student] = $this->guided([self::item(InstructorEditableField::PrivatePhoto), self::item(InstructorEditableField::DateOfBirth)]);

        $read = (array) $this->readPerson($student, $this->live($guide))->assertStatus(200)->json();

        $this->assertArrayHasKey('privatePhoto', $read, 'The private photo\'s record is given.');
    }

    /**
     * A guide reads a student whose program lists the field: it is given.
     *
     * @param  InstructorEditableField  $field  The field the program lists.
     */
    private function assertListedFieldIsGiven(InstructorEditableField $field): void
    {
        [, , $guide, $student] = $this->guided([self::item($field)]);

        $read = (array) $this->readPerson($student, $this->live($guide))->assertStatus(200)->json();

        $this->assertArrayHasKey($field->value, $read, 'The listed field is given.');
    }
}
