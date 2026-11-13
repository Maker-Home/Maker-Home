<?php

declare(strict_types=1);

namespace Tests\Feature\Scheduling;

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;

/**
 * The operation listSchedulableJobs (docs/design.md OPS-12, D134): only the jobs that declare themselves
 * schedulable, each with the parameters it declares, paged.
 */
final class ListSchedulableJobsTest extends JobsTestCase
{
    public function test_the_schedulable_jobs_are_listed_with_their_parameters_and_not_stored(): void
    {
        [$adminId, $as] = $this->person();
        $this->permissions->hold($adminId, Permission::SystemJobView);

        $response = $this->callOperation('GET', '/api/v1/schedulableJobs?limit=200', headers: $as);

        $response->assertStatus(200)->assertJsonPath('nextCursor', null);
        $this->assertSame('no-store', $response->headers->get('Cache-Control'));
        /** @var list<array{job: string, description: string, parameters: list<array{name: string, type: string, required: bool}>}> $items */
        $items = $response->json('items');
        $byKey = array_column($items, null, 'job');
        $this->assertSame([
            ['name' => 'migration', 'type' => 'string', 'required' => true],
            ['name' => 'everyStepAgain', 'type' => 'boolean', 'required' => false],
        ], $byKey['database.deferredSteps']['parameters']);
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
        $this->permissions->hold($adminId, Permission::SystemJobView);

        $first = $this->callOperation('GET', '/api/v1/schedulableJobs?limit=2', headers: $as)->assertStatus(200);
        $cursor = (string) $first->json('nextCursor');
        $second = $this->callOperation('GET', '/api/v1/schedulableJobs?limit=2&cursor='.urlencode($cursor), headers: $as)->assertStatus(200);
        $whole = $this->callOperation('GET', '/api/v1/schedulableJobs?limit=200', headers: $as)->assertStatus(200);

        $this->assertNotSame('', $cursor);
        $this->assertSame(array_slice(array_column((array) $whole->json('items'), 'job'), 0, 4), [
            ...array_column((array) $first->json('items'), 'job'),
            ...array_column((array) $second->json('items'), 'job'),
        ]);
        $this->callOperation('GET', '/api/v1/schedulableJobs?cursor=notACursor', headers: $as)->assertStatus(400)->assertJsonPath('error.code', 'malformed');
    }

    public function test_an_undeclared_input_field_is_refused(): void
    {
        [$adminId, $as] = $this->person();
        $this->permissions->hold($adminId, Permission::SystemJobView);

        $this->callOperation('GET', '/api/v1/schedulableJobs?job=scheduling.purgeRuns', headers: $as)
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['job']]]);
    }

    public function test_the_operation_refuses_what_its_declarations_refuse(): void
    {
        [, $plain] = $this->person();
        [$memberId, $personal] = $this->person(TokenScope::PersonalToken);
        $this->permissions->hold($memberId, Permission::SystemJobView);

        $this->callOperation('GET', '/api/v1/schedulableJobs')->assertStatus(401)->assertJsonPath('error.code', 'noCredential');
        $this->callOperation('GET', '/api/v1/schedulableJobs', headers: $plain)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('GET', '/api/v1/schedulableJobs', headers: $personal)->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');
    }
}
