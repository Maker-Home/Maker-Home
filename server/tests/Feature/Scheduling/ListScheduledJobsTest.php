<?php

declare(strict_types=1);

namespace Tests\Feature\Scheduling;

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Services\Scheduling\SchedulerRuns;

/**
 * The operation listScheduledJobs (docs/design.md OPS-12, OPS-4): the built-in schedule by key, then the
 * jobs people scheduled, each with when its last run and its last success started.
 */
final class ListScheduledJobsTest extends JobsTestCase
{
    public function test_the_built_in_jobs_and_the_rows_are_listed_with_their_last_runs_and_not_stored(): void
    {
        [$adminId, $as] = $this->person();
        $this->permissions->hold($adminId, Permission::SystemJobView, Permission::SystemJobSchedule);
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
        $this->assertSame('midnight', $byKey['App\Jobs\RateLimits\PurgeSecurityEvents']['schedule']);
        $this->assertSame('minutely', $byKey['jobQueue.stuckJobWatch']['schedule']);
        $this->assertNull($byKey['jobQueue.stuckJobWatch']['id']);
        $this->assertSame([], $byKey['jobQueue.stuckJobWatch']['parameters']);
        $rows = array_column(array_values(array_filter($items, static fn (array $item): bool => $item['builtIn'] === false)), null, 'id');
        $this->assertArrayHasKey($id, $rows);
        $this->assertSame($adminId->value, $rows[$id]['scheduledByPersonId']);
        $this->assertSame($failed->utc()->format('Y-m-d\TH:i:s\Z'), $rows[$id]['lastRunAt']);
        $this->assertSame($succeeded->utc()->format('Y-m-d\TH:i:s\Z'), $rows[$id]['lastSuccessAt']);
        $firstRow = array_search(false, array_column($items, 'builtIn'), true);
        $this->assertSame(count($builtIn), $firstRow, 'The built-in jobs come first.');
    }

    public function test_the_list_pages_from_the_built_in_jobs_into_the_rows(): void
    {
        [$adminId, $as] = $this->person();
        $this->permissions->hold($adminId, Permission::SystemJobView, Permission::SystemJobSchedule);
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

    public function test_an_undeclared_input_field_is_refused(): void
    {
        [$adminId, $as] = $this->person();
        $this->permissions->hold($adminId, Permission::SystemJobView);

        $this->callOperation('GET', '/api/v1/scheduledJobs?builtIn=true', headers: $as)
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['builtIn']]]);
    }

    public function test_the_operation_refuses_what_its_declarations_refuse(): void
    {
        [, $plain] = $this->person();
        [$memberId, $personal] = $this->person(TokenScope::PersonalToken);
        $this->permissions->hold($memberId, Permission::SystemJobView);

        $this->callOperation('GET', '/api/v1/scheduledJobs')->assertStatus(401)->assertJsonPath('error.code', 'noCredential');
        $this->callOperation('GET', '/api/v1/scheduledJobs', headers: $plain)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('GET', '/api/v1/scheduledJobs', headers: $personal)->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');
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
