<?php

declare(strict_types=1);

namespace Tests\Feature\Scheduling;

use App\Enums\ActorType;
use App\Enums\Catalogue\Permission;
use App\Http\Requests\Jobs\ScheduleJobRequest;
use App\Http\Requests\PagedListRequest;
use App\Models\Scheduling\ScheduledJob;
use App\Services\Audit\MigrationWindow;
use App\Services\Scheduling\ScheduledJobRunner;
use App\Support\IntegrationKeys\MadeKey;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\IntegrationKeys\KeyActsTestCase;
use Tests\Support\IntegrationKeys\KeysAlone;

/**
 * An integration key schedules a job (docs/design.md OPS-12, AUD-4, API-22, AUD-1): a key given the
 * permission to schedule jobs puts one on the schedule, and the row names the key and no person, with the key
 * as its audit entry's actor; the job's runs are the system's for nobody, with the job as their cause. The
 * key is given only to a reader who may see integration keys. The check holds a row to one who scheduled it.
 */
final class KeyScheduleJobTest extends KeyActsTestCase
{
    /**
     * The form requests the operations of this test bind.
     *
     * @return list<class-string>
     */
    #[\Override]
    protected function formRequests(): array
    {
        return [ScheduleJobRequest::class, PagedListRequest::class];
    }

    public function test_a_key_schedules_a_job_that_names_the_key_and_runs_as_the_system_for_nobody(): void
    {
        $made = $this->jobKey();

        $response = $this->schedule(KeysAlone::headers($made))->assertStatus(201)->assertJsonPath('scheduledByPersonId', null);

        $row = $this->stored(ScheduledJob::class)->where('public_id', $response->json('id'))->sole();
        $this->assertSame([null, $made->key->id], [$row->scheduled_by_person, $row->scheduled_by_integration_key_id]);
        $this->assertActorIsTheKey($row->public_id, $made);
        $actor = ScheduledJobRunner::actorFor($row, null);
        $this->assertSame([ActorType::System, null, 'scheduledJob:'.$row->public_id], [$actor->type, $actor->forPersonId, $actor->cause]);
    }

    public function test_the_key_is_given_only_to_a_reader_who_may_see_integration_keys(): void
    {
        $made = $this->jobKey();
        $id = (string) $this->schedule(KeysAlone::headers($made))->assertStatus(201)->json('id');
        [, $seeing] = $this->signedIn([Permission::SystemScheduledJobView, Permission::SystemIntegrationKeyView]);
        $unseeing = KeysAlone::headers($this->key([Permission::SystemScheduledJobView]));

        $this->assertSame($made->key->public_id, $this->listed($id, $seeing)['scheduledByIntegrationKey']['id'] ?? null);
        $this->assertSame($made->key->public_id, $this->listed($id, $unseeing)['scheduledByIntegrationKey']['id'] ?? null, 'A caller who may not read keys is given the key that scheduled it.');
    }

    public function test_the_check_holds_a_row_to_one_who_scheduled_it(): void
    {
        $made = $this->jobKey();
        $id = (string) $this->schedule(KeysAlone::headers($made))->assertStatus(201)->json('id');
        $person = $this->people->person();

        DB::beginTransaction();
        try {
            $this->app->make(MigrationWindow::class)->during(static function () use ($id, $person): void {
                DB::table('scheduled_jobs')->where('public_id', $id)->update(['scheduled_by_person' => $person->public_id]);
            });
            $this->fail('The check refuses a person beside the key.');
        } catch (QueryException $refused) {
            $this->assertStringContainsString('scheduled_jobs_one_scheduled_by', $refused->getMessage());
        } finally {
            DB::rollBack();
        }
    }

    /**
     * A key given the permission to schedule jobs.
     */
    private function jobKey(): MadeKey
    {
        return $this->key([Permission::SystemScheduledJobCreate, Permission::SystemScheduledJobDelete]);
    }

    /**
     * Schedule the purge of old runs for every morning through the API.
     *
     * @param  array<string, string>  $headers  The headers.
     * @return TestResponse<Response>
     */
    private function schedule(array $headers): TestResponse
    {
        return $this->callOperation('POST', '/api/v1/scheduledJobs', ['job' => 'scheduling.purgeRuns', 'schedule' => 'morning'], $headers);
    }

    /**
     * A row as the list gives it to a reader, found by its id across the pages.
     *
     * @param  string  $id  The row's public id.
     * @param  array<string, string>  $headers  The reader's headers.
     * @return array<string, mixed>
     */
    private function listed(string $id, array $headers): array
    {
        $cursor = null;
        do {
            $page = $this->callOperation('GET', '/api/v1/scheduledJobs?limit=100'.($cursor === null ? '' : '&cursor='.urlencode($cursor)), headers: $headers)->assertStatus(200);
            foreach ((array) $page->json('items') as $item) {
                if (is_array($item) && ($item['id'] ?? null) === $id) {
                    return $item;
                }
            }
            $next = $page->json('nextCursor');
            $cursor = is_string($next) ? $next : null;
        } while ($cursor !== null);
        $this->fail('The row is listed.');
    }
}
