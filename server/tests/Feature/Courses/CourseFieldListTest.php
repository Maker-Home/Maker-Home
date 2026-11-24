<?php

declare(strict_types=1);

namespace Tests\Feature\Courses;

use App\Enums\Catalogue\Permission;
use App\Enums\Courses\InstructorEditableField;
use App\Enums\People\ProfileFieldVisibility;
use App\Models\Courses\Course;
use App\Models\Courses\CourseEditableField;
use App\Services\Audit\MigrationWindow;
use App\Services\Courses\CourseEditableFields;
use App\Services\People\ProfileFields;
use App\Support\Courses\EditableFieldItem;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/**
 * A course's list of the fields its instructors may set (docs/design.md EVT-1, MEM-13, PRM-7): set whole
 * by a manager of courses who holds, for every person, each field's own set; every answer of a course gives
 * it; each field added asks that permission, and nobody gives what they do not hold; a field named twice,
 * one of the organization's not in use and one retired are refused; removing asks nothing more; retiring
 * one of the organization's fields takes it off every list, audited; the migration forgets the kept
 * answers of making a course; and while it is pending a course is made and changed as before.
 */
final class CourseFieldListTest extends CourseFieldsTestCase
{
    /** The migration, by its file. */
    private const string MIGRATION = 'database/migrations/2026_11_19_712101_list_the_fields_a_courses_instructors_may_set.php';

    /** Each field, with the permission its own set asks. */
    private const array FIELDS = [
        'privatePhoto' => Permission::MembersPrivatePhotoEdit,
        'dateOfBirth' => Permission::MembersPersonCorrect,
        'emergencyContact' => Permission::MembersPersonUpdate,
        'profileField' => Permission::MembersPersonUpdate,
    ];

    public function test_a_manager_who_holds_each_fields_permission_sets_the_list_and_every_answer_gives_it(): void
    {
        $field = $this->profileField(ProfileFieldVisibility::Admin);
        [, $as] = $this->signedIn([Permission::EventsCourseCreate, Permission::EventsCourseDelete, Permission::EventsCourseEdit, Permission::EventsCourseInstructorCreate, Permission::EventsCourseInstructorDelete, Permission::EventsCourseView, Permission::MembersPrivatePhotoEdit, Permission::MembersDateOfBirthEdit, Permission::MembersLegalNameEdit, Permission::MembersPersonEdit, Permission::MembersPersonSendEmailConfirmationLink]);
        $list = [['field' => 'emergencyContact'], ['field' => 'profileField', 'profileFieldKey' => $field->key], ['field' => 'privatePhoto'], ['field' => 'dateOfBirth']];

        $made = $this->callOperationFromRead('POST', '/api/v1/courses', ['name' => 'Listed course', 'instructorEditableFields' => $list], [...$as, 'Idempotency-Key' => 'course-'.$this->unknownId()->value])->assertStatus(201);
        $made->assertJsonPath('instructorEditableFields', $list);
        $id = (string) $made->json('id');
        $this->callOperation('GET', '/api/v1/courses/'.$id, headers: $as)->assertStatus(200)->assertJsonPath('instructorEditableFields', $list);

        $reordered = [['field' => 'dateOfBirth'], ['field' => 'privatePhoto']];
        $this->callOperationFromRead('PATCH', '/api/v1/courses/'.$id, ['instructorEditableFields' => $reordered], $as)->assertStatus(200)->assertJsonPath('instructorEditableFields', $reordered);
        $course = $this->stored(Course::class)->where('public_id', $id)->sole();
        $this->assertSame(2, $this->stored(CourseEditableField::class)->where('course_id', $course->id)->count());
        $this->assertTrue(DB::table('audit_entries')->where('record_type', 'courseEditableField')->where('operation_id', 'changeCourse')->where('action', 'deleted')->exists(), 'A removal is audited as any change of the course.');
    }

