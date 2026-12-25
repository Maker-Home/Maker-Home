<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\Jobs\JobQueueList;
use App\Http\Controllers\Admin\Jobs\ListScheduledJobs;
use App\Http\Controllers\Admin\Jobs\ScheduledJobRunList;
use App\Http\Middleware\RespondToModal;
use App\Support\Admin\Lists\ListBar;
use App\Support\Admin\Lists\ListRegistry;
use App\Support\Kit\NoPermission;
use Illuminate\Support\Carbon;
use Tests\Support\InPlace;
use Tests\Support\PageCells;

/**
 * The jobs screens through the whole frontend, the API answering as the contract describes the jobs' operations: the
 * runs and the background jobs drawn under the list's bar from what each list declares, and Try again and Delete sent
 * in place, redrawing the list as shown with the notice or their refusal beside the row (OPS-12, SEC-59;
 * `reference/architecture.md`).
 */
final class JobsScreensTest extends SystemScreenTestCase
{
    /** The version tag a form sends back, as the record's read answers it. */
    private const string TAG = '"r0000000000000000000000000000a5a5"';

    private const string SCHEDULED_ID = 'Schedule';

    private const string ITEM_ID = 'JobQueue';

    public function test_the_schedule_shows_built_in_and_scheduled_jobs_with_their_runs_and_a_confirmed_remove(): void
    {
        $this->signInHolding(PermissionKey::SystemJobView, PermissionKey::SystemScheduledJobView, PermissionKey::SystemScheduledJobCreate, PermissionKey::SystemScheduledJobDelete);
        $this->organizationIn();
        $this->respond('GET', '/api/v1/scheduledJobs', 200, ['items' => [
            self::builtInJob('scheduling.purgeRuns', self::timing('daily', '09:00', zone: 'America/New_York')),
            self::scheduledJob(self::SCHEDULED_ID, 'integrationKeys.announceQuietKeys', 'morning', parameters: ['days' => 7]),
        ], 'previousCursor' => null, 'nextCursor' => null]);

        $response = $this->get('/admin/jobs')->assertOk();

        $response->assertSee('<div>Purge runs</div>', false)->assertDontSee('<code>scheduling.purgeRuns</code>', false)->assertSee('Built in')->assertSee('Every day at 9:00 am');
        $response->assertSee('Scheduled by <a href="http://localhost/admin/people/'.self::PERSON_ID.'">an admin</a>', false)->assertSee('Days: 7');
        PageCells::assertNoneHolds($response, 'UTC');
        $this->assertMatchesRegularExpression('#Every day at [0-9]{1,2}:00 [ap]m#', (string) $response->getContent(), 'A fixed time is the organization\'s own.');
        $response->assertSee('It runs every day at', false)->assertSee('Its past runs stay listed for a week.');
        $response->assertSee('href="http://localhost/admin/jobs/runs?job=scheduling.purgeRuns"', false);
        $response->assertSee('href="http://localhost/admin/jobs/runs?scheduledJobId='.self::SCHEDULED_ID.'"', false);
        $response->assertSee('action="http://localhost/admin/jobs/'.self::SCHEDULED_ID.'/remove"', false);
        $response->assertSee('Delete Announce quiet keys from the schedule?');
        $this->assertSame(1, substr_count((string) $response->getContent(), '<details class="mh-confirm-action"'), 'Only a job a person scheduled can be removed.');
        $this->assertStringNotContainsString('data-bs-toggle', (string) $response->getContent());
        self::assertNothingInline($response);
    }

    public function test_a_built_in_job_says_when_it_runs_as_declared_naming_its_zone_where_it_is_not_the_organizations(): void
    {
        $this->signInHolding(PermissionKey::SystemJobView);
        $this->organizationIn('America/New_York');
        $this->respond('GET', '/api/v1/scheduledJobs', 200, ['items' => [
            self::builtInJob('a.everyMinute', self::timing('everyMinute')),
            self::builtInJob('a.everyFiveMinutes', self::timing('everyFiveMinutes')),
            self::builtInJob('a.everyTenMinutes', self::timing('everyTenMinutes')),
            self::builtInJob('a.hourly', self::timing('hourly')),
            self::builtInJob('a.daily', self::timing('daily', '09:00', zone: 'America/New_York')),
            self::builtInJob('a.weekly', self::timing('weekly', '06:00', 0)),
            self::builtInJob('a.unknown', null),
        ], 'previousCursor' => null, 'nextCursor' => null]);

        $response = $this->get('/admin/jobs')->assertOk();

        $said = array_map(static fn (array $row): string => $row[1], array_chunk(PageCells::of($response), 6));
        $this->assertSame(['Every minute', 'Every five minutes', 'Every ten minutes', 'Every hour', 'Every day at 9:00 am', 'Every Sunday at 6:00 am (UTC)', 'On its own schedule'], $said);
    }

    public function test_the_menu_offers_the_jobs_only_to_a_person_who_may_view_them(): void
    {
        $this->signInHolding(PermissionKey::SystemSettingView);
        $this->homeWithNoTaskLists();
        $this->get('/admin')->assertOk()->assertSee('aria-disabled="true" title="'.NoPermission::WORDS.'"><span class="nav-link-title">Jobs</span>', false);
    }

    public function test_the_menu_offers_the_jobs_to_a_person_who_may_view_them(): void
    {
        $this->signInHolding(PermissionKey::SystemJobView);
        $this->homeWithNoTaskLists();
        $this->get('/admin')->assertOk()->assertSee('<span class="nav-link-title">Jobs</span>', false);
    }

    public function test_a_person_the_api_refuses_sees_its_words(): void
    {
        $this->signInHolding();
        $this->organizationIn();
        $this->refuse('GET', '/api/v1/scheduledJobs', 403, 'permissionMissing', 'You may not see the jobs.');

        $this->get('/admin/jobs')->assertForbidden()->assertSee('You may not see the jobs.');
    }

    public function test_the_jobs_that_can_be_scheduled_are_listed_with_their_parameters(): void
    {
        $this->signInHolding(PermissionKey::SystemJobView, PermissionKey::SystemScheduledJobView, PermissionKey::SystemScheduledJobCreate, PermissionKey::SystemScheduledJobDelete);
        $this->respond('GET', '/api/v1/schedulableJobs', 200, ['items' => [self::schedulableJob()], 'previousCursor' => null, 'nextCursor' => null]);

        $response = $this->get('/admin/jobs/schedulable')->assertOk();

        $response->assertSee('Announces each quiet key once.')->assertSee('<td data-label="Job">Announce quiet keys</td>', false)->assertDontSee('Dry run');
        $response->assertSee('href="http://localhost/admin/jobs/schedulable/integrationKeys.announceQuietKeys" data-mh-modal="" data-mh-page="" data-testid="schedule-integrationKeys.announceQuietKeys">Schedule or run', false);
    }

