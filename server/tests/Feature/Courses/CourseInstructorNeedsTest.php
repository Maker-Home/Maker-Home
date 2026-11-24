<?php

declare(strict_types=1);

namespace Tests\Feature\Courses;

use App\Contracts\Certifications\CertificationGrants;
use App\Contracts\Certifications\NewlyCertified;
use App\Contracts\EventGround\CourseInstructorList;
use App\Enums\Catalogue\Permission;
use App\Models\Courses\Course;
use App\Models\People\Person;
use App\Services\Audit\MigrationWindow;
use App\Services\Courses\CourseActiveInstructorsTable;
use App\Services\Courses\CourseInstructors;
use App\Support\Courses\CourseSettings;
use App\Support\Settings\SettingChecks;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Support\Facades\DB;
use Tests\ApiTestCase;

/**
 * A course that needs more instructors, and the caller as an instructor of a course (docs/design.md
 * EVT-41, CERT-11, API-5, SEC-10): a course not retired needs more while the people active for it number
 * the setting or fewer, and every reader is given it; a page of courses reads it in one statement, and
 * the caller as an instructor of each in a fixed number. The list keeps the courses that need more, or
 * those that do not, and the courses a person is on the list of instructors of: the caller's own person
 * from anyone, another person only from a caller who sees the instructors of every course, and from anyone
 * else that is refused as a missing permission is and counted so, before anything is read. While the
 * migration that adds who is active is pending, everyone on a list counts as active.
 */
final class CourseInstructorNeedsTest extends CoursesTestCase
{
    public function test_a_course_needs_more_instructors_under_the_setting_and_at_it_and_not_over_it_for_every_reader(): void
    {
        $none = $this->courses->withTwoPrices();
        $one = $this->courses->withTwoPrices();
        $two = $this->courses->withTwoPrices();
        $this->instructor($one);
        $this->instructor($two);
        $this->instructor($two);
        [, $reader] = $this->signedIn();

        $this->assertSame([true, true, false], [$this->needs($none, $reader), $this->needs($one, $reader), $this->needs($two, $reader)]);
    }

    public function test_the_setting_at_zero_and_changed_moves_where_a_course_needs_more(): void
    {
        $none = $this->courses->withTwoPrices();
        $one = $this->courses->withTwoPrices();
        $two = $this->courses->withTwoPrices();
        $this->instructor($one);
        $this->instructor($two);
        $this->instructor($two);
        [, $reader] = $this->signedIn();

        $this->settings->set(CourseSettings::NEEDS_MORE_INSTRUCTORS_THRESHOLD, 0);
        $this->assertSame([true, false, false], [$this->needs($none, $reader), $this->needs($one, $reader), $this->needs($two, $reader)]);
        $this->settings->set(CourseSettings::NEEDS_MORE_INSTRUCTORS_THRESHOLD, 2);
        $this->assertSame([true, true, true], [$this->needs($none, $reader), $this->needs($one, $reader), $this->needs($two, $reader)]);
    }

    public function test_a_retired_course_never_needs_more(): void
    {
        $course = $this->courses->withTwoPrices();
        [, $admin] = $this->courseAdmin();
        $this->assertTrue($this->needs($course, $admin));

        $this->callOperationFromRead('DELETE', '/api/v1/courses/'.$course->public_id, headers: $admin)->assertStatus(200);

        $this->assertFalse($this->needs($course, $admin));
    }

    public function test_an_instructor_marked_not_active_or_taken_off_leaves_the_course_needing_more(): void
    {
        $resting = $this->courses->withTwoPrices();
        $restingOne = $this->instructor($resting);
        $this->instructor($resting);
        $left = $this->courses->withTwoPrices();
        $leaving = $this->instructor($left);
        $this->instructor($left);
        [, $admin] = $this->courseAdmin();
        $this->assertSame([false, false], [$this->needs($resting, $admin), $this->needs($left, $admin)]);

        $this->assertFalse($this->app->make(CourseInstructors::class)->change($resting, $restingOne, false));
        $this->callOperationFromRead('DELETE', '/api/v1/courses/'.$left->public_id.'/instructors/'.$leaving->public_id, headers: $admin)->assertStatus(204);

        $this->assertSame([true, true], [$this->needs($resting, $admin), $this->needs($left, $admin)]);
    }

