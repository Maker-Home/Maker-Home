<?php

declare(strict_types=1);

namespace Tests\Feature\ClassDemand;

use App\Enums\Catalogue\Permission;
use App\Models\Courses\Course;
use App\Models\Events\Event;
use App\Services\Events\EventBook;
use App\Services\Memberships\MembershipDays;
use App\Services\Reports\ReportDefinitions;
use App\Support\Reports\ReportQuery;
use Carbon\CarbonImmutable;
use Tests\ApiTestCase;

/**
 * The report of the demand for each course over a span of days (docs/design.md REP-10, REP-1, REP-2):
 * for a course, the classes that started in the span, how many were full when they started, the median
 * hours from publishing to full, the places still waiting at the start, the offers that ran out, and the
 * requests made while no class was coming. A canceled class and one that has not started are not counted,
 * and the report is in the catalogue for a caller who reads every event.
 */
final class CourseDemandReportTest extends ClassDemandTestCase
{
    public function test_each_column_counts_the_course_s_classes_that_started_in_the_span(): void
    {
        $start = CarbonImmutable::now();
        $course = $this->demandCourse();
        $this->asked($course);
        $this->asked($course);
        // The clock stands still in a test: the classes are published a minute after the two asked, as they would be.
        $this->travel(1)->minutes();
        $quick = $this->classIn($course, 100);
        $slow = $this->classIn($course, 102);
        $missed = $this->classIn($course, 104);
        $canceled = $this->classIn($course, 106);
        $this->classIn($course, 300);
        $this->assertInstanceOf(Event::class, $this->app->make(EventBook::class)->cancel($canceled, 'The instructor is ill.'));

        $this->travel(5)->hours();
        $this->registrations->registered($quick, $this->member());
        $this->work();
        $this->join($quick, $this->visitor())->assertStatus(201);
        $this->travel(4)->hours();
        $this->registrations->registered($slow, $this->member());
        $taken = $this->registrations->registered($missed, $this->member())->registrations[0];
        $this->work();
        $offered = (string) $this->join($missed, $this->visitor())->assertStatus(201)->json('id');
        $this->cancelOne($taken);
        $this->offerSeats();
        $this->travelTo(CarbonImmutable::instance($this->entry($offered)->offer_expires_at ?? CarbonImmutable::now())->addSecond());
        $this->offerSeats();
        $this->travelTo($start->addHours(110));

        $row = $this->rowOf($course, $start);

        $this->assertSame([
            'classes' => 3,
            'fullClasses' => 2,
            'medianHoursToFull' => 7,
            'waitingAtStart' => 2,
            'offersRanOut' => 1,
            'requests' => 2,
        ], ApiTestCase::withoutTags(array_diff_key($row, ['course' => true])));
    }

    public function test_it_is_in_the_catalogue_for_a_caller_who_reads_every_event(): void
    {
        [, $admin] = $this->signedIn([Permission::ReportsReportRun, Permission::EventsEventViewAll]);

        $this->assertContains('courseDemand', array_column((array) $this->callOperation('GET', '/api/v1/reports', null, $admin)->assertStatus(200)->json('items'), 'key'));
    }

    /**
     * The report's row of a course over the days from a moment to today.
     *
     * @param  Course  $course  The course.
     * @param  CarbonImmutable  $from  A moment on the span's first day.
     * @return array<string, mixed>
     */
    private function rowOf(Course $course, CarbonImmutable $from): array
    {
        $definition = $this->app->make(ReportDefinitions::class)->find('courseDemand');
        $this->assertNotNull($definition);
        $days = $this->app->make(MembershipDays::class);
        foreach ($definition->rows(new ReportQuery($days->dayOf($from), $days->today(), $days->now()), 1000) as $row) {
            if ($row->cells['course'] === $course->name) {
                return $row->cells;
            }
        }
        $this->fail('The course has no row.');
    }
}