    public function test_each_field_added_asks_its_own_permission_and_removing_asks_nothing_more(): void
    {
        $field = $this->profileField();
        [$course] = $this->guided([]);
        foreach (self::FIELDS as $name => $permission) {
            // The members area at edit gives correcting and changing a person together, so the others are held as far as they can be.
            $held = $permission === Permission::MembersPrivatePhotoEdit ? [Permission::MembersDateOfBirthEdit, Permission::MembersLegalNameEdit, Permission::MembersPersonEdit, Permission::MembersPersonSendEmailConfirmationLink] : [Permission::MembersPrivatePhotoEdit];
            [, $as] = $this->signedIn([Permission::EventsCourseCreate, Permission::EventsCourseDelete, Permission::EventsCourseEdit, Permission::EventsCourseInstructorCreate, Permission::EventsCourseInstructorDelete, Permission::EventsCourseView, ...$held]);
            $item = ['field' => $name, ...($name === 'profileField' ? ['profileFieldKey' => $field->key] : [])];

            $this->callOperationFromRead('PATCH', '/api/v1/courses/'.$course->public_id, ['instructorEditableFields' => [$item]], $as)->assertStatus(403)
                ->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', $permission->value);
        }
        $this->assertSame(0, $this->stored(CourseEditableField::class)->where('course_id', $course->id)->count(), 'Nothing is given that the caller does not hold.');

        $this->lists($course, [self::item(InstructorEditableField::DateOfBirth)]);
        [, $manager] = $this->signedIn([Permission::EventsCourseCreate, Permission::EventsCourseDelete, Permission::EventsCourseEdit, Permission::EventsCourseInstructorCreate, Permission::EventsCourseInstructorDelete, Permission::EventsCourseView]);
        $this->callOperationFromRead('PATCH', '/api/v1/courses/'.$course->public_id, ['instructorEditableFields' => []], $manager)->assertStatus(200)->assertJsonPath('instructorEditableFields', []);
    }

    public function test_a_field_named_twice_one_not_in_use_and_one_retired_are_refused(): void
    {
        $retired = $this->profileField();
        $this->app->make(ProfileFields::class)->retire($retired);
        [$course] = $this->guided([]);
        [, $as] = $this->signedIn([Permission::EventsCourseCreate, Permission::EventsCourseDelete, Permission::EventsCourseEdit, Permission::EventsCourseInstructorCreate, Permission::EventsCourseInstructorDelete, Permission::EventsCourseView, Permission::MembersPrivatePhotoEdit, Permission::MembersDateOfBirthEdit, Permission::MembersLegalNameEdit, Permission::MembersPersonEdit, Permission::MembersPersonSendEmailConfirmationLink]);
        $patch = fn (array $list): TestResponse => $this->callOperationFromRead('PATCH', '/api/v1/courses/'.$course->public_id, ['instructorEditableFields' => $list], $as);

        $patch([['field' => 'dateOfBirth'], ['field' => 'dateOfBirth']])->assertStatus(400)->assertJsonPath('error.code', 'malformed');
        $patch([['field' => 'profileField']])->assertStatus(400)->assertJsonPath('error.code', 'malformed');
        $patch([['field' => 'profileField', 'profileFieldKey' => 'neverMade'.bin2hex(random_bytes(3))]])->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        $patch([['field' => 'profileField', 'profileFieldKey' => $retired->key]])->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        $this->assertSame(0, $this->stored(CourseEditableField::class)->where('course_id', $course->id)->count());
    }