    public function test_the_filter_keeps_the_courses_that_need_more_or_those_that_do_not_and_the_pages_stay_whole(): void
    {
        $none = $this->courses->withTwoPrices();
        $two = $this->courses->withTwoPrices();
        $this->instructor($two);
        $this->instructor($two);
        $alsoNone = $this->courses->withTwoPrices();
        [, $reader] = $this->signedIn();
        $mine = [$none->public_id, $two->public_id, $alsoNone->public_id];

        $this->assertSame([$none->public_id, $alsoNone->public_id], $this->idsAmong($mine, 'needsMoreInstructors=true', $reader));
        $this->assertSame([$two->public_id], $this->idsAmong($mine, 'needsMoreInstructors=false', $reader));
        $this->assertSame($mine, $this->idsAmong($mine, '', $reader));
        $this->callOperation('GET', '/api/v1/courses?needsMoreInstructors=maybe', headers: $reader)->assertStatus(400);
    }

    public function test_yours_says_whether_the_caller_is_on_the_list_and_active_retired_courses_included(): void
    {
        $course = $this->courses->withTwoPrices();
        $retired = $this->courses->withTwoPrices();
        $teacher = $this->instructor($course);
        [$admin, $adminAs] = $this->courseAdmin();
        $this->instructor($retired, $admin);
        $this->callOperationFromRead('DELETE', '/api/v1/courses/'.$retired->public_id, headers: $adminAs)->assertStatus(200);
        $as = $this->callers->signedIn($teacher)['headers'];
        $stranger = $this->callers->signedIn($this->people->withSignIn())['headers'];

        $this->assertSame(['active' => true], ApiTestCase::withoutTags($this->read($course, $as)['yours']['instructor']));
        $this->assertSame(['active' => true], ApiTestCase::withoutTags($this->read($retired, $adminAs)['yours']['instructor']), 'A retired course read by its id.');
        $this->assertNull($this->read($course, $stranger)['yours']['instructor']);
        $this->assertFalse($this->app->make(CourseInstructors::class)->change($course, $teacher, false));
        $this->assertSame(['active' => false], ApiTestCase::withoutTags($this->read($course, $as)['yours']['instructor']));
    }

    public function test_a_page_reads_whether_each_needs_more_in_one_statement_and_the_caller_as_an_instructor_in_the_same_however_many_they_teach(): void
    {
        // The courses an earlier test of the run left are read too, so the courses taught are taken from the page itself.
        $this->freezeTime();
        for ($made = 0; $made < 4; $made++) {
            $this->courses->withTwoPrices();
        }
        $onPage = (array) $this->callOperation('GET', '/api/v1/courses?limit=20', headers: $this->callers->signedIn($this->people->withSignIn())['headers'])->assertStatus(200)->json('items');
        $courses = array_map(fn (mixed $item): Course => $this->stored(Course::class)->where('public_id', is_array($item) ? $item['id'] ?? null : null)->sole(), array_slice($onPage, 0, 4));
        $this->assertCount(4, $courses);
        $one = $this->instructor($courses[0]);
        $all = $this->instructor($courses[0]);
        foreach (array_slice($courses, 1) as $course) {
            $this->instructor($course, $all);
        }
        $read = fn (Person $person): array => $this->statementsOfAPage($this->callers->signedIn($person)['headers']);

        [$oneTotal, $oneNeeds, $oneYours] = $read($one);
        [$allTotal, $allNeeds, $allYours] = $read($all);

        $this->assertSame([1, 1], [$oneNeeds, $allNeeds], 'Whether each needs more, in one statement for the page.');
        $this->assertSame([1, 1], [$oneYours, $allYours], 'The courses the caller is on the list of, in one statement after their person.');
        $this->assertSame($oneTotal, $allTotal, 'One course taught costs what four do.');
    }

    public function test_the_setting_is_never_under_zero(): void
    {
        $checks = $this->app->make(SettingChecks::class);

        $this->assertNull($checks->problem(CourseSettings::NEEDS_MORE_INSTRUCTORS_THRESHOLD, 0));
        $this->assertNull($checks->problem(CourseSettings::NEEDS_MORE_INSTRUCTORS_THRESHOLD, 1));
        $this->assertSame('This setting is a whole number of at least 0.', $checks->problem(CourseSettings::NEEDS_MORE_INSTRUCTORS_THRESHOLD, -1));
    }

