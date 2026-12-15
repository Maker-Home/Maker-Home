<?php

declare(strict_types=1);

namespace Tests\Feature\Demand;

use App\Enums\Catalogue\Permission;
use App\Enums\Imports\ImportLinkType;
use App\Enums\Integrations\PluginState;
use App\Models\Imports\ImportLink;
use App\Models\Integrations\PluginRecord;
use App\Models\Programs\Program;
use App\Models\Sessions\Session;
use App\Services\Demand\Demand;
use App\Services\Memberships\MembershipDays;
use App\Services\Reports\ReportDefinitions;
use App\Services\Sessions\SessionRepository;
use App\Support\Demand\DemandSettings;
use App\Support\Reports\ReportQuery;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\ApiTestCase;

/**
 * The report of the demand for each program over a span of days (docs/design.md REP-10, REP-1, REP-2):
 * for a program, the classes that started in the span, how many were full when they started, the median
 * hours from publishing to full, the places still waiting at the start, the offers that ran out, and the
 * requests made while no class was coming, a class brought in by an import left out of the hours, and whether it had unmet demand at the moment the run is
 * for, by the demand board's rule. A canceled session and one that has not started are not counted, and the
 * report is in the catalogue for a caller who reads every session.
 */
final class ProgramDemandReportTest extends DemandTestCase
{
    public function test_each_column_counts_the_program_s_classes_that_started_in_the_span(): void
    {
        $start = CarbonImmutable::now();
        $program = $this->demandProgram();
        $this->asked($program);
        $this->asked($program);
        // The clock stands still in a test: the classes are published a minute after the two asked, as they would be.
        $this->travel(1)->minutes();
        $quick = $this->classIn($program, 100);
        $slow = $this->classIn($program, 102);
        $missed = $this->classIn($program, 104);
        $canceled = $this->classIn($program, 106);
        $this->classIn($program, 300);
        $this->assertInstanceOf(Session::class, $this->app->make(SessionRepository::class)->cancel($canceled, 'The instructor is ill.'));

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

        $row = $this->rowOf($program, $start);

        $this->assertSame([
            'classes' => 3,
            'fullClasses' => 2,
            'medianHoursToFull' => 7,
            'waitingAtStart' => 2,
            'offersRanOut' => 1,
            'requests' => 2,
            'unmetDemand' => true,
        ], ApiTestCase::withoutTags(array_diff_key($row, ['program' => true])));
    }

    public function test_a_class_brought_in_by_an_import_is_left_out_of_the_hours_to_full(): void
    {
        $start = CarbonImmutable::now();
        $program = $this->demandProgram();
        $brought = $this->classIn($program, 100);
        $made = $this->classIn($program, 102);
        $this->travel(5)->hours();
        $this->registrations->registered($brought, $this->member());
        $this->travel(4)->hours();
        $this->registrations->registered($made, $this->member());
        DB::transaction(static function () use ($brought): void {
            $source = new PluginRecord(['name' => 'Source'.bin2hex(random_bytes(4)), 'state' => PluginState::InUse, 'manifest_version' => '1.0.0', 'manifest_hash' => str_repeat('a', 64)]);
            $source->save();
            (new ImportLink(['plugin_id' => $source->id, 'type' => ImportLinkType::Event, 'source_reference' => 'e-'.bin2hex(random_bytes(5)), 'session_id' => $brought->id]))->save();
        });
        $this->travelTo($start->addHours(110));

        $row = $this->rowOf($program, $start);

        $this->assertSame([2, 2, 9], [$row['classes'], $row['fullClasses'], $row['medianHoursToFull']], 'Both count and are full; only the class made here gives its hours.');
    }

    public function test_whether_it_meets_demand_at_a_moment_leaves_out_a_class_published_started_or_canceled_after_it(): void
    {
        $start = CarbonImmutable::now();
        $this->settings->set(DemandSettings::CLASSES, 1);
        $this->settings->set(DemandSettings::CLASSES_WAITING, 1);
        $program = $this->demandProgram();
        $waited = $this->filledClass($program, 24, 1);
        $this->travelTo($start->addHours(24)->addMinutes(30));
        $then = CarbonImmutable::now()->toDateTimeImmutable();
        $this->travel(5)->minutes();
        $this->assertInstanceOf(Session::class, $this->app->make(SessionRepository::class)->cancel($waited, 'The instructor is ill.'));
        $this->classIn($program, 2);
        $this->travelTo($start->addHours(30));

        $this->assertFalse($this->rowOf($program, $start)['unmetDemand'], 'Now the class that had a place waiting is canceled, and the last to start had none.');
        $this->assertTrue($this->rowOf($program, $start, $then)['unmetDemand'], 'Then it was not canceled, and the later class was neither published nor started.');
        $this->assertSame(['classesWaiting' => 1, 'unmetDemand' => true], $this->app->make(Demand::class)->unmetAt($then, [$program->id])[$program->id]);
    }