    public function test_retiring_one_of_the_organizations_fields_takes_it_off_every_list_audited(): void
    {
        $field = $this->profileField();
        $kept = $this->profileField();
        [$one] = $this->guided([new EditableFieldItem(InstructorEditableField::ProfileField, $field->key)]);
        [$two] = $this->guided([new EditableFieldItem(InstructorEditableField::ProfileField, $kept->key), new EditableFieldItem(InstructorEditableField::ProfileField, $field->key)]);
        $rows = $this->stored(CourseEditableField::class)->where('profile_field_id', $field->id)->pluck('public_id')->all();
        $this->assertCount(2, $rows);
        [, $as] = $this->signedIn([Permission::MembersProfileFieldCreate, Permission::MembersProfileFieldDelete, Permission::MembersProfileFieldEdit]);

        $this->callOperationFromRead('DELETE', '/api/v1/profileFields/'.$field->key, headers: $this->withRowTagOf('/api/v1/profileFields', 'key', $field->key, $as))->assertStatus(200);

        $this->assertSame(0, $this->stored(CourseEditableField::class)->where('profile_field_id', $field->id)->count());
        $this->assertSame([[], [$kept->key]], array_map(fn (Course $course): array => array_map(static fn (EditableFieldItem $item): ?string => $item->profileFieldKey, $this->app->make(CourseEditableFields::class)->listsOf([$course->id])[$course->id] ?? []), [$one, $two]));
        foreach ($rows as $row) {
            $this->assertTrue(DB::table('audit_entries')->where('record_public_id', $row)->where('action', 'deleted')->where('operation_id', 'retireProfileField')->exists(), 'Each removal is audited.');
        }
    }

    public function test_the_migration_forgets_the_kept_answers_of_making_a_course_and_keeps_the_rest(): void
    {
        $tag = bin2hex(random_bytes(6));
        $now = now()->toDateTimeString();
        DB::beginTransaction();
        try {
            $migration = require base_path(self::MIGRATION);
            $this->app->make(MigrationWindow::class)->during(static function () use ($migration, $tag, $now): void {
                DB::statement('DROP TABLE course_editable_fields');
                foreach (['createCourse', 'addQueueItemNote'] as $operation) {
                    DB::table('idempotency_keys')->insert(['caller' => 'person:'.$tag, 'operation_id' => $operation, 'key' => "kept-{$operation}-{$tag}", 'request_fingerprint' => str_repeat('d', 64), 'status' => 201, 'body' => '{}', 'created_at' => $now]);
                }
                $migration->up();
                $migration->up();
            });

            $this->assertSame(['addQueueItemNote'], DB::table('idempotency_keys')->where('caller', 'person:'.$tag)->pluck('operation_id')->all());
            $this->assertNotNull(DB::scalar("SELECT to_regclass('course_editable_fields')"), 'Run twice, it makes the table once.');
        } finally {
            DB::rollBack();
        }
    }

    public function test_while_the_migration_is_pending_a_course_is_made_and_changed_and_a_list_is_refused(): void
    {
        [, $as] = $this->signedIn([Permission::EventsCourseCreate, Permission::EventsCourseDelete, Permission::EventsCourseEdit, Permission::EventsCourseInstructorCreate, Permission::EventsCourseInstructorDelete, Permission::EventsCourseView, Permission::MembersDateOfBirthEdit, Permission::MembersLegalNameEdit]);
        DB::beginTransaction();
        try {
            $this->app->make(MigrationWindow::class)->during(static function (): void {
                DB::statement('DROP TABLE course_editable_fields');
            });
            $this->app->instance(CourseEditableFields::class, new CourseEditableFields($this->app->make(ConnectionResolverInterface::class)));

            $made = $this->callOperationFromRead('POST', '/api/v1/courses', ['name' => 'Made while pending'], [...$as, 'Idempotency-Key' => 'course-'.$this->unknownId()->value])->assertStatus(201)->assertJsonPath('instructorEditableFields', []);
            $this->callOperationFromRead('PATCH', '/api/v1/courses/'.$made->json('id'), ['name' => 'Changed while pending'], $as)->assertStatus(200)->assertJsonPath('name', 'Changed while pending');
            $this->callOperationFromRead('PATCH', '/api/v1/courses/'.$made->json('id'), ['instructorEditableFields' => [['field' => 'dateOfBirth']]], $as)->assertStatus(503)->assertJsonPath('error.code', 'unavailable');
        } finally {
            DB::rollBack();
        }
    }
}