    public function test_a_person_who_may_only_look_is_drawn_removing_scheduling_and_trying_again_disabled(): void
    {
        $this->signInHolding(PermissionKey::SystemJobView);
        $this->organizationIn();
        $this->respond('GET', '/api/v1/scheduledJobs', 200, ['items' => [self::scheduledJob(self::SCHEDULED_ID, 'integrationKeys.announceQuietKeys', 'morning')], 'previousCursor' => null, 'nextCursor' => null]);
        $this->respond('GET', '/api/v1/schedulableJobs', 200, ['items' => [self::schedulableJob()], 'previousCursor' => null, 'nextCursor' => null]);
        $this->respond('GET', '/api/v1/jobQueueItems', 200, ['items' => [self::jobQueueItem('failed')], 'previousCursor' => null, 'nextCursor' => null]);

        $schedule = (string) $this->get('/admin/jobs')->assertOk()->assertDontSee('action="http://localhost/admin/jobs/'.self::SCHEDULED_ID.'/remove"', false)->getContent();
        $schedulable = (string) $this->get('/admin/jobs/schedulable')->assertOk()->assertDontSee('href="http://localhost/admin/jobs/schedulable/integrationKeys.announceQuietKeys"', false)->getContent();
        $jobQueue = (string) $this->get('/admin/jobs/queue')->assertOk()->assertDontSee('/retry"', false)->getContent();

        $this->assertMatchesRegularExpression('/<button type="button" [^>]*disabled(="")? title="[^"]*" data-testid="remove-'.self::SCHEDULED_ID.'">Delete/', $schedule);
        $this->assertMatchesRegularExpression('/<button type="button" [^>]*disabled(="")? title="[^"]*" data-testid="schedule-integrationKeys.announceQuietKeys">Schedule or run/', $schedulable);
        $this->assertMatchesRegularExpression('/<button type="button" [^>]*disabled(="")? title="[^"]*" data-testid="retry-'.self::ITEM_ID.'">Try again/', $jobQueue);
    }

    public function test_the_pages_of_the_jobs_drawn_with_the_view_permission_alone_leave_out_no_control(): void
    {
        $this->assertControlsDisabledNotLeftOut('/admin/jobs/schedulable', [PermissionKey::SystemJobView, PermissionKey::SystemScheduledJobView], function (): void {
            $this->respond('GET', '/api/v1/schedulableJobs', 200, ['items' => [self::schedulableJob()], 'previousCursor' => null, 'nextCursor' => null]);
        });
        $this->assertControlsDisabledNotLeftOut('/admin/jobs/queue', [PermissionKey::SystemJobView, PermissionKey::SystemScheduledJobView], function (): void {
            $this->organizationIn();
            $this->respond('GET', '/api/v1/jobQueueItems', 200, ['items' => [self::jobQueueItem('failed')], 'previousCursor' => null, 'nextCursor' => null]);
        });
    }

    public function test_the_form_finds_its_job_on_a_later_page_and_has_a_field_for_each_parameter(): void
    {
        $this->signInHolding(PermissionKey::SystemJobView, PermissionKey::SystemScheduledJobCreate);
        $this->organizationIn();
        $this->respond('GET', '/api/v1/schedulableJobs', 200, ['items' => [self::schedulableJob('another.job')], 'previousCursor' => null, 'nextCursor' => 'secondPage']);
        $this->respond('GET', '/api/v1/schedulableJobs', 200, ['items' => [self::schedulableJob()], 'previousCursor' => null, 'nextCursor' => null]);

        $response = $this->get('/admin/jobs/schedulable/integrationKeys.announceQuietKeys')->assertOk();

        $response->assertSee('name="parameters[days]"', false)->assertSee('name="types[days]" value="number"', false);
        $response->assertSee('name="parameters[dryRun]" value="true"', false)->assertSee('<legend class="form-label">Dry run</legend>', false);
        $response->assertSee('Date and time to run once')->assertDontSee('America/New_York')->assertSee('name="_token"', false)->assertSee('name="runNow" value="1"', false);
        $response->assertSee('data-mh-modal-title="Schedule Announce quiet keys"', false)->assertSee('>Schedule it</button>', false);
        preg_match('#<section class="mh-modal-page" data-mh-modal-body.*?</section>#s', (string) $response->getContent(), $body);
        $this->assertSame(1, substr_count($body[0] ?? '', 'type="submit"'), 'One Save.');
        $this->assertSame('secondPage', self::queryOf($this->sent('GET', '/api/v1/schedulableJobs')[1])['cursor']);
        self::assertNothingInline($response);
    }

    public function test_a_job_that_cannot_be_scheduled_is_not_found(): void
    {
        $this->signInHolding(PermissionKey::SystemJobView);
        $this->organizationIn();
        $this->respond('GET', '/api/v1/schedulableJobs', 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => null]);

