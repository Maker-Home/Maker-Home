<?php

declare(strict_types=1);

namespace Tests\Feature\Courses;

use App\Enums\Catalogue\Permission;
use App\Enums\Courses\RosterScope;
use App\Models\Courses\Course;
use App\Services\Audit\MigrationWindow;
use App\Services\Courses\RosterScopeColumn;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Support\Facades\DB;

/**
 * A course's roster scope (docs/design.md EVT-1): whom its instructors see. A course starts `registered`,
 * a manager of courses sets and changes it and every course answer gives it; `notCompleted` is refused to
 * a caller who does not list every person, and to a course that grants no certification; the kept answers
 * of making a course are forgotten by its migration; and while that migration is pending, a course is made
 * and changed as before.
 */
final class RosterScopeTest extends StudentsTestCase
{
    /** The migration, by its file. */
    private const string MIGRATION = 'database/migrations/2026_11_19_707101_give_a_course_a_roster_scope.php';

    public function test_a_manager_of_courses_who_lists_everyone_sets_and_changes_it(): void
    {
        [, $as] = $this->signedIn([Permission::EventsCourseCreate, Permission::EventsCourseDelete, Permission::EventsCourseEdit, Permission::EventsCourseInstructorCreate, Permission::EventsCourseInstructorDelete, Permission::EventsCourseView, Permission::MembersPersonIdentify, Permission::MembersPersonListView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $made = $this->callOperationFromRead('POST', '/api/v1/courses', ['name' => 'Scoped course'], [...$as, 'Idempotency-Key' => 'course-'.$this->unknownId()->value])->assertStatus(201)->assertJsonPath('rosterScope', 'registered');
        $course = $this->stored(Course::class)->where('public_id', $made->json('id'))->sole();
        $this->certificationOf($course);

        $this->callOperationFromRead('PATCH', '/api/v1/courses/'.$course->public_id, ['rosterScope' => 'notCompleted'], $as)->assertStatus(200)->assertJsonPath('rosterScope', 'notCompleted');
        $this->callOperation('GET', '/api/v1/courses/'.$course->public_id, headers: $as)->assertStatus(200)->assertJsonPath('rosterScope', 'notCompleted');
        $this->assertSame(RosterScope::NotCompleted, $this->stored(Course::class)->whereKey($course->id)->sole()->roster_scope);
        $this->assertTrue(DB::table('audit_entries')->where('record_public_id', $course->public_id)->where('operation_id', 'changeCourse')->exists(), 'Audited as any change of a course.');
        $this->callOperationFromRead('PATCH', '/api/v1/courses/'.$course->public_id, ['rosterScope' => 'registered'], $as)->assertStatus(200)->assertJsonPath('rosterScope', 'registered');
    }

    public function test_not_completed_is_refused_without_the_list_of_everyone_and_on_a_course_that_grants_nothing(): void
    {
        [, $manager] = $this->signedIn([Permission::EventsCourseCreate, Permission::EventsCourseDelete, Permission::EventsCourseEdit, Permission::EventsCourseInstructorCreate, Permission::EventsCourseInstructorDelete, Permission::EventsCourseView]);
        [, $lister] = $this->signedIn([Permission::EventsCourseCreate, Permission::EventsCourseDelete, Permission::EventsCourseEdit, Permission::EventsCourseInstructorCreate, Permission::EventsCourseInstructorDelete, Permission::EventsCourseView, Permission::MembersPersonIdentify, Permission::MembersPersonListView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $grants = $this->courseOf($this->aClass());
        $this->certificationOf($grants);
        $nothing = $this->courseOf($this->aClass());

        $this->callOperationFromRead('PATCH', '/api/v1/courses/'.$grants->public_id, ['rosterScope' => 'notCompleted'], $manager)->assertStatus(403)
            ->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', Permission::MembersPersonList->value);
        $this->callOperationFromRead('PATCH', '/api/v1/courses/'.$nothing->public_id, ['rosterScope' => 'notCompleted'], $lister)->assertStatus(422)
            ->assertJsonPath('error.code', 'courseGrantsNothing')->assertJsonPath('error.message', 'A course that grants no certification can\'t show its instructors members who have not completed it.');
        $this->callOperationFromRead('POST', '/api/v1/courses', ['name' => 'Scoped from the start', 'rosterScope' => 'notCompleted'], [...$lister, 'Idempotency-Key' => 'course-'.$this->unknownId()->value])->assertStatus(422)->assertJsonPath('error.code', 'courseGrantsNothing');

        $this->assertSame([RosterScope::Registered, RosterScope::Registered], [$this->stored(Course::class)->whereKey($grants->id)->sole()->roster_scope, $this->stored(Course::class)->whereKey($nothing->id)->sole()->roster_scope], 'Nothing is changed.');
    }

    public function test_the_migration_forgets_the_kept_answers_of_making_a_course_and_keeps_the_rest(): void
    {
        $tag = bin2hex(random_bytes(6));
        $now = now()->toDateTimeString();
        DB::beginTransaction();
        try {
            $migration = require base_path(self::MIGRATION);
            $this->app->make(MigrationWindow::class)->during(static function () use ($migration, $tag, $now): void {
                DB::statement('ALTER TABLE courses DROP COLUMN roster_scope');
                foreach (['createCourse', 'addQueueItemNote'] as $operation) {
                    DB::table('idempotency_keys')->insert(['caller' => 'person:'.$tag, 'operation_id' => $operation, 'key' => "kept-{$operation}-{$tag}", 'request_fingerprint' => str_repeat('d', 64), 'status' => 201, 'body' => '{}', 'created_at' => $now]);
                }
                $migration->up();
            });

            $this->assertSame(['addQueueItemNote'], DB::table('idempotency_keys')->where('caller', 'person:'.$tag)->pluck('operation_id')->all());
            $this->assertSame(0, DB::table('courses')->where('roster_scope', '<>', 'registered')->count(), 'Every course there takes registered.');
        } finally {
            DB::rollBack();
        }
    }

    public function test_while_the_migration_is_pending_a_course_is_made_and_changed(): void
    {
        [, $as] = $this->signedIn([Permission::EventsCourseCreate, Permission::EventsCourseDelete, Permission::EventsCourseEdit, Permission::EventsCourseInstructorCreate, Permission::EventsCourseInstructorDelete, Permission::EventsCourseView, Permission::MembersPersonIdentify, Permission::MembersPersonListView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        DB::beginTransaction();
        try {
            $this->app->make(MigrationWindow::class)->during(static function (): void {
                DB::statement('ALTER TABLE courses DROP COLUMN roster_scope');
            });
            $this->app->instance(RosterScopeColumn::class, new RosterScopeColumn($this->app->make(ConnectionResolverInterface::class)));

            $made = $this->callOperationFromRead('POST', '/api/v1/courses', ['name' => 'Made while pending'], [...$as, 'Idempotency-Key' => 'course-'.$this->unknownId()->value])->assertStatus(201)->assertJsonPath('rosterScope', 'registered');
            $this->callOperationFromRead('PATCH', '/api/v1/courses/'.$made->json('id'), ['name' => 'Changed while pending', 'rosterScope' => 'registered'], $as)->assertStatus(200)
                ->assertJsonPath('name', 'Changed while pending')->assertJsonPath('rosterScope', 'registered');
        } finally {
            DB::rollBack();
        }
    }
}
