<?php

declare(strict_types=1);

namespace Tests\Feature\People;

use App\Enums\Catalogue\Permission;
use App\Enums\Courses\RosterScope;
use App\Models\Courses\Course;
use App\Models\People\Person;
use App\Services\People\PersonCourseFilters;
use App\Services\People\PersonListing;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\People\PersonFilter;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Feature\Courses\StudentsTestCase;

/**
 * What the list of people costs kept to a coming registration beside a course (docs/design.md ADM-1,
 * API-5, REP-3): a page of the list, a person's place in it and a run of the people's report each read
 * the same number of statements for one person as for thirty, since the filter is one condition of the
 * list's own query and the course's rule is read once for a page or a batch.
 *
 * Its test takes seconds, so it is in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
#[Group('slow')]
final class PeopleRegistrationFilterStatementsTest extends StudentsTestCase
{
    public function test_a_page_its_neighbors_and_a_report_run_cost_the_same_for_one_registrant_and_for_thirty(): void
    {
        $this->freezeTime();
        $listing = $this->app->make(PersonListing::class);
        $courses = $this->app->make(PersonCourseFilters::class);
        [, $as] = $this->signedIn([Permission::MembersPersonIdentify, Permission::MembersPersonListView, Permission::MembersPersonView, Permission::MembersMembershipView, Permission::MembersFreeMonthGrantView, Permission::EventsEventPurchaseView, Permission::EventsEventRegistrationView, Permission::EventsEventWaitlistEntryView, Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView]);
        [$fewCourse, $fewPerson] = $this->courseWith(1);
        [$manyCourse, $manyPerson] = $this->courseWith(30);
        $filter = static fn (Course $course): PersonFilter => $courses->forCourses(new PersonFilter(hasComingRegistration: true), [PersonCourseFilters::REGISTERED_FOR => $course]);
        $run = fn (Course $course): int => $this->statementsOf(function () use ($course, $as): void {
            $this->callOperation('POST', '/api/v1/reports/peopleList/runs', ['parameters' => ['hasComingRegistration' => 'true', 'registeredForCourseId' => $course->public_id]], $as)->assertStatus(202)->assertJsonPath('state', 'done');
        });

        $page = $listing->page($filter($manyCourse), new PageRequest(limit: 100));
        $this->assertInstanceOf(Page::class, $page);
        $this->assertCount(30, $page->items, 'The page holds the thirty.');
        $this->assertSame(
            $this->statementsOf(static fn (): mixed => $listing->page($filter($fewCourse), new PageRequest(limit: 100))),
            $this->statementsOf(static fn (): mixed => $listing->page($filter($manyCourse), new PageRequest(limit: 100))),
            'A page costs the same.',
        );
        $this->assertSame(
            $this->statementsOf(static fn (): mixed => $listing->neighbors($filter($fewCourse), $fewPerson)),
            $this->statementsOf(static fn (): mixed => $listing->neighbors($filter($manyCourse), $manyPerson)),
            'A person\'s neighbors cost the same.',
        );
        $run($fewCourse);
        $this->assertSame($run($fewCourse), $run($manyCourse), 'A run of the report costs the same.');
    }

    /**
     * A course with as many people registered for its coming classes.
     *
     * @param  int  $count  How many.
     * @return array{0: Course, 1: Person} The course, and one of its registrants.
     */
    private function courseWith(int $count): array
    {
        [$event, $course] = $this->scopedClass(RosterScope::Registered);
        $classes = [$event];
        // A class seats ten.
        while (count($classes) * 10 < $count) {
            $classes[] = $this->aClass(courseId: $course->public_id);
        }
        $registrant = 0;
        for ($index = 0; $index < $count; $index++) {
            $registrant = $this->registered($classes[intdiv($index, 10)], $this->member(null))->person_id;
        }

        return [$course, $this->stored(Person::class)->whereKey($registrant)->sole()];
    }

    /**
     * How many statements something ran.
     *
     * @param  \Closure(): mixed  $work  What runs.
     */
    private function statementsOf(\Closure $work): int
    {
        $count = 0;
        DB::listen(static function () use (&$count): void {
            $count++;
        });
        $work();

        // The listener stays for the test, and what it counts later is not returned.
        return $count;
    }
}