        $this->get('/admin/jobs/schedulable/no.suchJob')->assertNotFound()->assertSee('There is no job of that name to schedule.');
    }

    public function test_scheduling_once_goes_through_the_reauthentication_and_sends_the_time_in_utc_and_each_parameter_as_its_type(): void
    {
        $this->signInHolding(PermissionKey::SystemJobView, PermissionKey::SystemScheduledJobView, PermissionKey::SystemScheduledJobCreate, PermissionKey::SystemScheduledJobDelete);
        $this->organizationIn();
        $this->reauthenticationNeededFor('POST', '/api/v1/scheduledJobs');
        $this->respond('POST', '/api/v1/scheduledJobs', 201, self::scheduledJob(self::SCHEDULED_ID, 'integrationKeys.announceQuietKeys', 'once'));
        $runAt = Carbon::now('America/New_York')->addDays(3)->setTime(9, 30);

        $this->post('/admin/jobs/schedulable/integrationKeys.announceQuietKeys', [
            'schedule' => 'once',
            'runAt' => $runAt->format('Y-m-d\TH:i'),
            'parameters' => ['days' => '7', 'dryRun' => 'true', 'note' => ''],
            'types' => ['days' => 'number', 'dryRun' => 'boolean', 'note' => 'string'],
        ])->assertRedirect();

        $this->assertSame(['operationId' => 'scheduleJob', 'pathParameters' => []], array_intersect_key(self::bodyOf($this->sent('POST', '/api/v1/frontendReauthentications')[0]), ['operationId' => 0, 'pathParameters' => 0]));

        $this->sendAgainAfterTheReauthentication('/admin/jobs/schedulable/integrationKeys.announceQuietKeys')->assertRedirect('http://localhost/admin/jobs');

        $calls = $this->sent('POST', '/api/v1/scheduledJobs');
        $this->assertCount(2, $calls);
        $this->assertSame([
            'job' => 'integrationKeys.announceQuietKeys',
            'schedule' => 'once',
            'runAt' => $runAt->copy()->utc()->format('Y-m-d\TH:i:s\Z'),
            'parameters' => ['days' => 7, 'dryRun' => true],
        ], self::bodyOf($calls[1]));
        $this->assertSame('Job scheduled', session('admin.done'));
    }

    public function test_running_now_schedules_it_once_at_this_moment(): void
    {
        $this->freezeTime();
        $this->signInHolding(PermissionKey::SystemScheduledJobCreate, PermissionKey::SystemScheduledJobDelete);
        $this->organizationIn();
        $this->respond('POST', '/api/v1/scheduledJobs', 201, self::scheduledJob(self::SCHEDULED_ID, 'scheduling.purgeRuns', 'once'));

        $this->post('/admin/jobs/schedulable/scheduling.purgeRuns', ['schedule' => 'weekly', 'runNow' => '1'])->assertRedirect('http://localhost/admin/jobs');

        $this->assertSame(
            ['job' => 'scheduling.purgeRuns', 'schedule' => 'once', 'runAt' => Carbon::now('UTC')->format('Y-m-d\TH:i:s\Z')],
            self::bodyOf($this->sent('POST', '/api/v1/scheduledJobs')[0]),
        );
        $this->assertSame('Job started', session('admin.done'));
    }

    public function test_running_now_again_after_an_answer_whose_outcome_is_not_known_sends_the_same_key_and_moment(): void
    {
        $this->signInHolding(PermissionKey::SystemScheduledJobCreate, PermissionKey::SystemScheduledJobDelete);
        $this->organizationIn();
        $this->refuse('POST', '/api/v1/scheduledJobs', 503, 'unavailable', 'The member system did not answer in time.');
        $this->respond('POST', '/api/v1/scheduledJobs', 201, self::scheduledJob(self::SCHEDULED_ID, 'scheduling.purgeRuns', 'once'));
        $this->respond('GET', '/api/v1/schedulableJobs', 200, ['items' => [self::schedulableJob()], 'previousCursor' => null, 'nextCursor' => null]);
        $form = (string) $this->get('/admin/jobs/schedulable/integrationKeys.announceQuietKeys')->assertOk()->getContent();
        $this->assertSame(1, preg_match('/name="idempotencyKey" value="([0-9a-f]{32})"/', $form, $key));
        $this->assertSame(1, preg_match('/name="drawnAt" value="([^"]+)"/', $form, $drawn));
        $key = $key[1] ?? '';
        $drawn = $drawn[1] ?? '';
        $this->travel(5)->minutes();

        $sending = ['runNow' => '1', 'schedule' => 'weekly', 'idempotencyKey' => $key, 'drawnAt' => $drawn];
        $this->from('/admin/jobs/schedulable/integrationKeys.announceQuietKeys')->post('/admin/jobs/schedulable/integrationKeys.announceQuietKeys', $sending);
        $again = (string) $this->get('/admin/jobs/schedulable/integrationKeys.announceQuietKeys')->assertOk()->getContent();
        $this->assertStringContainsString('name="idempotencyKey" value="'.$key.'"', $again, 'The form keeps the key it sent.');
        $this->assertStringContainsString('name="drawnAt" value="'.$drawn.'"', $again, 'And the moment, so the same press is the same call.');
        $this->post('/admin/jobs/schedulable/integrationKeys.announceQuietKeys', $sending)->assertRedirect('http://localhost/admin/jobs');

        $sent = $this->sent('POST', '/api/v1/scheduledJobs');
        $this->assertSame([$key, $key], [$sent[0]->header('Idempotency-Key')[0] ?? null, $sent[1]->header('Idempotency-Key')[0] ?? null]);
        $this->assertSame(self::bodyOf($sent[0]), self::bodyOf($sent[1]));
        $this->assertSame(Carbon::parse($drawn)->utc()->format('Y-m-d\TH:i:s\Z'), self::bodyOf($sent[0])['runAt'] ?? null, 'It runs at the moment the form was drawn, which has passed, so at once.');
    }

    public function test_scheduling_from_the_modal_closes_it_on_a_save_and_redraws_it_refused_with_what_was_chosen(): void
    {
        $this->signInHolding(PermissionKey::SystemJobView, PermissionKey::SystemScheduledJobView, PermissionKey::SystemScheduledJobCreate, PermissionKey::SystemScheduledJobDelete);
        $this->organizationIn();
        $this->respond('POST', '/api/v1/scheduledJobs', 201, self::scheduledJob(self::SCHEDULED_ID, 'scheduling.purgeRuns', 'weekly'));
        $this->refuse('POST', '/api/v1/scheduledJobs', 422, 'notSchedulable', 'That job cannot be scheduled with those parameters.', ['parameters.days' => 'This is a whole number of days.']);
        $this->respond('GET', '/api/v1/schedulableJobs', 200, ['items' => [self::schedulableJob()], 'previousCursor' => null, 'nextCursor' => null]);
        $fromModal = [RespondToModal::HEADER => '1'];

        $saved = $this->from('/admin/jobs/schedulable')->post('/admin/jobs/schedulable/scheduling.purgeRuns', ['runNow' => '0', 'schedule' => 'weekly'], $fromModal);
        $refused = $this->from('/admin/jobs/schedulable')->post('/admin/jobs/schedulable/integrationKeys.announceQuietKeys', ['runNow' => '1', 'schedule' => 'hourly', 'parameters' => ['days' => 'x'], 'types' => ['days' => 'number']], $fromModal);

        $saved->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, 'http://localhost/admin/jobs');
        $refused->assertStatus(303)->assertRedirect('http://localhost/admin/jobs/schedulable/integrationKeys.announceQuietKeys');
        $again = $this->get('/admin/jobs/schedulable/integrationKeys.announceQuietKeys', $fromModal)->assertOk();
        $again->assertSee('data-mh-modal-refusal', false)->assertSee('This is a whole number of days.');
        $this->assertMatchesRegularExpression('#name="runNow" value="1"\s+checked>#', (string) $again->getContent(), 'Running now is put back as it was chosen.');
        $again->assertSee('name="schedule" value="hourly" checked', false)->assertSee('value="x"', false);
    }

    public function test_a_repeating_schedule_sends_no_time(): void
    {
        $this->signInHolding(PermissionKey::SystemScheduledJobCreate, PermissionKey::SystemScheduledJobDelete);
        $this->organizationIn();
        $this->respond('POST', '/api/v1/scheduledJobs', 201, self::scheduledJob(self::SCHEDULED_ID, 'scheduling.purgeRuns', 'weekly'));

        $this->post('/admin/jobs/schedulable/scheduling.purgeRuns', ['schedule' => 'weekly', 'runAt' => Carbon::now()->addDay()->format('Y-m-d\TH:i')]);

        $this->assertSame(['job' => 'scheduling.purgeRuns', 'schedule' => 'weekly'], self::bodyOf($this->sent('POST', '/api/v1/scheduledJobs')[0]));
    }

    public function test_a_parameter_the_api_refuses_is_marked_on_the_form_with_what_was_typed(): void
    {
        $this->signInHolding(PermissionKey::SystemJobView, PermissionKey::SystemScheduledJobView, PermissionKey::SystemScheduledJobCreate, PermissionKey::SystemScheduledJobDelete);
        $this->organizationIn();
        $this->refuse('POST', '/api/v1/scheduledJobs', 422, 'notSchedulable', 'That job cannot be scheduled with those parameters.', ['parameters.days' => 'This is a whole number of days.']);
        $this->respond('GET', '/api/v1/schedulableJobs', 200, ['items' => [self::schedulableJob()], 'previousCursor' => null, 'nextCursor' => null]);

        $this->post('/admin/jobs/schedulable/integrationKeys.announceQuietKeys', [
            'schedule' => 'daily',
            'parameters' => ['days' => '7.5'],
            'types' => ['days' => 'number'],
        ])->assertRedirect('http://localhost/admin/jobs/schedulable/integrationKeys.announceQuietKeys');

        $this->assertSame(['days' => 7.5], self::bodyOf($this->sent('POST', '/api/v1/scheduledJobs')[0])['parameters']);
        $response = $this->get('/admin/jobs/schedulable/integrationKeys.announceQuietKeys')->assertOk();
        $response->assertSee('That job cannot be scheduled with those parameters.')->assertSee('This is a whole number of days.');
        $response->assertSee('value="7.5"', false)->assertSee('is-invalid', false)->assertSee('name="schedule" value="daily" checked', false);
    }

    public function test_a_whole_number_too_long_to_hold_is_sent_as_typed_for_the_api_to_refuse(): void
    {
        $this->signInHolding(PermissionKey::SystemJobView, PermissionKey::SystemScheduledJobView, PermissionKey::SystemScheduledJobCreate, PermissionKey::SystemScheduledJobDelete);
        $this->refuse('POST', '/api/v1/scheduledJobs', 422, 'notSchedulable', 'That job cannot be scheduled with those parameters.', ['parameters.days' => 'This is a whole number of days.']);
        $this->refuse('POST', '/api/v1/scheduledJobs', 422, 'notSchedulable', 'That job cannot be scheduled with those parameters.', ['parameters.days' => 'This is a whole number of days.']);

        foreach (['12345678901234567890', '-123456789012345678'] as $typed) {
            $this->post('/admin/jobs/schedulable/integrationKeys.announceQuietKeys', ['schedule' => 'daily', 'parameters' => ['days' => $typed], 'types' => ['days' => 'number']]);
        }

        $sent = $this->sent('POST', '/api/v1/scheduledJobs');
        $this->assertSame(['days' => '12345678901234567890'], self::bodyOf($sent[0])['parameters']);
        $this->assertSame(['days' => -123456789012345678], self::bodyOf($sent[1])['parameters']);
    }

    public function test_removing_a_scheduled_job_calls_the_api_and_says_so(): void
    {
        $this->signInHolding(PermissionKey::SystemScheduledJobCreate, PermissionKey::SystemScheduledJobDelete);
        $this->respond('DELETE', '/api/v1/scheduledJobs/'.self::SCHEDULED_ID, 204);

        $this->post('/admin/jobs/'.self::SCHEDULED_ID.'/remove', ['etag' => self::TAG])->assertRedirect('http://localhost/admin/jobs');

        $this->assertCount(1, $this->sent('DELETE', '/api/v1/scheduledJobs/'.self::SCHEDULED_ID));
        $this->assertSame('Job deleted', session('admin.done'));
    }

    public function test_a_refused_remove_is_shown_in_the_apis_words(): void
    {
        $this->signInHolding(PermissionKey::SystemJobView, PermissionKey::SystemScheduledJobView, PermissionKey::SystemScheduledJobCreate, PermissionKey::SystemScheduledJobDelete);
        $this->organizationIn();
        $this->refuse('DELETE', '/api/v1/scheduledJobs/'.self::SCHEDULED_ID, 404, 'notFound', 'That was not found.');
        $this->respond('GET', '/api/v1/scheduledJobs', 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => null]);

        $this->post('/admin/jobs/'.self::SCHEDULED_ID.'/remove', ['etag' => self::TAG]);

        $this->get('/admin/jobs')->assertOk()->assertSee('That was not found.')->assertSee('data-code="notFound"', false);
    }

    public function test_the_jobs_screens_register_their_lists_declarations(): void
    {
        $this->assertEquals(JobQueueList::declaration(), app(ListRegistry::class)->named(JobQueueList::ROUTE, JobQueueList::OPERATION));
        $this->assertEquals(ScheduledJobRunList::declaration(), app(ListRegistry::class)->named(ScheduledJobRunList::ROUTE, ScheduledJobRunList::OPERATION));
    }

    public function test_the_background_jobs_draw_status_and_job_type_from_the_start_and_their_built_in_views(): void
    {
        $this->signInHolding(PermissionKey::SystemJobView);
        $this->organizationIn();
        $this->respond('GET', '/api/v1/jobQueueItems', 200, ['items' => [self::jobQueueItem('done')], 'previousCursor' => null, 'nextCursor' => null]);

        $plain = (string) $this->get('/admin/jobs/queue')->assertOk()->getContent();
        $failed = (string) $this->get('/admin/jobs/queue?state=failed')->assertOk()->getContent();

        $this->assertSame([['returnTotalSize' => 'true'], ['state' => 'failed', 'returnTotalSize' => 'true']], array_map(self::queryOf(...), $this->sent('GET', '/api/v1/jobQueueItems')), 'Nothing narrows the list that its address does not say.');
        $form = self::between($plain, '<form method="get" action="http://localhost/admin/jobs/queue"', '</form>');
        foreach (['state' => 'Status', 'type' => 'Job type'] as $field => $label) {
            $this->assertMatchesRegularExpression('#data-testid="pill-'.$field.'".*?<summary class="btn mh-btn--soft mh-pill">'.$label.'<#s', $form, $label.' is shown, not set.');
        }
        $this->assertMatchesRegularExpression('#name="state" value="running"\s*>\s*<span>Running</span>#', $form, 'A status in the words the rows read.');
        $this->assertStringContainsString('>Done</span>', $plain);
        $views = self::between($plain, 'data-testid="views"', '</details>');
        $this->assertStringContainsString('<summary class="btn mh-btn--soft">Views<', $views);
        $at = 0;
        foreach (['waiting' => 'Waiting', 'running' => 'Running', 'done' => 'Done', 'failed' => 'Failed'] as $state => $name) {
            $here = strpos($views, '<a class="dropdown-item" href="http://localhost/admin/jobs/queue?state='.$state.'&amp;view=built-in-'.$state.'" data-mh-target="listBar listResults" aria-describedby="listBarBuiltIn">'.$name.'<span class="mh-bar__builtIn" title="Built-in view.');
            $this->assertNotFalse($here, $name);
            $this->assertGreaterThan($at, $here);
            $at = $here;
        }
        $this->assertStringContainsString('<summary class="btn mh-btn--soft">View: Failed<', $failed);
        foreach (['Find a job type', 'Which jobs', 'data-testid="saveAsNewView"', 'data-testid="addFilter"'] as $none) {
            $this->assertStringNotContainsString($none, $plain, 'Nothing of the old filters, no saved views and nothing under Add filter.');
        }
    }

    public function test_the_background_jobs_send_their_filters_by_apply_and_keep_them_on_the_next_page(): void
    {
        $this->signInHolding(PermissionKey::SystemJobView);
        $this->organizationIn();
        $this->respond('GET', '/api/v1/jobQueueItems', 200, ['items' => [self::jobQueueItem('failed')], 'previousCursor' => null, 'nextCursor' => 'nextItems']);

        $html = (string) $this->get('/admin/jobs/queue?state=failed&type=hook.deliver&view=built-in-failed')->assertOk()->getContent();

        $this->assertSame(['state' => 'failed', 'type' => 'hook.deliver', 'returnTotalSize' => 'true'], self::queryOf($this->sent('GET', '/api/v1/jobQueueItems')[0]));
        $this->assertStringContainsString('>Job type: hook.deliver<', $html);
        $this->assertStringContainsString('>Status: Failed<', $html);
        $this->assertStringContainsString('href="http://localhost/admin/jobs/queue?state=failed&amp;type=hook.deliver&amp;cursor=nextItems"', $html, 'The next page keeps the filters.');
        $this->assertStringContainsString('href="http://localhost/admin/jobs/queue" data-mh-tour-target="barClearAll" data-mh-target="listBar listResults" data-testid="clearAll"', $html);
    }

    public function test_the_runs_draw_their_bar_pass_their_filters_and_keep_them_on_the_next_page(): void
    {
        $this->signInHolding(PermissionKey::SystemJobView);
        $this->organizationIn();
        $this->respond('GET', '/api/v1/scheduledJobRuns', 200, ['items' => [self::failedRun()], 'previousCursor' => null, 'nextCursor' => 'nextRuns']);

        $response = $this->get('/admin/jobs/runs?state=failed&job=scheduling.purgeRuns')->assertOk();

        $this->assertSame(['job' => 'scheduling.purgeRuns', 'state' => 'failed', 'returnTotalSize' => 'true'], self::queryOf($this->sent('GET', '/api/v1/scheduledJobRuns')[0]));
        PageCells::assertNoneHolds($response, '4242');
        $response->assertDontSee('worker-one')->assertSee('bg-danger-lt', false)->assertSee('>Failed</span>', false);
        $html = (string) $response->getContent();
        $this->assertMatchesRegularExpression('#data-label="Job">\s*Purge runs\s*</td>#', $html);
        $this->assertStringContainsString('>Status: Failed<', $html);
        $this->assertStringContainsString('>Job: scheduling.purgeRuns<', $html);
        $this->assertStringContainsString('<summary class="btn mh-btn--soft">Views<', $html, 'A filter beside the status is no built-in view.');
        $at = 0;
        $failed = (string) $this->get('/admin/jobs/runs?state=failed')->assertOk()->getContent();
        $this->assertStringContainsString('<summary class="btn mh-btn--soft">View: Failed<', $failed, 'The failed runs, as a needs-attention item links to them.');
        foreach (['running' => 'Running', 'succeeded' => 'Succeeded', 'failed' => 'Failed'] as $state => $name) {
            $here = strpos($html, '<a class="dropdown-item" href="http://localhost/admin/jobs/runs?state='.$state.'&amp;view=built-in-'.$state.'" data-mh-target="listBar listResults" aria-describedby="listBarBuiltIn">'.$name.'<span class="mh-bar__builtIn" title="Built-in view.');
            $this->assertNotFalse($here, $name);
            $this->assertGreaterThan($at, $here);
            $at = $here;
        }
        $response->assertSee('href="http://localhost/admin/jobs/runs?state=failed&amp;job=scheduling.purgeRuns&amp;cursor=nextRuns"', false);
        self::assertNothingInline($response);
    }

    public function test_the_scheduled_job_the_schedule_sets_is_said_in_a_line_carried_by_apply_and_kept_by_clear_all(): void
    {
        $this->signInHolding(PermissionKey::SystemJobView);
        $this->organizationIn();
        $this->respond('GET', '/api/v1/scheduledJobRuns', 200, ['items' => [self::failedRun()], 'previousCursor' => null, 'nextCursor' => null]);

        $html = (string) $this->get('/admin/jobs/runs?state=failed&scheduledJobId='.self::SCHEDULED_ID)->assertOk()->getContent();

        $this->assertSame(['scheduledJobId' => self::SCHEDULED_ID, 'state' => 'failed', 'returnTotalSize' => 'true'], self::queryOf($this->sent('GET', '/api/v1/scheduledJobRuns')[0]));
        $this->assertStringContainsString('<p class="mb-3" data-testid="oneScheduledJob">The runs of one scheduled job. <a href="http://localhost/admin/jobs/runs?state=failed" data-mh-target="listElsewhere listBar listResults">Show all runs</a></p>', $html, 'Show all runs clears that filter alone.');
        $form = self::between($html, '<form method="get" action="http://localhost/admin/jobs/runs"', '</form>');
        $this->assertStringContainsString('<input type="hidden" name="scheduledJobId" value="'.self::SCHEDULED_ID.'">', $form, 'Apply carries it.');
        $this->assertStringNotContainsString('pill-scheduledJobId', $html, 'It has no pill.');
        $this->assertStringContainsString('href="http://localhost/admin/jobs/runs?scheduledJobId='.self::SCHEDULED_ID.'" data-mh-tour-target="barClearAll" data-mh-target="listBar listResults" data-testid="clearAll"', $html, 'Clear all keeps it.');
        $this->assertStringContainsString('<summary class="btn mh-btn--soft">View: Failed<', $html, 'A built-in view is open with it set.');
    }

    public function test_an_address_of_the_jobs_lists_the_reader_mends_is_answered_with_a_redirect_before_anything_is_read(): void
    {
        $this->signInHolding(PermissionKey::SystemJobView);
        $this->organizationIn();

        $this->get('/admin/jobs/runs?status=failed&scheduledJobId=&job=')->assertStatus(303)->assertRedirect('http://localhost/admin/jobs/runs');
        $this->get('/admin/jobs/queue?state=stuck&type=hook.deliver')->assertStatus(303)->assertRedirect('http://localhost/admin/jobs/queue?type=hook.deliver');

        $this->assertSame([], [...$this->sent('GET', '/api/v1/scheduledJobRuns'), ...$this->sent('GET', '/api/v1/jobQueueItems')], 'A list is asked only at the address as mended.');
    }

    public function test_a_refusal_of_a_jobs_list_is_shown_above_its_rows_under_the_bar(): void
    {
        $this->signInHolding(PermissionKey::SystemJobView);
        $this->organizationIn();
        $this->refuse('GET', '/api/v1/scheduledJobRuns', 400, 'invalidArgument', 'Check the job.', ['job' => 'There is no such job.']);
        $this->refuse('GET', '/api/v1/jobQueueItems', 400, 'invalidArgument', 'Check the job type.', ['type' => 'There is no such type.']);

        $runs = (string) $this->get('/admin/jobs/runs?job=nothing')->assertStatus(400)->getContent();
        $jobQueue = (string) $this->get('/admin/jobs/queue?type=nothing')->assertStatus(400)->getContent();

        foreach ([[$runs, 'Check the job.', 'data-testid="runs"', 'noRuns'], [$jobQueue, 'Check the job type.', 'data-testid="jobQueue"', 'noJobQueueItems']] as [$html, $words, $card, $empty]) {
            $this->assertLessThan(strpos($html, $words), strpos($html, 'data-testid="listBar"'), 'The bar stays above, to change the filter.');
            $this->assertLessThan(strpos($html, $words), strpos($html, $card));
            $this->assertStringNotContainsString('data-testid="'.$empty.'"', $html);
            $this->assertStringNotContainsString('is-invalid', $html, 'No field of the old form is marked.');
        }
    }

    public function test_a_failed_job_queue_item_can_be_tried_again(): void
    {
        $this->signInHolding(PermissionKey::SystemJobView, PermissionKey::SystemScheduledJobView, PermissionKey::SystemJobQueueItemRetry);
        $this->organizationIn();
        $this->respond('GET', '/api/v1/jobQueueItems', 200, ['items' => [self::jobQueueItem('failed'), self::jobQueueItem('done', 'JobQ0002')], 'previousCursor' => null, 'nextCursor' => null]);
        $this->respond('POST', '/api/v1/jobQueueItems/'.self::ITEM_ID.'/retry', 202, self::jobQueueItem('waiting'));

        $response = $this->get('/admin/jobs/queue')->assertOk();

        $response->assertSee('The address answered 500.')->assertSee('href="http://localhost/admin/log?requestId=Requ0001"', false);
        $this->assertSame(1, substr_count((string) $response->getContent(), '/retry"'), 'Only a failed item is offered again.');

        $this->post('/admin/jobs/queue/'.self::ITEM_ID.'/retry')->assertRedirect('http://localhost/admin/jobs/queue');
        $this->assertCount(1, $this->sent('POST', '/api/v1/jobQueueItems/'.self::ITEM_ID.'/retry'));
        $this->assertSame('Retry ordered', session('admin.done'));
    }

    public function test_an_item_that_has_not_failed_is_refused_in_the_apis_words(): void
    {
        $this->signInHolding(PermissionKey::SystemJobQueueItemRetry);
        $this->refuse('POST', '/api/v1/jobQueueItems/'.self::ITEM_ID.'/retry', 409, 'notFailed', 'Only a failed item can be tried again.');

        $this->post('/admin/jobs/queue/'.self::ITEM_ID.'/retry')->assertRedirect('http://localhost/admin/jobs/queue');

        $this->assertSame(['code' => 'notFailed', 'message' => 'Only a failed item can be tried again.', 'fields' => []], session('admin.refusal'));
    }

    public function test_try_again_in_place_redraws_the_jobs_as_they_were_filtered_with_the_notice(): void
    {
        $this->signInHolding(PermissionKey::SystemJobView, PermissionKey::SystemScheduledJobView, PermissionKey::SystemJobQueueItemRetry);
        $this->organizationIn();
        $this->respond('POST', '/api/v1/jobQueueItems/'.self::ITEM_ID.'/retry', 202, self::jobQueueItem('waiting'));
        $page = 'http://localhost/admin/jobs/queue?state=failed&type=hook.deliver';

        $this->call('POST', '/admin/jobs/queue/'.self::ITEM_ID.'/retry', ['state' => 'failed', 'type' => 'hook.deliver'], [], [], InPlace::pressed(ListBar::RESULTS, $page))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, $page);
        $this->respond('GET', '/api/v1/jobQueueItems', 200, ['items' => [self::jobQueueItem('failed', 'JobQ0002')], 'previousCursor' => null, 'nextCursor' => null]);
        $html = (string) $this->get($page, InPlace::read(ListBar::RESULTS))->assertOk()->getContent();

        $results = InPlace::part($html, ListBar::RESULTS);
        $this->assertStringNotContainsString('data-id="'.self::ITEM_ID.'"', $results, 'The job tried again has left the failed jobs.');
        $this->assertStringContainsString('name="state" value="failed"', $results, 'Each Try again carries the filters it was drawn with.');
        $this->assertStringContainsString('data-mh-notice data-testid="done">Retry ordered</div>', $html);
        $this->assertSame(['state' => 'failed', 'type' => 'hook.deliver', 'returnTotalSize' => 'true'], self::queryOf($this->sent('GET', '/api/v1/jobQueueItems')[0]));
    }

    public function test_a_refused_try_again_is_drawn_beside_its_job(): void
    {
        $this->signInHolding(PermissionKey::SystemJobView, PermissionKey::SystemScheduledJobView, PermissionKey::SystemJobQueueItemRetry);
        $this->organizationIn();
        $this->refuse('POST', '/api/v1/jobQueueItems/'.self::ITEM_ID.'/retry', 409, 'notFailed', 'Only a failed item can be tried again.');
        $page = 'http://localhost/admin/jobs/queue';

        $this->call('POST', '/admin/jobs/queue/'.self::ITEM_ID.'/retry', [], [], [], InPlace::pressed(ListBar::RESULTS, $page))->assertRedirect($page);
        $this->respond('GET', '/api/v1/jobQueueItems', 200, ['items' => [self::jobQueueItem('failed'), self::jobQueueItem('failed', 'JobQ0002')], 'previousCursor' => null, 'nextCursor' => null]);
        $html = (string) $this->get($page)->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#data-id="'.self::ITEM_ID.'">.*?</tr>\s*<tr data-testid="retryRefused">.*?Only a failed item can be tried again\.#s', InPlace::part($html, ListBar::RESULTS));
        $this->assertSame(1, substr_count($html, 'Only a failed item can be tried again.'), 'Said once, beside its control.');
    }

    public function test_try_again_without_the_permission_is_drawn_disabled_in_the_jobs(): void
    {
        $this->signInHolding(PermissionKey::SystemJobView);
        $this->organizationIn();
        $page = 'http://localhost/admin/jobs/queue';
        $this->respond('GET', '/api/v1/jobQueueItems', 200, ['items' => [self::jobQueueItem('failed')], 'previousCursor' => null, 'nextCursor' => null]);

        $this->assertMatchesRegularExpression('/<button type="button" [^>]*disabled(="")? title="[^"]*" data-testid="retry-'.self::ITEM_ID.'">Try again/', InPlace::part((string) $this->get($page)->getContent(), ListBar::RESULTS));
    }

    public function test_each_jobs_remove_goes_with_its_own_tag_and_after_a_change_since_only_the_refused_row_keeps_the_tag_it_sent(): void
    {
        $this->signInHolding(PermissionKey::SystemJobView, PermissionKey::SystemScheduledJobView, PermissionKey::SystemScheduledJobCreate, PermissionKey::SystemScheduledJobDelete);
        $this->organizationIn();
        $second = 'Sche0002';
        $drawn = '"r00000000000000000000000000000001"';
        $other = '"r00000000000000000000000000000002"';
        $page = 'http://localhost/admin/jobs';
        $rows = static fn (string $first): array => ['items' => [
            ['etag' => $first] + self::scheduledJob(self::SCHEDULED_ID, 'integrationKeys.announceQuietKeys', 'morning'),
            ['etag' => $other] + self::scheduledJob($second, 'integrationKeys.announceQuietKeys', 'daily'),
        ], 'previousCursor' => null, 'nextCursor' => null];
        $this->respond('GET', '/api/v1/scheduledJobs', 200, $rows($drawn));
        $this->refuse('DELETE', '/api/v1/scheduledJobs/'.self::SCHEDULED_ID, 412, 'changedSinceRead', 'Someone changed this since you opened it. Open it again and make your change there.');
        $this->respond('GET', '/api/v1/scheduledJobs', 200, $rows('"r0000000000000000000000000000beef"'));
        $rowTag = static fn (string $html, string $id): string => preg_match('#action="[^"]*/admin/jobs/'.$id.'/remove".*?name="etag" value="([^"]*)"#s', $html, $found) === 1 ? html_entity_decode($found[1]) : '';

        $first = (string) $this->get($page)->assertOk()->getContent();
        $this->call('POST', '/admin/jobs/'.self::SCHEDULED_ID.'/remove', ['etag' => $drawn], [], [], InPlace::pressed(ListScheduledJobs::LIST, $page))->assertRedirect($page);
        $list = InPlace::part((string) $this->get($page)->assertOk()->getContent(), ListScheduledJobs::LIST);

        $this->assertSame([$drawn, $other], [$rowTag($first, self::SCHEDULED_ID), $rowTag($first, $second)]);
        $this->assertSame([$drawn], $this->sent('DELETE', '/api/v1/scheduledJobs/'.self::SCHEDULED_ID)[0]->header('If-Match'));
        $this->assertStringContainsString('Someone changed this since you opened it. Open it again and make your change there.', $list);
        $this->assertSame([$drawn, $other], [$rowTag($list, self::SCHEDULED_ID), $rowTag($list, $second)], 'The refused row keeps the tag it sent; the other carries its own.');
    }

    public function test_remove_in_place_redraws_the_page_of_the_schedule_it_was_on_and_a_refusal_is_drawn_beside_the_job(): void
    {
        $this->signInHolding(PermissionKey::SystemJobView, PermissionKey::SystemScheduledJobView, PermissionKey::SystemScheduledJobCreate, PermissionKey::SystemScheduledJobDelete);
        $this->organizationIn();
        $this->respond('DELETE', '/api/v1/scheduledJobs/'.self::SCHEDULED_ID, 204);
        $this->refuse('DELETE', '/api/v1/scheduledJobs/'.self::SCHEDULED_ID, 404, 'notFound', 'That job is no longer on the schedule.');
        $page = 'http://localhost/admin/jobs?cursor=secondPage';

        $this->call('POST', '/admin/jobs/'.self::SCHEDULED_ID.'/remove', ['etag' => self::TAG, 'cursor' => 'secondPage'], [], [], InPlace::pressed(ListScheduledJobs::LIST, $page))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, $page);
        $this->respond('GET', '/api/v1/scheduledJobs', 200, ['items' => [self::builtInJob('scheduling.purgeRuns', self::timing('daily', '00:00'))], 'previousCursor' => null, 'nextCursor' => null]);
        $this->respond('GET', '/api/v1/scheduledJobs', 200, ['items' => [self::scheduledJob(self::SCHEDULED_ID, 'integrationKeys.announceQuietKeys', 'morning')], 'previousCursor' => null, 'nextCursor' => null]);
        $html = (string) $this->get($page, InPlace::read(ListScheduledJobs::LIST))->assertOk()->getContent();

        $this->assertStringNotContainsString('data-job="integrationKeys.announceQuietKeys"', InPlace::part($html, ListScheduledJobs::LIST));
        $this->assertStringContainsString('data-mh-notice data-testid="done">Job deleted</div>', $html);
        $this->assertSame(['cursor' => 'secondPage', 'returnTotalSize' => 'true'], self::queryOf($this->sent('GET', '/api/v1/scheduledJobs')[0]));

        $this->call('POST', '/admin/jobs/'.self::SCHEDULED_ID.'/remove', ['etag' => self::TAG], [], [], InPlace::pressed(ListScheduledJobs::LIST, 'http://localhost/admin/jobs'))->assertRedirect('http://localhost/admin/jobs');
        $list = InPlace::part((string) $this->get('/admin/jobs')->assertOk()->getContent(), ListScheduledJobs::LIST);

        $this->assertMatchesRegularExpression('#data-job="integrationKeys.announceQuietKeys">.*?</tr>\s*<tr data-testid="removeRefused">.*?That job is no longer on the schedule\.#s', $list);
        $this->assertStringContainsString('data-mh-target="'.ListScheduledJobs::LIST.'"', $list);
    }

    /**
     * A built-in job as the API answers it.
     *
     * @param  string  $job  Its key.
     * @param  ?array<string, mixed>  $timing  When it runs, as declared; null where the API gives none.
     * @return array<string, mixed>
     */
    private static function builtInJob(string $job, ?array $timing): array
    {
        $answer = self::scheduledJob(null, $job, 'daily', builtIn: true);
        $answer['schedule'] = null;
        if ($timing !== null) {
            $answer['timing'] = $timing;
        }

        return $answer;
    }

    /**
     * When a built-in job runs, as the API answers it.
     *
     * @param  string  $frequency  How often.
     * @param  ?string  $time  Its time, `HH:MM`, for a daily or weekly job.
     * @param  ?int  $dayOfWeek  Its day, 0 for Sunday, for a weekly job.
     * @param  string  $zone  The time zone it is declared in.
     * @return array<string, mixed>
     */
    private static function timing(string $frequency, ?string $time = null, ?int $dayOfWeek = null, string $zone = 'UTC'): array
    {
        return ['frequency' => $frequency, 'time' => $time, 'dayOfWeek' => $dayOfWeek, 'timeZone' => $zone];
    }

    /**
     * A scheduled job as the API answers it.
     *
     * @param  ?string  $id  Its id; null for a built-in job.
     * @param  string  $job  Its key.
     * @param  string  $schedule  Its schedule.
     * @param  bool  $builtIn  Whether it comes with the system.
     * @param  array<string, string|int|bool>  $parameters  Its parameters.
     * @return array<string, mixed>
     */
    private static function scheduledJob(?string $id, string $job, string $schedule, bool $builtIn = false, array $parameters = []): array
    {
        return [
            'id' => $id,
            'etag' => '"r25b0a50ee24f34712d69ad0e0b1f7185"',
            'job' => $job,
            'builtIn' => $builtIn,
            'schedule' => $schedule,
            'runAt' => $schedule === 'once' ? gmdate('Y-m-d\TH:i:s\Z', time() + 3600) : null,
            'parameters' => $parameters === [] ? new \stdClass : $parameters,
            'scheduledByPersonId' => $builtIn ? null : self::PERSON_ID,
            'lastRunAt' => gmdate('Y-m-d\TH:i:s\Z', time() - 600),
            'lastSuccessAt' => null,
        ];
    }

    /**
     * A schedulable job as the API answers it.
     *
     * @param  string  $job  Its key.
     * @return array<string, mixed>
     */
    private static function schedulableJob(string $job = 'integrationKeys.announceQuietKeys'): array
    {
        return [
            'etag' => '"r033e35adcc2db6dbf91d2947270c4313"',
            'job' => $job,
            'description' => 'Announces each quiet key once.',
            'parameters' => [
                ['name' => 'days', 'type' => 'number', 'required' => true],
                ['name' => 'dryRun', 'type' => 'boolean', 'required' => false],
                ['name' => 'note', 'type' => 'string', 'required' => false],
            ],
        ];
    }

    /**
     * An item of the job queue as the API answers it.
     *
     * @param  string  $state  Its state.
     * @param  string  $id  Its id.
     * @return array<string, mixed>
     */
    private static function jobQueueItem(string $state, string $id = self::ITEM_ID): array
    {
        return [
            'id' => $id,
            'etag' => '"r25b0a50ee24f34712d69ad0e0b1f7185"',
            'type' => 'hook.deliver',
            'state' => $state,
            'attempts' => 3,
            'nextAttemptAt' => null,
            'lastError' => $state === 'failed' ? 'The address answered 500.' : null,
            'requestId' => 'Requ0001',
            'createdAt' => gmdate('Y-m-d\TH:i:s\Z', time() - 3600),
        ];
    }

    /**
     * A run of a scheduled job as the API answers it, one that failed.
     *
     * @return array<string, mixed>
     */
    private static function failedRun(): array
    {
        return [
            'id' => 'Run00000',
            'etag' => '"r463d4b44f0b4775dd8d68683251eca80"',
            'job' => 'scheduling.purgeRuns',
            'scheduledJobId' => null,
            'state' => 'failed',
            'processId' => 4242,
            'host' => 'worker-one',
            'startedAt' => gmdate('Y-m-d\TH:i:s\Z', time() - 120),
            'endedAt' => gmdate('Y-m-d\TH:i:s\Z', time() - 60),
        ];
    }

    /**
     * The part of a page from one text to the next text after it.
     *
     * @param  string  $html  The page.
     * @param  string  $from  Where the part begins.
     * @param  string  $to  Where it ends.
     */
    private static function between(string $html, string $from, string $to): string
    {
        $start = strpos($html, $from);
        self::assertNotFalse($start, 'The page draws '.$from.'.');
        $end = strpos($html, $to, $start + strlen($from));
        self::assertNotFalse($end, 'The page draws '.$to.' after '.$from.'.');

        return substr($html, $start, $end - $start);
    }
}
