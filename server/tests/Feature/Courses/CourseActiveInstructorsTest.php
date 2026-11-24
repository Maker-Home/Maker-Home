<?php

declare(strict_types=1);

namespace Tests\Feature\Courses;

use App\Contracts\Certifications\CertificationGrants;
use App\Contracts\Certifications\NewlyCertified;
use App\Contracts\EventGround\CourseInstructorList;
use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\Permission;
use App\Enums\CredentialType;
use App\Models\Certifications\Certification;
use App\Models\Courses\Course;
use App\Models\Courses\CourseActiveInstructor;
use App\Models\People\Person;
use App\Services\Audit\AuditedConnection;
use App\Services\Audit\MigrationWindow;
use App\Services\Certifications\CertificationHoldings;
use App\Services\Courses\CourseActiveInstructorReferenceHolder;
use App\Services\Courses\CourseActiveInstructorsTable;
use App\Services\Courses\CourseInstructors;
use App\Support\Api\Caller;
use App\Support\People\PersonMerge;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Who is active for a course (docs/design.md CERT-11, SEC-2, SEC-10): a row for a person on its list. An
 * instructor marks themselves active or not active while their second factor is live, an admin who manages
 * events marks anyone on the list, and nobody else marks another person: another instructor of the
 * course, a member on no list, a person taken off it, an admin who may not see the person's name, a
 * personal token and a key without the permission are each refused. A person is active at once however
 * they are certified, a renewal changes nothing, and one taken off is active no more. The list reads a
 * page's active in one statement. A merge moves the rows. The migration makes a row for each holding not
 * revoked, and while it is pending everyone on a list is active and nothing is written.
 */
final class CourseActiveInstructorsTest extends CoursesTestCase
{
    /** The migration that adds the table, by its file name. */
    private const string MIGRATION = '2026_11_18_472101_add_course_active_instructors.php';

    public function test_an_instructor_marks_themselves_not_active_and_active_again(): void
    {
        $course = $this->courses->forMembers();
        $teacher = $this->instructor($course);
        $as = $this->callers->signedIn($teacher)['headers'];

        $answer = $this->change($course, $teacher, ['active' => false], $as)->assertStatus(200)
            ->assertJsonPath('person.id', $teacher->public_id)->assertJsonPath('active', false);
        $this->assertStringContainsString('no-store', (string) $answer->headers->get('Cache-Control'));
        $this->assertFalse($this->isActive($course, $teacher));
        $this->change($course, $teacher, [], $as)->assertStatus(200)->assertJsonPath('active', false);
        $this->change($course, $teacher, ['active' => 'yes'], $as)->assertStatus(400);
        $this->change($course, $teacher, ['active' => true], $as)->assertStatus(200)->assertJsonPath('active', true);
        $this->assertTrue($this->isActive($course, $teacher));
    }