    public function test_while_the_migration_is_pending_everyone_on_a_list_counts_as_active(): void
    {
        $course = $this->courses->withTwoPrices();
        $resting = $this->instructor($course);
        $this->instructor($course);
        $this->assertFalse($this->app->make(CourseInstructors::class)->change($course, $resting, false));
        $as = $this->callers->signedIn($resting)['headers'];
        $window = $this->app->make(MigrationWindow::class);

        DB::beginTransaction();
        try {
            $window->during(static function (): void {
                DB::statement('DROP TABLE course_active_instructors');
            });
            $this->tableAsked();

            $answer = $this->read($course, $as);
            $this->assertFalse($answer['needsMoreInstructors']);
            $this->assertSame(['active' => true], ApiTestCase::withoutTags($answer['yours']['instructor']));
            $this->assertSame([$course->public_id], $this->idsAmong([$course->public_id], 'needsMoreInstructors=false', $as));
        } finally {
            DB::rollBack();
            $this->tableAsked();
        }
    }

    public function test_one_s_own_id_is_taken_from_a_member_an_instructor_and_an_admin(): void
    {
        $course = $this->courses->withTwoPrices();
        $other = $this->courses->withTwoPrices();
        $teacher = $this->instructor($course);
        [$member, $memberAs] = $this->signedIn();
        [$admin, $adminAs] = $this->signedIn([Permission::EventsCourseView, Permission::EventsCourseCreate, Permission::EventsCourseDelete, Permission::EventsCourseEdit, Permission::EventsCourseInstructorCreate, Permission::EventsCourseInstructorDelete]);
        $this->instructor($other, $admin);
        $mine = [$course->public_id, $other->public_id];

        $this->assertSame([$course->public_id], $this->idsAmong($mine, 'instructorId='.$teacher->public_id, $this->callers->signedIn($teacher)['headers']));
        $this->assertSame([], $this->idsAmong($mine, 'instructorId='.$member->public_id, $memberAs));
        $this->assertSame([$other->public_id], $this->idsAmong($mine, 'instructorId='.$admin->public_id, $adminAs));
    }

    public function test_another_s_id_is_taken_with_the_permission_and_an_id_that_names_nobody_lists_nothing(): void
    {
        $course = $this->courses->withTwoPrices();
        $teacher = $this->instructor($course);
        [, $admin] = $this->signedIn([Permission::EventsCourseInstructorView]);

        $this->assertSame([$course->public_id], $this->idsAmong([$course->public_id], 'instructorId='.$teacher->public_id, $admin));
        $this->callOperation('GET', '/api/v1/courses?instructorId='.$this->unknownId()->value, headers: $admin)->assertStatus(200)->assertJsonPath('items', [])->assertJsonPath('nextCursor', null);
    }

    public function test_another_s_id_without_the_permission_is_refused_and_counted_the_same_whether_or_not_they_teach(): void
    {
        $course = $this->courses->withTwoPrices();
        $teacher = $this->instructor($course);
        $teachesNothing = $this->people->withSignIn();
        $colleague = $this->instructor($course);
        [, $member] = $this->signedIn();

        $errors = [];
        foreach (['a member' => $member, 'another instructor' => $this->callers->signedIn($colleague)['headers']] as $who => $as) {
            foreach ([$teacher, $teachesNothing] as $named) {
                $before = $this->refusalsCounted();
                $refused = $this->callOperation('GET', '/api/v1/courses?instructorId='.$named->public_id, headers: $as)->assertStatus(403)
                    ->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', Permission::EventsCourseInstructorView->value);
                $this->assertAnswersAsDeclared($refused);
                $this->assertSame($before + 1, $this->refusalsCounted(), $who);
                $errors[] = $refused->json('error');
            }
        }
        $this->assertSame([$errors[0]], array_values(array_unique($errors, SORT_REGULAR)), 'The same refusal whoever is named.');
    }

    public function test_another_s_id_is_refused_while_the_powers_are_not_live(): void
    {
        $course = $this->courses->withTwoPrices();
        $teacher = $this->instructor($course);
        [$admin] = $this->signedIn([Permission::EventsCourseInstructorView]);
        $notLive = $this->callers->signedIn($admin, secondFactor: false)['headers'];
        $before = $this->refusalsCounted();

        $this->callOperation('GET', '/api/v1/courses?instructorId='.$teacher->public_id, headers: $notLive)->assertStatus(403)->assertJsonPath('error.code', 'secondFactorNeeded');

        $this->assertSame($before + 1, $this->refusalsCounted());
    }

    public function test_a_key_has_no_person_of_its_own_and_is_taken_only_with_the_permission(): void
    {
        $course = $this->courses->withTwoPrices();
        $teacher = $this->instructor($course);
        $without = $this->key([Permission::EventsCourseView]);
        $with = $this->key([Permission::EventsCourseView, Permission::EventsCourseInstructorView]);

        $this->callOperation('GET', '/api/v1/courses?instructorId='.$teacher->public_id, headers: $without)->assertStatus(403)
            ->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', Permission::EventsCourseInstructorView->value);
        $this->assertSame([$course->public_id], $this->idsAmong([$course->public_id], 'instructorId='.$teacher->public_id, $with));
    }

