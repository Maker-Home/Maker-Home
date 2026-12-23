<?php

declare(strict_types=1);

namespace Tests\Feature\Scheduling;

use App\Enums\Catalogue\Permission;
use App\Jobs\Accounting\PostAccountingRecords;
use App\Jobs\Backups\TestRestore;
use App\Jobs\BillingSwitch\SwitchReadyMemberships;
use App\Jobs\Certifications\AnnounceCertificationMoments;
use App\Jobs\DirectorySyncs\RunDirectorySyncs;
use App\Jobs\Search\CatchUpSearch;
use App\Services\Scheduling\BuiltInSchedule;
use App\Services\Scheduling\ScheduledJobEvents;
use App\Services\Scheduling\SchedulerRuns;
use Illuminate\Console\Scheduling\Schedule;
use Tests\Support\Database\CountsStatements;

/**
 * The operation listScheduledJobs: every built-in job by key with when it runs as declared, then the jobs people
 * scheduled, each with when its last run and its last success started (OPS-12, OPS-4).
 */
final class ListScheduledJobsTest extends JobsTestCase
{
    use CountsStatements;

    public function test_the_built_in_jobs_and_the_rows_are_listed_with_their_last_runs_and_not_stored(): void
    {
        [$adminId, $as] = $this->person();
        $this->permissions->grant($adminId, Permission::SystemScheduledJobView);
        $this->permissions->grant($adminId, Permission::SystemScheduledJobCreate);
        $this->permissions->grant($adminId, Permission::SystemScheduledJobDelete);
        $this->reauthentications->given = true;
        $id = (string) $this->callOperation('POST', '/api/v1/scheduledJobs', [
            'job' => 'testing.recordThing', 'schedule' => 'morning', 'parameters' => ['name' => $this->ownName('listed')],
        ], $as)->assertStatus(201)->json('id');
        $runs = $this->app->make(SchedulerRuns::class);
        $this->travelTo(now()->subHours(2)->startOfSecond());
        $succeeded = now()->toImmutable();
        $runs->finish($runs->start('testing.recordThing', $id), null);
        $this->travel(1)->hours();
        $failed = now()->toImmutable();
        $runs->finish($runs->start('testing.recordThing', $id), 'It failed.');
        $this->travelBack();

        $response = $this->callOperation('GET', '/api/v1/scheduledJobs?limit=200', headers: $as);

        $response->assertStatus(200);
        $this->assertSame('no-store', $response->headers->get('Cache-Control'));
        $items = $this->allItems($as);
        $builtIn = array_values(array_filter($items, static fn (array $item): bool => $item['builtIn'] === true));
        $byKey = array_column($builtIn, null, 'job');
        $this->assertNull($byKey['jobQueue.stuckJobWatch']['schedule']);
        $this->assertNull($byKey['jobQueue.stuckJobWatch']['id']);
        $this->assertSame([], $byKey['jobQueue.stuckJobWatch']['parameters']);
        $rows = array_column(array_values(array_filter($items, static fn (array $item): bool => $item['builtIn'] === false)), null, 'id');
        $this->assertArrayHasKey($id, $rows);
        $this->assertSame('morning', $rows[$id]['schedule']);
        $this->assertArrayNotHasKey('timing', $rows[$id], 'A job a person scheduled says its schedule and no timing.');
        $this->assertSame($adminId->value, $rows[$id]['scheduledByPersonId']);
        $this->assertSame($failed->utc()->format('Y-m-d\TH:i:s\Z'), $rows[$id]['lastRunAt']);
        $this->assertSame($succeeded->utc()->format('Y-m-d\TH:i:s\Z'), $rows[$id]['lastSuccessAt']);
        $firstRow = array_search(false, array_column($items, 'builtIn'), true);
        $this->assertSame(count($builtIn), $firstRow, 'The built-in jobs come first.');
    }

    public function test_every_built_in_job_the_application_declares_is_listed_with_when_it_runs(): void
    {
        [$adminId, $as] = $this->person();
        $this->permissions->grant($adminId, Permission::SystemScheduledJobView);
        $rows = $this->app->make(ScheduledJobEvents::class);
        $declared = [];
        foreach ($this->app->make(Schedule::class)->events() as $event) {
            if ($rows->rowOf($event) === null) {
                $declared[] = BuiltInSchedule::keyOf($event);
            }
        }

        $byKey = array_column(array_values(array_filter($this->allItems($as), static fn (array $item): bool => $item['builtIn'] === true)), null, 'job');

        $this->assertNotSame([], $declared);
        foreach ($declared as $key) {
            $this->assertArrayHasKey($key, $byKey, 'Every built-in job is listed: '.$key.'.');
            $this->assertIsArray($byKey[$key]['timing'] ?? null, 'Every built-in job says when it runs, at a frequency the list knows: '.$key.'.');
        }
    }