    public function test_an_admin_who_manages_events_marks_anyone_on_the_list_and_nobody_off_it(): void
    {
        $course = $this->courses->forMembers();
        $teacher = $this->instructor($course);
        [, $admin] = $this->signedIn([Permission::EventsCourseInstructorEdit, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);

        $this->change($course, $teacher, ['active' => false], $admin)->assertStatus(200)->assertJsonPath('active', false);
        $this->assertFalse($this->isActive($course, $teacher));
        $stranger = $this->people->person();
        $off = $this->change($course, $stranger, ['active' => true], $admin)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->assertSame($this->change($course, null, ['active' => true], $admin)->assertStatus(404)->json('error'), $off->json('error'));
        $this->assertFalse($this->stored(CourseActiveInstructor::class)->where('person_id', $stranger->id)->exists());
    }

    public function test_another_instructor_a_member_on_no_list_and_a_person_taken_off_it_are_not_found(): void
    {
        $course = $this->courses->forMembers();
        $teacher = $this->instructor($course);
        $colleague = $this->instructor($course);
        $member = $this->people->withSignIn();
        $gone = $this->instructor($course);
        [, $admin] = $this->courseAdmin();
        $this->callOperationFromRead('DELETE', $this->pathOf($course, $gone), headers: $admin)->assertStatus(204);

        $this->change($course, $teacher, ['active' => false], $this->callers->signedIn($colleague)['headers'])->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        [, $namingColleague] = $this->signedIn([Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView], person: $colleague);
        $this->change($course, $teacher, ['active' => false], $namingColleague)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->change($course, $member, ['active' => true], $this->callers->signedIn($member)['headers'])->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->change($course, $gone, ['active' => true], $this->callers->signedIn($gone)['headers'])->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->assertTrue($this->isActive($course, $teacher), 'Another instructor marks nobody else, even one who sees names.');
        $this->assertFalse($this->stored(CourseActiveInstructor::class)->where('course_id', $course->id)->whereIn('person_id', [$member->id, $gone->id])->exists());
    }

    public function test_an_admin_who_may_not_see_the_name_is_answered_as_for_nobody(): void
    {
        $course = $this->courses->forMembers();
        $teacher = $this->instructor($course);
        [, $blind] = $this->signedIn([Permission::EventsCourseInstructorEdit]);

        $refused = $this->change($course, $teacher, ['active' => false], $blind)->assertStatus(404);
        $this->assertSame($this->change($course, null, ['active' => false], $blind)->assertStatus(404)->json('error'), $refused->json('error'));
        $this->assertTrue($this->isActive($course, $teacher));
    }

    public function test_the_second_factor_not_live_a_personal_token_and_a_key_are_refused_and_a_key_given_it_marks(): void
    {
        $course = $this->courses->forMembers();
        $teacher = $this->instructor($course);
        $lapsed = $this->callers->signedIn($teacher, secondFactor: false)['headers'];

        $refused = $this->change($course, $teacher, ['active' => false], $lapsed)->assertStatus(403)->assertJsonPath('error.code', 'secondFactorNeeded');
        $this->assertSame('Verify with your second factor to mark yourself active or not active for a course you teach, or set one up on the security page if you have none.', $refused->json('error.message'));
        $key = new Caller(CredentialType::IntegrationKey, integrationKeyId: $this->unknownId());
        $this->assertInstanceOf(Refusal::class, $this->app->make(PermissionAnswer::class)->forRecord($key, Permission::EventsCourseInstructorEdit, Permission::EventsCourseInstructorMineEdit, $course), 'A key without the permission.');
        $this->assertTrue($this->isActive($course, $teacher));

        $this->change($course, $teacher, ['active' => false], $this->key([Permission::EventsCourseInstructorEdit, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]))->assertStatus(200)->assertJsonPath('active', false);
    }

    public function test_a_person_is_active_at_once_by_add_by_a_grant_on_the_certification_s_page_and_by_an_import(): void
    {
        $course = $this->courses->forMembers();
        [, $admin] = $this->courseAdmin();
        $added = $this->people->person();
        $this->callOperationFromRead('POST', $this->listOf($course), ['personId' => $added->public_id], $admin)->assertStatus(200)->assertJsonPath('active', true);
        $certification = $this->certificationOf($course);
        $granted = $this->people->person();
        $imported = $this->people->person();

        $this->callOperationFromRead('POST', '/api/v1/people/'.$granted->public_id.'/certificationHoldings', ['certificationId' => $certification->public_id, 'note' => 'Taught it twice under supervision.'], $admin)->assertStatus(200);
        $this->assertTrue($this->app->make(CertificationHoldings::class)->grantFromImport($imported, $certification, CarbonImmutable::now()->format('Y-m-d')));

        foreach (['by add' => $added, 'by a grant' => $granted, 'by an import' => $imported] as $how => $person) {
            $this->assertTrue($this->isActive($course, $person), $how);
        }
    }

    public function test_a_renewal_makes_no_row_and_a_person_removed_and_added_again_is_active(): void
    {
        $course = $this->courses->forMembers();
        [, $admin] = $this->courseAdmin();
        $teacher = $this->instructor($course);
        $certification = $this->certificationOf($course);
        $this->callOperationFromRead('PATCH', '/api/v1/certifications/'.$certification->public_id, ['validityDays' => 10, 'renewalOpensDays' => 5, 'renewalMethods' => ['grant']], $admin)->assertStatus(200);
        $this->assertFalse($this->app->make(CourseInstructors::class)->change($course, $teacher, false));
        $this->travelTo(now()->addDays(7));
        [, $admin] = $this->courseAdmin();

        $this->callOperationFromRead('POST', '/api/v1/people/'.$teacher->public_id.'/certificationHoldings', ['certificationId' => $certification->public_id, 'note' => 'Renewed.'], $admin)->assertStatus(200);
        $this->assertFalse($this->isActive($course, $teacher), 'A renewal leaves them as they stand.');

        $this->callOperationFromRead('DELETE', $this->pathOf($course, $teacher), headers: $admin)->assertStatus(204);
        $this->callOperationFromRead('POST', $this->listOf($course), ['personId' => $teacher->public_id], $admin)->assertStatus(200)->assertJsonPath('active', true);
        $this->assertTrue($this->isActive($course, $teacher));
        $this->travelBack();
    }

    public function test_the_list_reads_a_page_s_active_in_one_statement(): void
    {
        $course = $this->courses->forMembers();
        $resting = $this->instructor($course);
        $this->instructor($course);
        $this->instructor($course);
        $this->assertFalse($this->app->make(CourseInstructors::class)->change($course, $resting, false));
        [, $admin] = $this->courseAdmin();

        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $items = (array) $this->callOperation('GET', $this->listOf($course), headers: $admin)->assertStatus(200)->json('items');
            $statements = array_filter(DB::getQueryLog(), static fn (array $query): bool => str_contains((string) $query['query'], 'course_active_instructors'));
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
        $this->assertCount(1, $statements);
        $active = array_column(array_map(static fn (array $item): array => ['id' => $item['person']['id'], 'active' => $item['active']], $items), 'active', 'id');
        $this->assertCount(3, $active);
        $this->assertFalse($active[$resting->public_id]);
        $this->assertSame(2, count(array_filter($active)));
    }

    public function test_a_merge_moves_the_rows_to_the_person_kept(): void
    {
        $course = $this->courses->forMembers();
        $other = $this->courses->forMembers();
        $kept = $this->instructor($course);
        $merged = $this->instructor($course);
        $this->instructor($other, $merged);

        DB::transaction(function () use ($merged, $kept): void {
            $this->app->make(CourseActiveInstructorReferenceHolder::class)->moveReferences(new PersonMerge($merged, $kept, null));
        });

        $this->assertFalse($this->stored(CourseActiveInstructor::class)->where('person_id', $merged->id)->exists());
        $this->assertEqualsCanonicalizing([$course->id, $other->id], array_map(intval(...), $this->stored(CourseActiveInstructor::class)->where('person_id', $kept->id)->pluck('course_id')->all()));
    }

    public function test_the_migration_makes_a_row_for_each_holding_not_revoked_whatever_its_state(): void
    {
        $course = $this->courses->forMembers();
        [, $admin] = $this->courseAdmin();
        $expired = $this->instructor($course);
        $certification = $this->certificationOf($course);
        $this->callOperationFromRead('PATCH', '/api/v1/certifications/'.$certification->public_id, ['validityDays' => 10, 'renewalOpensDays' => 0], $admin)->assertStatus(200);
        $this->travelTo(now()->addDays(12));
        $current = $this->instructor($course);
        $revoked = $this->instructor($course);
        [, $admin] = $this->courseAdmin();
        $this->callOperationFromRead('DELETE', $this->pathOf($course, $revoked), headers: $admin)->assertStatus(204);
        $window = $this->app->make(MigrationWindow::class);

        DB::beginTransaction();
        try {
            $window->during(static function (): void {
                DB::statement('DROP TABLE course_active_instructors');
            });
            $this->tableAsked();
            $window->during(static function (): void {
                (require database_path('migrations/'.self::MIGRATION))->up();
            });

            $people = array_map(intval(...), DB::table('course_active_instructors')->where('course_id', $course->id)->orderBy('person_id')->pluck('person_id')->all());
            $this->assertEqualsCanonicalizing([$expired->id, $current->id], $people, 'An expired holding counts; a revoked one does not.');
            $connection = DB::connection();
            $this->assertInstanceOf(AuditedConnection::class, $connection);
            $made = array_filter($connection->heldAuditEntries(), static fn (object $entry): bool => $entry->actor->cause === 'migration:courseActiveInstructors' && $entry->recordType === 'courseActiveInstructor');
            $this->assertGreaterThanOrEqual(2, count($made), 'Each row through the audit trail, as the system\'s doing.');
        } finally {
            DB::rollBack();
            $this->tableAsked();
            $this->travelBack();
        }
    }

    public function test_while_the_migration_is_pending_everyone_on_a_list_is_active_and_nothing_is_written(): void
    {
        $course = $this->courses->forMembers();
        $teacher = $this->instructor($course);
        [, $admin] = $this->courseAdmin();
        $window = $this->app->make(MigrationWindow::class);

        DB::beginTransaction();
        try {
            $window->during(static function (): void {
                DB::statement('DROP TABLE course_active_instructors');
            });
            $this->tableAsked();

            $this->callOperation('GET', $this->listOf($course), headers: $admin)->assertStatus(200)->assertJsonPath('items.0.active', true);
            $added = $this->people->person();
            $this->callOperationFromRead('POST', $this->listOf($course), ['personId' => $added->public_id], $admin)->assertStatus(200)->assertJsonPath('active', true);
            $this->assertTrue($this->app->make(CertificationHoldings::class)->grantFromImport($this->people->person(), $this->certificationOf($course), CarbonImmutable::now()->format('Y-m-d')));
            $this->callOperationFromRead('DELETE', $this->pathOf($course, $added), headers: $admin)->assertStatus(204);
            $this->assertContains($teacher->id, $this->app->make(CourseInstructorList::class)->activeInstructorsOf($course->id), 'Everyone on the list is told.');
            $this->app->make(CourseActiveInstructorReferenceHolder::class)->moveReferences(new PersonMerge($teacher, $this->people->person(), null));
            $this->assertFalse(Schema::hasTable('course_active_instructors'), 'Nothing asked of a table that is not there.');
        } finally {
            DB::rollBack();
            $this->tableAsked();
        }
    }

    /**
     * Ask anew whether the table is there: a new guard, and the shared services that hold one made again.
     */
    private function tableAsked(): void
    {
        $this->app->instance(CourseActiveInstructorsTable::class, new CourseActiveInstructorsTable($this->app->make(ConnectionResolverInterface::class)));
        foreach ([NewlyCertified::class, CertificationGrants::class, CourseInstructorList::class] as $shared) {
            $this->app->forgetInstance($shared);
        }
    }

    /**
     * A person added to a course's instructors through the service, as the samples add one.
     *
     * @param  Course  $course  The course.
     * @param  ?Person  $person  Who; a new person with a sign-in when null.
     */
    private function instructor(Course $course, ?Person $person = null): Person
    {
        $person ??= $this->people->withSignIn();
        $this->assertTrue($this->app->make(CourseInstructors::class)->add(null, $course, $person));
        $course->refresh();

        return $person;
    }

    /**
     * Whether a person has a row for a course.
     *
     * @param  Course  $course  The course.
     * @param  Person  $person  The person.
     */
    private function isActive(Course $course, Person $person): bool
    {
        return $this->stored(CourseActiveInstructor::class)->where('course_id', $course->id)->where('person_id', $person->id)->exists();
    }

    /**
     * The certification a course names for its teachers.
     *
     * @param  Course  $course  The course, with an instructor added.
     */
    private function certificationOf(Course $course): Certification
    {
        return $this->stored(Certification::class)->whereKey($this->stored(Course::class)->whereKey($course->id)->value('instructor_certification_id'))->firstOrFail();
    }

    /**
     * Mark a person through the operation.
     *
     * @param  Course  $course  The course.
     * @param  ?Person  $person  The person; null for an id that names nobody.
     * @param  array<string, mixed>  $body  The body.
     * @param  array<string, string>  $as  Who calls.
     * @return TestResponse<Response>
     */
    private function change(Course $course, ?Person $person, array $body, array $as): TestResponse
    {
        return $this->callOperationFromRead('PATCH', '/api/v1/courses/'.$course->public_id.'/instructors/'.($person === null ? $this->unknownId()->value : $person->public_id), $body, $as);
    }

    /**
     * An admin who manages courses, defines, grants and revokes certifications and sees people's names.
     *
     * @return array{0: Person, 1: array<string, string>}
     */
    private function courseAdmin(): array
    {
        return $this->signedIn([Permission::EventsCourseCreate, Permission::EventsCourseDelete, Permission::EventsCourseEdit, Permission::EventsCourseInstructorCreate, Permission::EventsCourseInstructorDelete, Permission::EventsCourseView, Permission::EventsCourseInstructorView, Permission::CertificationsCertificationView, Permission::CertificationsCertificationCreate, Permission::CertificationsCertificationDelete, Permission::CertificationsCertificationEdit, Permission::CertificationsCertificationDocumentCreate, Permission::CertificationsCertificationHoldingCreate, Permission::CertificationsCertificationHoldingRevoke, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
    }

    /**
     * A key that calls alone, given some permissions, and the header that names it.
     *
     * @param  list<Permission>  $permissions  What it is given.
     * @return array<string, string>
     */
    private function key(array $permissions): array
    {
        [, $admin] = $this->signedIn([Permission::SystemIntegrationKeyCreate, Permission::SystemIntegrationKeyDelete, Permission::SystemIntegrationKeyEdit, Permission::SystemIntegrationKeyReplace, Permission::ReportsReportRunExportPersonalData, ...$permissions]);
        $key = $this->callOperationFromRead('POST', '/api/v1/integrationKeys', [
            'name' => 'Key '.$this->ids->next()->value,
            'expiresAt' => CarbonImmutable::now()->addDays(30)->utc()->format('Y-m-d\TH:i:s\Z'),
            'permissions' => array_map(static fn (Permission $permission): string => $permission->value, $permissions),
        ], $admin)->assertStatus(201)->json('key');

        return ['MH-Integration-Key' => (string) $key];
    }

    /**
     * The path of one person on a course's list.
     *
     * @param  Course  $course  The course.
     * @param  Person  $person  The person.
     */
    private function pathOf(Course $course, Person $person): string
    {
        return '/api/v1/courses/'.$course->public_id.'/instructors/'.$person->public_id;
    }

    /**
     * The path of a course's list.
     *
     * @param  Course  $course  The course.
     */
    private function listOf(Course $course): string
    {
        return '/api/v1/courses/'.$course->public_id.'/instructors';
    }
}
