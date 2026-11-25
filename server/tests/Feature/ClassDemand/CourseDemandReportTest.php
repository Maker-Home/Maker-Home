<?php

declare(strict_types=1);

namespace Tests\Feature\ClassDemand;

use App\Enums\Catalogue\Permission;
use App\Enums\Imports\ImportLinkType;
use App\Enums\Integrations\PluginState;
use App\Models\Courses\Course;
use App\Models\Events\Event;
use App\Models\Imports\ImportLink;
use App\Models\Integrations\PluginRecord;
use App\Services\ClassDemand\ClassDemand;
use App\Services\Events\EventBook;
use App\Services\Memberships\MembershipDays;
use App\Services\Reports\ReportDefinitions;
use App\Support\ClassDemand\ClassDemandSettings;
use App\Support\Reports\ReportQuery;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\ApiTestCase;

/**
 * The report of the demand for each course over a span of days (docs/design.md REP-10, REP-1, REP-2):
 * for a course, the classes that started in the span, how many were full when they started, the median
 * hours from publishing to full, the places still waiting at the start, the offers that ran out, and the
 * requests made while no class was coming, a class brought in by an import left out of the hours, and whether it was meeting demand at the moment the run is
 * for, by the demand board's rule. A canceled class and one that has not started are not counted, and the
 * report is in the catalogue for a caller who reads every event.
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
            'notMeetingDemand' => true,
        ], ApiTestCase::withoutTags(array_diff_key($row, ['course' => true])));
    }

    public function test_a_class_brought_in_by_an_import_is_left_out_of_the_hours_to_full(): void
    {
        $start = CarbonImmutable::now();
        $course = $this->demandCourse();
        $brought = $this->classIn($course, 100);
        $made = $this->classIn($course, 102);
        $this->travel(5)->hours();
        $this->registrations->registered($brought, $this->member());
        $this->travel(4)->hours();
        $this->registrations->registered($made, $this->member());
        DB::transaction(static function () use ($brought): void {
            $source = new PluginRecord(['name' => 'Source'.bin2hex(random_bytes(4)), 'state' => PluginState::InUse, 'manifest_version' => '1.0.0', 'manifest_hash' => str_repeat('a', 64)]);
            $source->save();
            (new ImportLink(['plugin_id' => $source->id, 'type' => ImportLinkType::Event, 'source_reference' => 'e-'.bin2hex(random_bytes(5)), 'event_id' => $brought->id]))->save();
        });
        $this->travelTo($start->addHours(110));

        $row = $this->rowOf($course, $start);

        $this->assertSame([2, 2, 9], [$row['classes'], $row['fullClasses'], $row['medianHoursToFull']], 'Both count and are full; only the class made here gives its hours.');
    }

    public function test_whether_it_meets_demand_at_a_moment_leaves_out_a_class_published_started_or_canceled_after_it(): void
    {
        $start = CarbonImmutable::now();
        $this->settings->set(ClassDemandSettings::CLASSES, 1);
        $this->settings->set(ClassDemandSettings::CLASSES_WAITING, 1);
        $course = $this->demandCourse();
        $waited = $this->filledClass($course, 24, 1);
        $this->travelTo($start->addHours(24)->addMinutes(30));
        $then = CarbonImmutable::now()->toDateTimeImmutable();
        $this->travel(5)->minutes();
        $this->assertInstanceOf(Event::class, $this->app->make(EventBook::class)->cancel($waited, 'The instructor is ill.'));
        $this->classIn($course, 2);
        $this->travelTo($start->addHours(30));

        $this->assertFalse($this->rowOf($course, $start)['notMeetingDemand'], 'Now the class that had a place waiting is canceled, and the last to start had none.');
        $this->assertTrue($this->rowOf($course, $start, $then)['notMeetingDemand'], 'Then it was not canceled, and the later class was neither published nor started.');
        $this->assertSame(['classesWaiting' => 1, 'notMeetingDemand' => true], $this->app->make(ClassDemand::class)->unmetAt($then, [$course->id])[$course->id]);
    }

    public function test_whether_it_meets_demand_is_withheld_from_a_reader_who_does_not_see_every_course_s_demand(): void
    {
        $start = CarbonImmutable::now();
        $this->settings->set(ClassDemandSettings::CLASSES, 1);
        $this->settings->set(ClassDemandSettings::CLASSES_WAITING, 1);
        $course = $this->demandCourse();
        $this->filledClass($course, 24, 1);
        $this->travelTo($start->addHours(30));
        $days = $this->app->make(MembershipDays::class);
        $period = ['from' => $days->dayOf($start), 'to' => $days->today()];
        // A role and a key are each given the permissions named.
        $events = $this->key([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::EventsEventView, Permission::EventsEventPublisherView]);
        [, $demand] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::EventsEventView, Permission::EventsEventPublisherView, Permission::EventsDemandView]);

        $withheld = $this->runRowOf($course, $period, $events);
        $shown = $this->runRowOf($course, $period, $demand);

        $this->assertSame([1, null], [$withheld['classes'], $withheld['notMeetingDemand']], 'The column is there, its cell empty.');
        $this->assertTrue($shown['notMeetingDemand']);
    }

    public function test_it_is_in_the_catalogue_for_a_caller_who_reads_every_event(): void
    {
        [, $admin] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::EventsEventView, Permission::EventsEventPublisherView]);

        $this->assertContains('courseDemand', array_column((array) $this->callOperation('GET', '/api/v1/reports', null, $admin)->assertStatus(200)->json('items'), 'key'));
    }

    /**
     * The report's row of a course over the days from a moment to today, read now or at a moment before.
     *
     * @param  Course  $course  The course.
     * @param  CarbonImmutable  $from  A moment on the span's first day.
     * @param  ?\DateTimeImmutable  $at  The moment it is read at; null for now.
     * @return array<string, mixed>
     */
    private function rowOf(Course $course, CarbonImmutable $from, ?\DateTimeImmutable $at = null): array
    {
        $definition = $this->app->make(ReportDefinitions::class)->find('courseDemand');
        $this->assertNotNull($definition);
        $days = $this->app->make(MembershipDays::class);
        $at ??= $days->now();
        foreach ($definition->rows(new ReportQuery($days->dayOf($from), $days->dayOf($at), $at), 1000) as $row) {
            if ($row->cells['course'] === $course->name) {
                return $row->cells;
            }
        }
        $this->fail('The course has no row.');
    }

    /**
     * An integration key made through the operation by an admin who holds what it is given: running
     * reports reads personal data, so the admin may export it.
     *
     * @param  list<Permission>  $permissions  What it is given.
     * @return array<string, string> The header that names it.
     */
    private function key(array $permissions): array
    {
        [, $admin] = $this->signedIn([Permission::SystemIntegrationKeyCreate, Permission::SystemIntegrationKeyDelete, Permission::SystemIntegrationKeyEdit, Permission::SystemIntegrationKeyReplace, Permission::ReportsReportRunExportPersonalData, ...$permissions]);
        $key = $this->callOperation('POST', '/api/v1/integrationKeys', [
            'name' => 'Key '.$this->unknownId()->value,
            'expiresAt' => CarbonImmutable::now()->addDays(30)->utc()->format('Y-m-d\TH:i:s\Z'),
            'permissions' => array_map(static fn (Permission $permission): string => $permission->value, $permissions),
        ], $admin)->assertStatus(201)->json('key');

        return ['MH-Integration-Key' => (string) $key];
    }

    /**
     * The row of a course of a run of the report through the operation, as a caller reads it.
     *
     * @param  Course  $course  The course.
     * @param  array{from: string, to: string}  $period  The days.
     * @param  array<string, string>  $as  Who runs it.
     * @return array<string, mixed> Its cells, by column.
     */
    private function runRowOf(Course $course, array $period, array $as): array
    {
        $run = $this->callOperation('POST', '/api/v1/reports/courseDemand/runs', $period, $as)->assertStatus(202);
        $this->assertSame('done', $run->json('state'));
        foreach ((array) $run->json('result.rows') as $row) {
            $cells = array_column((array) $row['cells'], 'value', 'column');
            if (($cells['course'] ?? null) === $course->name) {
                $this->assertArrayHasKey('notMeetingDemand', $cells);

                return $cells;
            }
        }
        $this->fail('The course has no row.');
    }
}
