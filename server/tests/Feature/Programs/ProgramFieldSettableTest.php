<?php

declare(strict_types=1);

namespace Tests\Feature\Programs;

use App\Enums\Catalogue\Permission;
use App\Enums\People\ProfileFieldVisibility;
use App\Enums\Programs\InstructorEditableField;
use App\Models\People\Person;
use App\Models\Programs\Program;
use App\Services\Programs\Programs;
use App\Support\Programs\EditableFieldItem;
use Illuminate\Support\Facades\DB;
use Tests\ApiTestCase;
use Tests\Support\IntegrationKeys\KeysAlone;

/**
 * Which of a program's fields a caller may set for a person, as the person's read answers it for the program
 * it names (docs/design.md EVT-1, MEM-13, PRM-5): the one decider's answer, which the set through the
 * program keeps to. A guide on the program's list is answered exactly the listed fields for their student;
 * a person who is not their student, an instructor of another program and a retired program are answered
 * none; an admin who sets each field for every person is answered each field whose own set they hold and
 * whose class they see, and the set takes exactly those, names the program in the audit trail and stamps
 * the holding that gave each field; a personal token is its person and a key is answered as its
 * permissions allow, with its maker's record its own. A read that names no program is answered null and reads nothing of
 * programs, and one that names a program costs the same however long its list.
 */
final class ProgramFieldSettableTest extends ProgramFieldsTestCase
{
    /** What an admin holds who sets every field a program may list for every person, and sees them. */
    private const array SETS_EVERY_FIELD = [Permission::MembersPersonView, Permission::MembersDateOfBirthEdit, Permission::MembersLegalNameEdit, Permission::MembersPersonEdit, Permission::MembersPrivatePhotoEdit, Permission::EventsProgramView];

    public function test_a_guide_is_answered_exactly_the_listed_fields_for_their_student_and_none_for_another(): void
    {
        $field = $this->profileField(ProfileFieldVisibility::Admin);
        $items = [self::item(InstructorEditableField::EmergencyContact), self::item(InstructorEditableField::PrivatePhoto), new EditableFieldItem(InstructorEditableField::ProfileField, $field->key), self::item(InstructorEditableField::DateOfBirth)];
        [$program, , $guide, $student] = $this->guided($items);
        $this->grantPermissionsTo($guide, [Permission::MembersPersonView]);
        $stranger = $this->member(null);
        $as = $this->live($guide);

        $read = $this->readPerson($student, $as, 'program='.$program->public_id)->assertStatus(200)->assertHeader('Cache-Control', 'no-store');

        $this->assertSame(['program' => $program->public_id, 'settable' => [['field' => 'emergencyContact'], ['field' => 'privatePhoto'], ['field' => 'profileField', 'profileFieldKey' => $field->key], ['field' => 'dateOfBirth']]], ApiTestCase::withoutTags($read->json('programFields')), 'The listed fields, in the list\'s order, by name alone.');
        $this->assertSame(['program' => $program->public_id, 'settable' => []], ApiTestCase::withoutTags($this->readPerson($stranger, $as, 'program='.$program->public_id)->assertStatus(200)->json('programFields')), 'Nothing for a person who is not their student.');
        $this->assertSame(['program' => $program->public_id, 'settable' => []], ApiTestCase::withoutTags($this->readPerson($guide, $as, 'program='.$program->public_id)->assertStatus(200)->json('programFields')), 'Nothing for their own record.');
    }

    public function test_an_instructor_of_another_program_asking_with_this_program_is_answered_none(): void
    {
        [$program, , , $student] = $this->guided([self::item(InstructorEditableField::DateOfBirth)]);
        [$other, $otherSession, $otherGuide] = $this->guided([self::item(InstructorEditableField::EmergencyContact)]);
        $this->registered($otherSession, $student);
        $as = $this->live($otherGuide);

        $this->assertSame([], $this->readPerson($student, $as, 'program='.$program->public_id)->assertStatus(200)->json('programFields.settable'), 'Not on this program\'s list, they set nothing through it.');
        $this->assertSame([['field' => 'emergencyContact']], ApiTestCase::withoutTags($this->readPerson($student, $as, 'program='.$other->public_id)->assertStatus(200)->json('programFields.settable')), 'Through their own program, its list.');
        $this->setFields($student, $program, ['dateOfBirth' => '1990-04-05'], $as)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
    }

