<?php

declare(strict_types=1);

namespace Tests\Feature\Courses;

use App\Contracts\Courses\CourseStudents;
use App\Enums\Courses\RosterScope;
use App\Models\People\Person;
use App\Services\Audit\MigrationWindow;
use App\Services\Courses\Courses;
use App\Services\Courses\RosterScopeColumn;
use App\Services\Registrations\Registrations;
use App\Support\ActedBy;
use App\Support\Refusal;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Support\Facades\DB;

/**
 * Who a student is (docs/design.md EVT-1, PRM-15), the one rule the courses part answers: a person
 * registered for a class of the course that the instructor teaches now, and, where the course's roster
 * scope is `notCompleted`, for an instructor on its list, every member in good standing who has not
 * completed it. Never one who completed it, one in grace or lapsed, or a nonmember; a course that grants
 * nothing reads as `registered`. The clock stands still in each test.
 */
final class CourseStudentsTest extends StudentsTestCase
{
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
    }

    public function test_a_registrant_of_a_class_taught_is_a_student_and_one_of_another_class_of_the_course_is_not(): void
    {
        [$taught, $course] = $this->scopedClass(RosterScope::Registered);
        $other = $this->aClass(courseId: $course->public_id);
        $teacher = $this->member(null);
        $this->teach($taught, [$teacher]);
        $student = $this->registered($taught)->person_id;
        $elsewhere = $this->registered($other)->person_id;
        $member = $this->member(null)->id;

        $this->assertSame([$student], $this->among($teacher, [$student, $elsewhere, $member]));
        $this->assertSame([$student], $this->among($teacher, [$student, $elsewhere, $member], $course->id), 'The same through the one course.');
    }

    public function test_with_not_completed_a_listed_instructor_sees_members_in_good_standing_who_have_not_completed_it(): void
    {
        [, $course, $certification] = $this->scopedClass(RosterScope::NotCompleted);
        $instructor = $this->member(null);
        $this->listed($course, $instructor);
        $waiting = $this->member(null);
        $completed = $this->member(null);
        $this->holds($completed, $certification);
        $grace = $this->stored(Person::class)->whereKey($this->fixture->inGrace()->person_id)->sole();
        $lapsed = $this->stored(Person::class)->whereKey($this->fixture->lapsed()->person_id)->sole();
        $nonmember = $this->people->withSignIn();

        $this->assertSame([$waiting->id], $this->among($instructor, [$waiting->id, $completed->id, $grace->id, $lapsed->id, $nonmember->id]));
    }

    public function test_an_instructor_of_a_class_taken_off_the_list_sees_only_their_classes_registrants(): void
    {
        [$event, $course] = $this->scopedClass(RosterScope::NotCompleted);
        $teacher = $this->member(null);
        $this->teach($event, [$teacher]);
        $registrant = $this->registered($event)->person_id;
        $waiting = $this->member(null)->id;
        $this->assertSame([$registrant, $waiting], $this->among($teacher, [$registrant, $waiting]), 'On the list, both.');

        $this->unlisted($course, $teacher);

        $this->assertSame([$registrant], $this->among($teacher, [$registrant, $waiting]));
    }

    public function test_a_course_that_grants_nothing_reads_as_registered(): void
    {
        $event = $this->aClass();
        $course = $this->courseOf($event);
        $this->scope($course, RosterScope::NotCompleted);
        $instructor = $this->member(null);
        $this->teach($event, [$instructor]);
        $registrant = $this->registered($event)->person_id;
        $member = $this->member(null)->id;

        $this->assertSame([$registrant], $this->among($instructor, [$registrant, $member]));
    }

    public function test_a_person_whose_registration_is_canceled_is_no_student_of_the_class_instructor(): void
    {
        [$taught, $course] = $this->scopedClass(RosterScope::Registered);
        $teacher = $this->member(null);
        $this->teach($taught, [$teacher]);
        $kept = $this->registered($taught);
        $canceled = $this->registered($taught);
        $person = $this->stored(Person::class)->whereKey($canceled->person_id)->sole();
        $this->assertInstanceOf(Person::class, $person);
        $this->assertSame([$kept->person_id, $canceled->person_id], $this->among($teacher, [$kept->person_id, $canceled->person_id]), 'Both hold a seat before one cancels.');

        $this->assertNotInstanceOf(Refusal::class, $this->app->make(Registrations::class)->cancel($canceled, ActedBy::person($person), false, 'Cannot come.'));

        $this->assertSame([$kept->person_id], $this->among($teacher, [$kept->person_id, $canceled->person_id]));
        $this->assertSame([$kept->person_id], $this->among($teacher, [$kept->person_id, $canceled->person_id], $course->id), 'The same through the one course.');
    }

    public function test_a_retired_course_reads_as_registered(): void
    {
        [$event, $course] = $this->scopedClass(RosterScope::NotCompleted);
        $instructor = $this->member(null);
        $this->listed($course, $instructor);
        $this->teach($event, [$instructor]);
        $registrant = $this->registered($event)->person_id;
        $waiting = $this->member(null)->id;
        $this->assertSame([$registrant, $waiting], $this->among($instructor, [$registrant, $waiting]), 'Before it is retired, both.');

        $this->app->make(Courses::class)->retire($course);

        $this->assertSame([$registrant], $this->among($instructor, [$registrant, $waiting]));
    }

    public function test_while_the_migration_is_pending_every_course_reads_as_registered(): void
    {
        [$event, $course] = $this->scopedClass(RosterScope::NotCompleted);
        $instructor = $this->member(null);
        $this->teach($event, [$instructor]);
        $registrant = $this->registered($event)->person_id;
        $member = $this->member(null)->id;
        DB::beginTransaction();
        try {
            $this->app->make(MigrationWindow::class)->during(static function (): void {
                DB::statement('ALTER TABLE courses DROP COLUMN roster_scope');
            });
            $this->app->instance(RosterScopeColumn::class, new RosterScopeColumn($this->app->make(ConnectionResolverInterface::class)));
            $this->app->forgetInstance(CourseStudents::class);
            $this->app->forgetInstance(Courses::class);

            $this->assertSame([$registrant], $this->among($instructor, [$registrant, $member], $course->id));
        } finally {
            DB::rollBack();
        }
    }

    /**
     * Which of some people are an instructor's students, by the courses part's answer, in the order given.
     *
     * @param  Person  $instructor  The instructor.
     * @param  list<int>  $people  The people's row keys.
     * @param  ?int  $courseKey  The course; null for every course.
     * @return list<int>
     */
    private function among(Person $instructor, array $people, ?int $courseKey = null): array
    {
        $found = $this->app->make(CourseStudents::class)->studentsAmong($instructor->id, $people, $courseKey);

        return array_values(array_filter($people, static fn (int $key): bool => in_array($key, $found, true)));
    }
}
