<?php

declare(strict_types=1);

namespace Tests\Feature\Scheduling;

use App\Enums\Catalogue\Permission;
use Tests\ApiTestCase;

/**
 * The operation listSchedulableJobs (docs/design.md OPS-12, D134): only the jobs that declare themselves
 * schedulable, each with the parameters it declares, paged.
 */
final class ListSchedulableJobsTest extends JobsTestCase
{
    public function test_the_schedulable_jobs_are_listed_with_their_parameters_and_not_stored(): void
    {
        [$adminId, $as] = $this->person();
        $this->permissions->grant($adminId, Permission::SystemScheduledJobView);

        $response = $this->callOperation('GET', '/api/v1/schedulableJobs?limit=200', headers: $as);

        $response->assertStatus(200)->assertJsonPath('nextCursor', null);
        $this->assertSame('no-store', $response->headers->get('Cache-Control'));
        /** @var list<array{job: string, description: string, parameters: list<array{name: string, type: string, required: bool}>}> $items */
        $items = $response->json('items');
        $byKey = array_column($items, null, 'job');
        $this->assertSame([
            ['name' => 'migration', 'type' => 'string', 'required' => true],
            ['name' => 'everyStepAgain', 'type' => 'boolean', 'required' => false],
        ], ApiTestCase::withoutTags($byKey['database.deferredSteps']['parameters']));
        $this->assertSame([], $byKey['scheduling.purgeRuns']['parameters']);
        $this->assertSame(['name', 'count', 'flag'], array_column($byKey['testing.recordThing']['parameters'], 'name'));
        $this->assertArrayNotHasKey('App\Jobs\RateLimits\PurgeSecurityEvents', $byKey);
        $keys = array_keys($byKey);
        $sorted = $keys;
        sort($sorted, SORT_STRING);
        $this->assertSame($sorted, $keys);
    }

    public function test_the_list_pages_by_cursor(): void
    {
        [$adminId, $as] = $this->person();
        $this->permissions->grant($adminId, Permission::SystemScheduledJobView);

        $first = $this->callOperation('GET', '/api/v1/schedulableJobs?limit=2', headers: $as)->assertStatus(200);
        $cursor = (string) $first->json('nextCursor');
        $second = $this->callOperation('GET', '/api/v1/schedulableJobs?limit=2&cursor='.urlencode($cursor), headers: $as)->assertStatus(200);
        $whole = $this->callOperation('GET', '/api/v1/schedulableJobs?limit=200', headers: $as)->assertStatus(200);

        $this->assertNotSame('', $cursor);
        $this->assertSame(array_slice(array_column((array) $whole->json('items'), 'job'), 0, 4), [
            ...array_column((array) $first->json('items'), 'job'),
            ...array_column((array) $second->json('items'), 'job'),
        ]);
        $this->callOperation('GET', '/api/v1/schedulableJobs?cursor=notACursor', headers: $as)->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
    }
}