    public function test_a_retired_program_and_an_unknown_one_are_answered_none_and_no_program_null(): void
    {
        [$program, , $guide, $student] = $this->guided([self::item(InstructorEditableField::DateOfBirth)]);
        [, $admin] = $this->signedIn(self::SETS_EVERY_FIELD);
        $unknown = $this->unknownId()->value;

        $this->assertNull($this->readPerson($student, $admin)->assertStatus(200)->json('programFields'), 'No program named, null.');
        $this->assertSame(['program' => $unknown, 'settable' => []], ApiTestCase::withoutTags($this->readPerson($student, $admin, 'program='.$unknown)->assertStatus(200)->json('programFields')), 'An id that names no program tells nothing, and the read stands.');
        $this->assertSame([['field' => 'dateOfBirth']], ApiTestCase::withoutTags($this->readPerson($student, $this->live($guide), 'program='.$program->public_id)->json('programFields.settable')));

        $this->app->make(Programs::class)->retire($this->stored(Program::class)->whereKey($program->id)->sole());

        $this->assertSame([], $this->readPerson($student, $admin, 'program='.$program->public_id)->assertStatus(200)->json('programFields.settable'), 'A retired program gives nothing, even to an admin.');
        $this->setFields($student, $program, ['dateOfBirth' => '1990-04-05'], $admin)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
    }

    public function test_an_admin_not_on_the_list_is_answered_each_field_they_set_for_everyone_and_the_set_keeps_to_it(): void
    {
        $seen = $this->profileField(ProfileFieldVisibility::Profile);
        [$program, , , $student] = $this->guided([self::item(InstructorEditableField::PrivatePhoto), self::item(InstructorEditableField::DateOfBirth), self::item(InstructorEditableField::EmergencyContact), new EditableFieldItem(InstructorEditableField::ProfileField, $seen->key)]);
        [, $everything] = $this->signedIn(self::SETS_EVERY_FIELD);
        [, $photoOnly] = $this->signedIn([Permission::MembersPersonView, Permission::MembersPrivatePhotoEdit, Permission::EventsProgramView]);
        $noProgram = KeysAlone::headers(KeysAlone::make($this->app, $this->people, [Permission::MembersPersonView, Permission::MembersPersonEdit]));

        $this->assertSame([['field' => 'privatePhoto'], ['field' => 'dateOfBirth'], ['field' => 'emergencyContact'], ['field' => 'profileField', 'profileFieldKey' => $seen->key]], ApiTestCase::withoutTags($this->readPerson($student, $everything, 'program='.$program->public_id)->assertStatus(200)->json('programFields.settable')), 'Every field, each by its own set.');
        $this->assertSame([['field' => 'privatePhoto']], ApiTestCase::withoutTags($this->readPerson($student, $photoOnly, 'program='.$program->public_id)->assertStatus(200)->json('programFields.settable')), 'Only the field whose own set they hold.');
        $this->assertSame([], $this->readPerson($student, $noProgram, 'program='.$program->public_id)->assertStatus(200)->json('programFields.settable'), 'Nothing from a program they may not read.');

        $this->setFields($student, $program, ['dateOfBirth' => '1990-04-05'], $photoOnly)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->setPhoto($student, $photoOnly)->assertStatus(200);
        $this->setFields($student, $program, ['dateOfBirth' => '1990-04-05', 'emergencyContact' => ['name' => 'Sample Contact', 'phone' => '+15555550111']], $everything)->assertStatus(200);
        $stored = $this->stored(Person::class)->whereKey($student->id)->sole();
        $this->assertSame(['1990-04-05', 'Sample Contact'], [$stored->date_of_birth, $stored->emergency_contact_name]);
        $named = $this->throughPrograms($student->public_id, 'setPersonProgramFields');
        $this->assertNotSame([], $named, 'The set is audited.');
        $this->assertSame(array_fill(0, count($named), $program->public_id), $named, 'Each change names the program, though they are not on its list.');
    }

    public function test_the_set_stamps_only_the_holding_of_each_field_it_takes_and_nothing_when_it_is_refused(): void
    {
        [$program, , , $student] = $this->guided([self::item(InstructorEditableField::PrivatePhoto), self::item(InstructorEditableField::DateOfBirth)]);
        [$admin, $as] = $this->signedIn([Permission::MembersPersonView, Permission::MembersDateOfBirthEdit, Permission::MembersLegalNameEdit, Permission::EventsProgramView]);
        $this->grantPermissionsTo($admin, [Permission::MembersPrivatePhotoEdit]);
        $photo = (int) DB::table('role_grants')->where('person_id', $admin->id)->max('id');
        $unlisted = $this->profileField()->key;
        $stamped = static fn (): bool => DB::table('role_grant_uses')->where('role_grant_id', $photo)->exists();

        $this->setFields($student, $program, ['dateOfBirth' => '1990-04-05', 'profileFields' => [['fieldKey' => $unlisted, 'value' => 'Medium']]], $as)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->assertFalse($stamped(), 'A refused set stamps no holding of a field\'s own set.');

        $this->setFields($student, $program, ['dateOfBirth' => '1990-04-05'], $as)->assertStatus(200);
        $this->assertFalse($stamped(), 'Setting the date of birth stamps nothing of the private photo\'s own set.');
    }