    public function test_whether_it_meets_demand_is_withheld_from_a_reader_who_does_not_see_every_program_s_demand(): void
    {
        $start = CarbonImmutable::now();
        $this->settings->set(DemandSettings::CLASSES, 1);
        $this->settings->set(DemandSettings::CLASSES_WAITING, 1);
        $program = $this->demandProgram();
        $this->filledClass($program, 24, 1);
        $this->travelTo($start->addHours(30));
        $days = $this->app->make(MembershipDays::class);
        $period = ['from' => $days->dayOf($start), 'to' => $days->today()];
        // A role and a key are each given the permissions named.
        $sessions = $this->key([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::EventsSessionView, Permission::EventsSessionPublisherView]);
        [, $demand] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::EventsSessionView, Permission::EventsSessionPublisherView, Permission::EventsDemandView]);

        $withheld = $this->runRowOf($program, $period, $sessions);
        $shown = $this->runRowOf($program, $period, $demand);

        $this->assertSame([1, null], [$withheld['classes'], $withheld['unmetDemand']], 'The column is there, its cell empty.');
        $this->assertTrue($shown['unmetDemand']);
    }

    public function test_it_is_in_the_catalogue_for_a_caller_who_reads_every_event(): void
    {
        [, $admin] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::EventsSessionView, Permission::EventsSessionPublisherView]);

        $this->assertContains('programDemand', array_column((array) $this->callOperation('GET', '/api/v1/reports', null, $admin)->assertStatus(200)->json('items'), 'key'));
    }

    /**
     * The report's row of a program over the days from a moment to today, read now or at a moment before.
     *
     * @param  Program  $program  The program.
     * @param  CarbonImmutable  $from  A moment on the span's first day.
     * @param  ?\DateTimeImmutable  $at  The moment it is read at; null for now.
     * @return array<string, mixed>
     */
    private function rowOf(Program $program, CarbonImmutable $from, ?\DateTimeImmutable $at = null): array
    {
        $definition = $this->app->make(ReportDefinitions::class)->find('programDemand');
        $this->assertNotNull($definition);
        $days = $this->app->make(MembershipDays::class);
        $at ??= $days->now();
        foreach ($definition->rows(new ReportQuery($days->dayOf($from), $days->dayOf($at), $at), 1000) as $row) {
            if ($row->cells['program'] === $program->name) {
                return $row->cells;
            }
        }
        $this->fail('The program has no row.');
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
        [, $admin] = $this->signedIn([Permission::SystemIntegrationKeyCreate, Permission::SystemIntegrationKeyDelete, Permission::SystemIntegrationKeyEdit, Permission::SystemIntegrationKeyReplace, ...$permissions]);
        $key = $this->callOperation('POST', '/api/v1/integrationKeys', [
            'name' => 'Key '.$this->unknownId()->value,
            'expiresAt' => CarbonImmutable::now()->addDays(30)->utc()->format('Y-m-d\TH:i:s\Z'),
            'permissions' => array_map(static fn (Permission $permission): string => $permission->value, $permissions),
        ], $admin)->assertStatus(201)->json('key');

        return ['MH-Integration-Key' => (string) $key];
    }

    /**
     * The row of a program of a run of the report through the operation, as a caller reads it.
     *
     * @param  Program  $program  The program.
     * @param  array{from: string, to: string}  $period  The days.
     * @param  array<string, string>  $as  Who runs it.
     * @return array<string, mixed> Its cells, by column.
     */
    private function runRowOf(Program $program, array $period, array $as): array
    {
        $run = $this->callOperation('POST', '/api/v1/reports/programDemand/runs', $period, $as)->assertStatus(202);
        $this->assertSame('done', $run->json('state'));
        foreach ((array) $run->json('result.rows') as $row) {
            $cells = array_column((array) $row['cells'], 'value', 'column');
            if (($cells['program'] ?? null) === $program->name) {
                $this->assertArrayHasKey('unmetDemand', $cells);

                return $cells;
            }
        }
        $this->fail('The program has no row.');
    }
}
