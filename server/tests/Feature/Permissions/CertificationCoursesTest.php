<?php

declare(strict_types=1);

namespace Tests\Feature\Permissions;

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Models\Certifications\Certification;
use App\Models\Courses\Course;
use App\Services\Courses\CourseCertifications;
use App\Services\Courses\Courses;
use Database\Fixtures\AccessCheckFixture;
use Database\Fixtures\CourseFixture;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\ApiTestCase;
use Tests\Support\IntegrationKeys\KeysAlone;

/**
 * What a certification's read says of the courses (docs/design.md CERT-2, CERT-5, CERT-11, EVT-17, SEC-10):
 * the courses not retired that require it, every one to a caller who reads or manages every course and to
 * anyone else those of an audience they can come to; and the courses not retired whose instructors hold
 * it, to a caller who reads or manages every course alone, null for anyone else and for a write, and left
 * out of a row. The read costs the same statements however many courses require it. The clock is stopped at the start of
 * each test.
 */
final class CertificationCoursesTest extends RoleNeedsTestCase
{
    public function test_each_caller_is_given_the_courses_they_may_see_and_the_instructor_courses_only_where_they_read_every_course(): void
    {
        $certification = $this->carrying([]);
        $courses = $this->app->make(CourseFixture::class);
        $forEveryone = $courses->withTwoPrices();
        $forMembers = $courses->forMembers();
        $retired = $courses->forMembers();
        $this->require($certification, [$forEveryone, $forMembers, $retired]);
        $taught = $this->courseTaughtBy($certification);
        $retiredInstructors = $this->carrying([]);
        $this->retire($this->courseTaughtBy($retiredInstructors));
        $this->retire($retired);
        $path = '/api/v1/certifications/'.$certification->public_id;
        $all = self::byName([$forEveryone, $forMembers]);
        $instructors = [self::summary($taught)];

        [$admin, $adminAs] = $this->signedIn([Permission::SystemGlobalAdmin]);
        [, $courseReader] = $this->signedIn([Permission::CertificationsCertificationView, Permission::EventsCourseView]);
        [, $courseManager] = $this->signedIn([Permission::CertificationsCertificationView, Permission::EventsCourseCreate, Permission::EventsCourseDelete, Permission::EventsCourseEdit, Permission::EventsCourseInstructorCreate, Permission::EventsCourseInstructorDelete]);
        $everyCourse = [
            'a system admin' => $adminAs,
            'an admin who reads every course' => $courseReader,
            'an admin who manages every course' => $courseManager,
            'a personal token' => $this->callers->withPersonalToken($admin)['headers'],
            'an integration key that reads every course' => KeysAlone::headers($this->key([Permission::CertificationsCertificationView, Permission::EventsCourseView])),
        ];
        foreach ($everyCourse as $who => $as) {
            $read = $this->callOperation('GET', $path, headers: $as)->assertStatus(200);
            $this->assertSame([$all, $instructors], [self::courses($read, 'requiredBy.courses'), self::courses($read, 'instructorCourses')], "{$who}: every course not retired.");
        }
        $this->callOperation('GET', '/api/v1/certifications/'.$retiredInstructors->public_id, headers: $adminAs)->assertStatus(200)->assertJsonPath('instructorCourses', [])->assertJsonPath('requiredBy.courses', []);

        [, $nonmember] = $this->signedIn([Permission::CertificationsCertificationView]);
        [, $member] = $this->signedIn([Permission::CertificationsCertificationView], $this->app->make(AccessCheckFixture::class)->inGoodStanding());
        $fewer = [
            'an admin who is not a member' => [$nonmember, [self::summary($forEveryone)]],
            'an admin who is a member' => [$member, $all],
            'an integration key that does not read courses' => [KeysAlone::headers($this->key([Permission::CertificationsCertificationView])), []],
        ];
        foreach ($fewer as $who => [$as, $expected]) {
            $read = $this->callOperation('GET', $path, headers: $as)->assertStatus(200);
            $this->assertSame([$expected, null], [self::courses($read, 'requiredBy.courses'), $read->json('instructorCourses')], "{$who}: the courses of an audience they can come to, and no instructor courses.");
            $this->assertArrayHasKey('instructorCourses', (array) $read->json());
        }

        $narrowed = $this->callOperation('GET', $path, headers: $this->callers->withPersonalToken($admin, [TokenScope::CertificationsRead, TokenScope::RolePowers])['headers'])->assertStatus(200);
        $this->assertSame([[], null], [$narrowed->json('requiredBy.courses'), $narrowed->json('instructorCourses')], 'A token its person narrowed to certifications is given what that choice keeps: no course.');
        $this->callOperation('GET', $path, headers: $this->callers->signedIn($this->people->person())['headers'])->assertStatus(403);
        $this->callOperation('GET', $path)->assertStatus(401);
        $this->assertArrayNotHasKey('instructorCourses', (array) $this->callOperation('GET', '/api/v1/certifications', headers: $adminAs)->assertStatus(200)->json('items.0'), 'A row leaves it out.');
        $changed = $this->callOperation('PATCH', $path, ['description' => 'Changed.'], $this->withTagOf($path, $adminAs))->assertStatus(200);
        $this->assertNull($changed->json('instructorCourses'), 'A write gives none.');
    }