    public function test_a_key_is_answered_nothing_for_its_maker_and_may_set_nothing_of_theirs_through_a_program(): void
    {
        [$program, , , $student] = $this->guided([self::item(InstructorEditableField::PrivatePhoto), self::item(InstructorEditableField::DateOfBirth), self::item(InstructorEditableField::EmergencyContact)]);
        $made = KeysAlone::make($this->app, $this->people, self::SETS_EVERY_FIELD);
        $maker = $this->stored(Person::class)->where('public_id', $made->key->made_by_person)->sole();

        $this->assertSame([], $this->readPerson($maker, KeysAlone::headers($made), 'program='.$program->public_id)->assertStatus(200)->json('programFields.settable'), 'Its maker\'s record is its own.');
        $this->setFields($maker, $program, ['dateOfBirth' => '1990-04-05'], KeysAlone::headers($made))->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->assertSame($maker->date_of_birth, $this->stored(Person::class)->whereKey($maker->id)->sole()->date_of_birth);
        $this->assertSame([['field' => 'privatePhoto'], ['field' => 'dateOfBirth'], ['field' => 'emergencyContact']], ApiTestCase::withoutTags($this->readPerson($student, KeysAlone::headers($made), 'program='.$program->public_id)->assertStatus(200)->json('programFields.settable')), 'Any other person as before.');
    }

    public function test_a_personal_token_is_answered_as_its_person_and_a_key_as_its_permissions_allow(): void
    {
        [$program, , $guide, $student] = $this->guided([self::item(InstructorEditableField::DateOfBirth), self::item(InstructorEditableField::EmergencyContact)]);
        $keyAsAdmin = KeysAlone::make($this->app, $this->people, [Permission::MembersPersonView, Permission::MembersPersonEdit, Permission::EventsProgramView]);
        $keyAsGuide = KeysAlone::make($this->app, $this->people, [Permission::MembersProgramFieldEdit, Permission::MembersPersonView, Permission::EventsProgramView]);

        $this->assertSame([['field' => 'dateOfBirth'], ['field' => 'emergencyContact']], ApiTestCase::withoutTags($this->readPerson($student, $this->personalToken($guide), 'program='.$program->public_id)->assertStatus(200)->json('programFields.settable')));
        $this->assertSame([['field' => 'emergencyContact']], ApiTestCase::withoutTags($this->readPerson($student, KeysAlone::headers($keyAsAdmin), 'program='.$program->public_id)->assertStatus(200)->json('programFields.settable')), 'A key sets what its permission sets for every person.');
        $this->assertSame([], $this->readPerson($student, KeysAlone::headers($keyAsGuide), 'program='.$program->public_id)->assertStatus(200)->json('programFields.settable'), 'A key is nobody\'s instructor.');
        $this->setFields($student, $program, ['emergencyContact' => ['name' => 'Sample Contact', 'phone' => '+15555550111']], KeysAlone::headers($keyAsAdmin))->assertStatus(200);
    }

    public function test_a_read_without_a_program_reads_nothing_of_programs_and_one_with_a_program_costs_the_same_however_long_its_list(): void
    {
        [$short, , $guide, $student] = $this->guided([new EditableFieldItem(InstructorEditableField::ProfileField, $this->profileField()->key)]);
        [$long, $longSession] = $this->guided([self::item(InstructorEditableField::DateOfBirth), self::item(InstructorEditableField::EmergencyContact), self::item(InstructorEditableField::PrivatePhoto), new EditableFieldItem(InstructorEditableField::ProfileField, $this->profileField()->key), new EditableFieldItem(InstructorEditableField::ProfileField, $this->profileField()->key)]);
        $this->teach($longSession, [$guide]);
        $this->registered($longSession, $student);
        [, $admin] = $this->signedIn(self::SETS_EVERY_FIELD);
        $guideAs = $this->live($guide);

        $this->assertSame([], $this->programStatements(fn (): mixed => $this->readPerson($student, $admin)->assertStatus(200)), 'Without a program, nothing of programs is read.');
        foreach (['an admin' => $admin, 'a guide' => $guideAs] as $who => $as) {
            $this->readPerson($student, $as, 'program='.$short->public_id)->assertStatus(200);
            $few = $this->statementsOf(fn (): mixed => $this->readPerson($student, $as, 'program='.$short->public_id)->assertStatus(200));
            $many = $this->statementsOf(fn (): int => count((array) $this->readPerson($student, $as, 'program='.$long->public_id)->assertStatus(200)->json('programFields.settable')));
            $this->assertCount(5, (array) $this->readPerson($student, $as, 'program='.$long->public_id)->json('programFields.settable'), "For {$who}, the longer list whole.");
            $this->assertSame($few, $many, "For {$who}, a longer list costs no more.");
        }
    }

    /**
     * The statements some work runs that read a program or its list of fields.
     *
     * @param  \Closure(): mixed  $work  The work.
     * @return list<string>
     */
    private function programStatements(\Closure $work): array
    {
        $seen = [];
        DB::listen(static function (object $query) use (&$seen): void {
            $seen[] = (string) $query->sql;
        });
        $before = count($seen);
        $work();

        return array_values(array_filter(array_slice($seen, $before), static fn (string $sql): bool => str_contains($sql, '"programs"') || str_contains($sql, 'program_editable_fields')));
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