    public function test_a_built_in_job_answers_its_frequency_time_day_and_time_zone_as_declared(): void
    {
        [$adminId, $as] = $this->person();
        $this->permissions->grant($adminId, Permission::SystemScheduledJobView);
        $zone = $this->app->make(ScheduledJobEvents::class)->organizationTimeZone();

        $byKey = array_column(array_values(array_filter($this->allItems($as), static fn (array $item): bool => $item['builtIn'] === true)), null, 'job');

        $this->assertSame(['frequency' => 'daily', 'time' => '09:00', 'dayOfWeek' => null, 'timeZone' => $zone], $byKey[AnnounceCertificationMoments::key()]['timing']);
        $this->assertSame(['frequency' => 'weekly', 'time' => '06:00', 'dayOfWeek' => 0, 'timeZone' => 'UTC'], $byKey[TestRestore::key()]['timing']);
        $this->assertSame(['frequency' => 'everyMinute', 'time' => null, 'dayOfWeek' => null, 'timeZone' => 'UTC'], $byKey['jobQueue.stuckJobWatch']['timing']);
        $this->assertSame(['frequency' => 'everyFiveMinutes', 'time' => null, 'dayOfWeek' => null, 'timeZone' => 'UTC'], $byKey[PostAccountingRecords::key()]['timing']);
        $this->assertSame(['frequency' => 'everyTenMinutes', 'time' => null, 'dayOfWeek' => null, 'timeZone' => 'UTC'], $byKey[RunDirectorySyncs::key()]['timing']);
        $this->assertSame(['frequency' => 'hourly', 'time' => null, 'dayOfWeek' => null, 'timeZone' => 'UTC'], $byKey[CatchUpSearch::key()]['timing']);
        $this->assertSame(['frequency' => 'hourly', 'time' => ':30', 'dayOfWeek' => null, 'timeZone' => 'UTC'], $byKey[SwitchReadyMemberships::key()]['timing']);
        $this->assertSame(['frequency' => 'daily', 'time' => '00:00', 'dayOfWeek' => null, 'timeZone' => 'UTC'], $byKey['App\Jobs\RateLimits\PurgeSecurityEvents']['timing']);
        $this->assertNull($byKey[TestRestore::key()]['schedule']);
    }

    public function test_the_list_pages_from_the_built_in_jobs_into_the_rows(): void
    {
        [$adminId, $as] = $this->person();
        $this->permissions->grant($adminId, Permission::SystemScheduledJobView);
        $this->permissions->grant($adminId, Permission::SystemScheduledJobCreate);
        $this->permissions->grant($adminId, Permission::SystemScheduledJobDelete);
        $this->reauthentications->given = true;
        $this->callOperation('POST', '/api/v1/scheduledJobs', ['job' => 'scheduling.purgeRuns', 'schedule' => 'morning'], $as)->assertStatus(201);

        $paged = [];
        $cursor = null;
        do {
            $page = $this->callOperation('GET', '/api/v1/scheduledJobs?limit=2'.($cursor === null ? '' : '&cursor='.urlencode($cursor)), headers: $as)->assertStatus(200);
            $paged = [...$paged, ...(array) $page->json('items')];
            $cursor = $page->json('nextCursor');
        } while (is_string($cursor));

        $this->assertSame($this->allItems($as), $paged);
    }

    public function test_a_page_reads_the_rows_of_four_people_in_the_statements_of_one(): void
    {
        $this->reauthentications->given = true;
        $runs = $this->app->make(SchedulerRuns::class);
        $scheduled = function () use ($runs): array {
            [$adminId, $as] = $this->person();
            $this->permissions->grant($adminId, Permission::SystemScheduledJobView);
            $this->permissions->grant($adminId, Permission::SystemScheduledJobCreate);
            $id = (string) $this->callOperation('POST', '/api/v1/scheduledJobs', ['job' => 'testing.recordThing', 'schedule' => 'morning', 'parameters' => ['name' => $this->ownName('counted')]], $as)->assertStatus(201)->json('id');
            $runs->finish($runs->start('testing.recordThing', $id), null);

            return [$id, $as];
        };
        [$first, $as] = $scheduled();
        // The rows follow the built-in jobs, oldest first, and the page starts at the test's first.
        $path = $this->pageFrom('/api/v1/scheduledJobs?', $first, $as);
        $page = fn (int $limit): \Closure => fn (): mixed => $this->callOperation('GET', $path.'limit='.$limit, headers: $as)->assertStatus(200);
        $page(1)()->assertJsonPath('items.0.id', $first);
        $one = $this->statementCount($page(1));
        foreach (range(1, 3) as $more) {
            $scheduled();
        }

        $this->assertNotContains(null, array_column((array) $page(4)()->assertJsonCount(4, 'items')->json('items'), 'lastRunAt'), 'Each row was scheduled and run by a person of its own.');
        $this->assertSame($one, $this->statementCount($page(4)));
    }

    /**
     * Every item, read a page at a time at the largest page.
     *
     * @param  array<string, string>  $as  The caller's header.
     * @return list<array<string, mixed>>
     */
    private function allItems(array $as): array
    {
        $items = [];
        $cursor = null;
        do {
            $page = $this->callOperation('GET', '/api/v1/scheduledJobs?limit=200'.($cursor === null ? '' : '&cursor='.urlencode($cursor)), headers: $as)->assertStatus(200);
            /** @var list<array<string, mixed>> $pageItems */
            $pageItems = $page->json('items');
            $items = [...$items, ...$pageItems];
            $cursor = $page->json('nextCursor');
        } while (is_string($cursor));

        return $items;
    }
}