    public function test_the_read_costs_the_same_statements_however_many_courses_require_it(): void
    {
        [, $as] = $this->signedIn([Permission::CertificationsCertificationView]);
        [, $everyCourse] = $this->signedIn([Permission::CertificationsCertificationView, Permission::EventsCourseView]);
        $courses = $this->app->make(CourseFixture::class);
        $few = $this->carrying([]);
        $this->require($few, [$courses->withTwoPrices()]);
        $this->courseTaughtBy($few);
        $many = $this->carrying([]);
        $this->require($many, [$courses->withTwoPrices(), $courses->withTwoPrices(), $courses->forMembers(), $courses->forMembers()]);
        $this->courseTaughtBy($many);

        foreach (['a caller who reads every course' => $everyCourse, 'one who reads those of an audience' => $as] as $who => $headers) {
            $counts = [];
            foreach ([$few, $many] as $certification) {
                $this->callOperation('GET', '/api/v1/certifications/'.$certification->public_id, headers: $headers)->assertStatus(200);
                DB::flushQueryLog();
                DB::enableQueryLog();
                $this->callOperation('GET', '/api/v1/certifications/'.$certification->public_id, headers: $headers)->assertStatus(200);
                $counts[] = count(DB::getQueryLog());
                DB::disableQueryLog();
            }
            $this->assertSame($counts[0], $counts[1], "{$who}: the same statements for one course as for several.");
        }
    }

    /**
     * Set the courses that require a certification before registering.
     *
     * @param  Certification  $certification  The certification.
     * @param  list<Course>  $courses  The courses.
     */
    private function require(Certification $certification, array $courses): void
    {
        foreach ($courses as $course) {
            $this->app->make(CourseCertifications::class)->setRequired($course, [$certification]);
        }
    }

    /**
     * Retire a course.
     *
     * @param  Course  $course  The course.
     */
    private function retire(Course $course): void
    {
        DB::transaction(fn (): Course => $this->app->make(Courses::class)->retire($course));
    }

    /**
     * A course as the answer names it.
     *
     * @param  Course  $course  The course.
     * @return array{id: string, name: string}
     */
    private static function summary(Course $course): array
    {
        return ['id' => $course->public_id, 'name' => $course->name];
    }

    /**
     * Some courses as the answer names them, in name order.
     *
     * @param  list<Course>  $courses  The courses.
     * @return list<array{id: string, name: string}>
     */
    private static function byName(array $courses): array
    {
        usort($courses, static fn (Course $one, Course $other): int => strcasecmp($one->name, $other->name));

        return array_map(self::summary(...), $courses);
    }

    /**
     * The courses at a path of a read, without their tags.
     *
     * @param  TestResponse<Response>  $read  The read.
     * @param  string  $path  The path of the field.
     */
    private static function courses(TestResponse $read, string $path): mixed
    {
        return ApiTestCase::withoutTags($read->json($path));
    }
}