    /**
     * Whether a course needs more instructors, as a caller reads it by its id.
     *
     * @param  Course  $course  The course.
     * @param  array<string, string>  $as  Who calls.
     */
    private function needs(Course $course, array $as): bool
    {
        $needs = $this->read($course, $as)['needsMoreInstructors'];
        $this->assertIsBool($needs);

        return $needs;
    }

    /**
     * A course as a caller reads it by its id.
     *
     * @param  Course  $course  The course.
     * @param  array<string, string>  $as  Who calls.
     * @return array<string, mixed>
     */
    private function read(Course $course, array $as): array
    {
        /** @var array<string, mixed> */
        return (array) $this->callOperation('GET', '/api/v1/courses/'.$course->public_id, headers: $as)->assertStatus(200)->json();
    }

    /**
     * How many statements one read of a page of courses makes, after the same read once before: in all,
     * those that ask whether each needs more instructors, and those that ask which the caller is on the
     * list of instructors of.
     *
     * @param  array<string, string>  $as  Who calls.
     * @return array{0: int, 1: int, 2: int}
     */
    private function statementsOfAPage(array $as): array
    {
        $path = '/api/v1/courses?limit=20';
        $this->callOperation('GET', $path, headers: $as)->assertStatus(200);
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $this->callOperation('GET', $path, headers: $as)->assertStatus(200);
            $log = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
        $naming = static fn (string $text): int => count(array_filter($log, static fn (array $query): bool => str_contains((string) $query['query'], $text)));

        return [count($log), $naming('needs_more_instructors'), $naming('AS active')];
    }

    /**
     * The ids among some that the list gives with a filter, in the list's order, every page read two at a
     * time.
     *
     * @param  list<string>  $among  The course ids looked for.
     * @param  string  $filter  The filter of the query; empty for none.
     * @param  array<string, string>  $as  Who calls.
     * @return list<string>
     */
    private function idsAmong(array $among, string $filter, array $as): array
    {
        $ids = [];
        $cursor = null;
        do {
            $response = $this->callOperation('GET', '/api/v1/courses?limit=2'.($filter === '' ? '' : '&'.$filter).($cursor === null ? '' : '&cursor='.$cursor), headers: $as)->assertStatus(200);
            $page = (array) $response->json('items');
            $next = $response->json('nextCursor');
            $cursor = is_string($next) ? $next : null;
            if ($cursor !== null) {
                $this->assertCount(2, $page, 'A page before the last is full.');
            }
            foreach ($page as $item) {
                $id = is_array($item) ? (string) ($item['id'] ?? '') : '';
                if (in_array($id, $among, true)) {
                    $ids[] = $id;
                }
            }
        } while ($cursor !== null);
        $order = array_flip($among);
        usort($ids, static fn (string $one, string $other): int => $order[$one] <=> $order[$other]);

        return $ids;
    }

    /**
     * A person added to a course's instructors through the service, active at once.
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
     * An admin who manages and reads every course and sees who teaches them and their names.
     *
     * @return array{0: Person, 1: array<string, string>}
     */
    private function courseAdmin(): array
    {
        return $this->signedIn([Permission::EventsCourseCreate, Permission::EventsCourseDelete, Permission::EventsCourseEdit, Permission::EventsCourseInstructorCreate, Permission::EventsCourseInstructorDelete, Permission::EventsCourseView, Permission::EventsCourseInstructorView, Permission::CertificationsCertificationView, Permission::CertificationsCertificationCreate, Permission::CertificationsCertificationDelete, Permission::CertificationsCertificationEdit, Permission::CertificationsCertificationDocumentCreate, Permission::CertificationsCertificationHoldingCreate, Permission::CertificationsCertificationHoldingRevoke, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
    }

    /**
     * Every refusal for a missing permission counted so far (SEC-28).
     */
    private function refusalsCounted(): int
    {
        return (int) DB::table('security_events')->where('type', 'permissionRefused')->sum('count');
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
     * Ask anew whether the table is there: a new guard, and the shared services that hold one made again.
     */
    private function tableAsked(): void
    {
        $this->app->instance(CourseActiveInstructorsTable::class, new CourseActiveInstructorsTable($this->app->make(ConnectionResolverInterface::class)));
        foreach ([NewlyCertified::class, CertificationGrants::class, CourseInstructorList::class] as $shared) {
            $this->app->forgetInstance($shared);
        }
    }
}
