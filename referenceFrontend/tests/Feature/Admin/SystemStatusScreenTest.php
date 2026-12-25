<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\System\MigrationList;
use App\Http\Controllers\Admin\System\ShowSystemStatus;
use App\Http\Middleware\RespondToModal;
use App\Support\Admin\Lists\ListBar;
use App\Support\Admin\Lists\ListRegistry;
use App\Support\Kit\NoPermission;
use Illuminate\Support\Carbon;
use Tests\Support\InPlace;

/**
 * The System status page through the whole frontend, the API answering as the contract describes its operations: the
 * calls it makes on opening, each line of the Database and Server cards in each state, the migrations under the list's
 * bar with their deferred steps, Try again sent as a page and in place through the reauthentication, and each control a
 * person lacks the permission for drawn disabled (ADM-17, OPS-12, SEC-59).
 */
final class SystemStatusScreenTest extends SystemScreenTestCase
{
    private const string FAILED = '0001_01_01_000003_index_people_by_name';

    private const string RUNNING = '0001_01_01_000002_split_event_times';

    private const string APPLIED = '0001_01_01_000001_add_people';

    private const string WAITING = '0001_01_01_000004_add_rooms';

    private const string VERSION = '0123456789abcdef0123456789abcdef01234567';

    public function test_the_page_asks_the_four_reads_on_opening_and_draws_a_system_that_is_well(): void
    {
        $this->signInHolding(PermissionKey::SystemJobView, PermissionKey::SystemScheduledJobView, PermissionKey::SystemSearchStateView, PermissionKey::SystemBackupView, PermissionKey::SystemPluginFaultView, PermissionKey::SystemPluginSettingView, PermissionKey::SystemPluginView);
        $this->respond('GET', '/api/v1/systemStatus', 200, self::systemStatus());
        $this->respond('GET', '/api/v1/migrations', 200, ['items' => [self::migration(self::APPLIED)], 'previousCursor' => null, 'nextCursor' => null]);
        $this->respond('GET', '/api/v1/searchState', 200, self::search(true, true, false, 4, 4));
        $this->respond('GET', '/api/v1/backups/status', 200, self::backups(true, false, 'succeeded'));

        $response = $this->get('/admin/system')->assertOk();
        $html = (string) $response->getContent();

        foreach (['/api/v1/systemStatus', '/api/v1/migrations', '/api/v1/searchState', '/api/v1/backups/status'] as $path) {
            $this->assertCount(1, $this->sent('GET', $path), $path);
        }
        self::assertNothingInline($response);
        $response->assertSeeText('Where the database\'s migrations stand, and how the server\'s background work is doing. Nothing on this page changes the database.');
        $database = InPlace::part($html, ShowSystemStatus::DATABASE);
        $this->assertStringContainsString('Up to date. 12 migrations applied.', $database);
        $this->assertStringContainsString('Last upgrade: 7', $database);
        $this->assertStringContainsString('Every deferred step has run.', $database);
        $this->assertStringContainsString('Free disk on the database host: 20.0 GB, of which 1.0 GB is kept free.', $database);
        $this->assertStringNotContainsString('This page applies nothing.', $database);
        $server = self::text(InPlace::part($html, ShowSystemStatus::SERVER));
        $this->assertStringContainsString('<code title="'.self::VERSION.'">0123456789ab</code>', InPlace::part($html, ShowSystemStatus::SERVER));
        foreach (['Running. The last run started ', '0 waiting, 0 failed.', 'Working.', 'Last good backup ', ': passed.', 'Every plugin in use is working.'] as $line) {
            $this->assertStringContainsString($line, $server);
        }
        foreach (['runs failed', 'Stale.', 'differ', 'Being brought up to date', 'settings name'] as $none) {
            $this->assertStringNotContainsString($none, $server);
        }
        $this->assertStringContainsString('href="http://localhost/admin/jobs/runs" data-testid="jobsLink"', $html);
        $this->assertStringContainsString('href="http://localhost/admin/jobs/queue" data-testid="jobQueueLink"', $html);
        $this->assertStringContainsString('href="http://localhost/admin/search-engine" data-testid="searchLink"', $html);
        $this->assertStringContainsString('href="http://localhost/admin/backups" data-testid="backupsLink"', $html);
        $this->assertStringContainsString('href="http://localhost/admin/plugins" data-testid="pluginsLink"', $html);
    }

    public function test_a_person_who_may_not_see_search_backups_or_plugins_is_not_read_them_and_their_links_are_disabled(): void
    {
        $this->signInHolding(PermissionKey::SystemJobView);
        $this->respond('GET', '/api/v1/systemStatus', 200, self::systemStatus(plugins: false));
        $this->respond('GET', '/api/v1/migrations', 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => null]);

        $html = (string) $this->get('/admin/system')->assertOk()->getContent();

        $this->assertCount(0, $this->sent('GET', '/api/v1/searchState'));
        $this->assertCount(0, $this->sent('GET', '/api/v1/backups/status'));
        foreach (['Search' => 'searchLink', 'Backups' => 'backupsLink', 'Plugins' => 'pluginsLink'] as $label => $testid) {
            $this->assertStringContainsString('disabled title="'.NoPermission::WORDS.'" data-testid="'.$testid.'">'.$label.'<', $html, $label);
        }
        foreach (['search', 'backups', 'plugins'] as $value) {
            $this->assertStringNotContainsString('data-testid="'.$value.'"', $html, 'Its value is left out.');
        }
        $this->assertStringContainsString('No migrations found.', $html);
    }

    public function test_a_database_behind_the_code_names_what_waits_and_reads_itself_again_with_the_results_and_the_server(): void
    {
        $this->signInHolding(PermissionKey::SystemJobView);
        $this->respond('GET', '/api/v1/systemStatus', 200, self::systemStatus(database: [
            'upToDate' => false, 'appliedCount' => 10, 'waitingCount' => 2, 'waiting' => [self::WAITING, '0001_01_01_000005_add_doors'], 'lastUpgrade' => null,
            'stepsRunning' => [self::RUNNING, self::APPLIED], 'stepsFailed' => [self::FAILED], 'stepsWaiting' => [self::WAITING], 'freeDiskBytes' => null, 'diskMarginBytes' => 1073741824,
        ], plugins: false));
        $this->respond('GET', '/api/v1/migrations', 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => null]);

        $html = (string) $this->get('/admin/system')->assertOk()->getContent();

        $database = InPlace::part($html, ShowSystemStatus::DATABASE);
        $this->assertMatchesRegularExpression('#2 migrations waiting\. The database is behind the code\.</p>\s*<ul[^>]*>\s*<li><code>'.self::WAITING.'</code></li>\s*<li><code>0001_01_01_000005_add_doors</code></li>#', $database);
        $this->assertStringContainsString('A waiting migration is applied on the server by mh update, which takes a backup first. This page applies nothing.', $database);
        $this->assertStringNotContainsString('Last upgrade', $database);
        $this->assertStringContainsString('Running now: '.self::RUNNING.', '.self::APPLIED.'.', $database);
        $this->assertStringContainsString('Failed: 1 migration. Fix the cause, then press Try again on the migration below.', $database);
        $this->assertStringContainsString('Waiting to run: 1 migration.', $database);
        $this->assertStringNotContainsString('Every deferred step has run.', $database);
        $this->assertStringContainsString('The free disk on the database host can\'t be read, so deferred steps will not run. mh db disk-probe prints the statements that let the server read it.', $database);
        $this->assertMatchesRegularExpression('#<section[^>]*id="systemDatabase" data-mh-part[^>]*>#', $database);
        $this->assertStringNotContainsString('data-mh-read-again', $html, 'No part reads itself again while deferred steps run.');
    }

    public function test_the_server_card_says_what_is_wrong_and_links_to_what_failed(): void
    {
        $this->signInHolding(PermissionKey::SystemJobView, PermissionKey::SystemScheduledJobView, PermissionKey::SystemSearchStateView, PermissionKey::SystemBackupView, PermissionKey::SystemPluginView, PermissionKey::SystemPluginFaultView, PermissionKey::SystemPluginSettingView);
        $this->respond('GET', '/api/v1/systemStatus', 200, self::systemStatus(
            version: null,
            scheduler: ['lastRunStartedAt' => gmdate('Y-m-d\TH:i:s\Z', time() - 7200), 'stopped' => true, 'failedRunCount' => 3],
            jobQueue: ['waitingCount' => 4, 'failedCount' => 2, 'oldestWaitingSince' => gmdate('Y-m-d\TH:i:s\Z', time() - 3600), 'stuck' => true],
            pluginsWaiting: [2, 1],
        ));
        $this->respond('GET', '/api/v1/migrations', 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => null]);
        $this->respond('GET', '/api/v1/searchState', 200, self::search(true, false, true, 4, 3));
        $this->respond('GET', '/api/v1/backups/status', 200, self::backups(false, true, 'failed'));

        $html = (string) $this->get('/admin/system')->assertOk()->getContent();

        $server = self::text(InPlace::part($html, ShowSystemStatus::SERVER));
        foreach ([
            'Version Unknown',
            'Stopped. No run has started since ',
            '3 runs failed in the last day.',
            'Stuck. A job has waited since ',
            ' and no worker has taken it.',
            'Not working. The search engine does not answer. Being brought up to date now. 1 group differs from the records.',
            'No good backup yet. Stale. Last restore test ',
            ': failed.',
            '2 plugins in use are not being used. 1 setting names a plugin that is not in use.',
        ] as $line) {
            $this->assertStringContainsString($line, $server);
        }
        $this->assertStringContainsString('class="badge bg-warning-lt" data-testid="backupsStale">Stale.</span>', $html);
        $this->assertStringContainsString('href="http://localhost/admin/jobs/runs?state=failed" data-testid="jobsLink"', $html);
        $this->assertStringContainsString('href="http://localhost/admin/jobs/queue?state=failed" data-testid="jobQueueLink"', $html);
    }

    public function test_the_server_card_says_what_has_not_happened_yet(): void
    {
        $this->signInHolding(PermissionKey::SystemJobView, PermissionKey::SystemScheduledJobView, PermissionKey::SystemSearchStateView, PermissionKey::SystemBackupView, PermissionKey::SystemPluginView, PermissionKey::SystemPluginFaultView, PermissionKey::SystemPluginSettingView);
        $this->respond('GET', '/api/v1/systemStatus', 200, self::systemStatus(scheduler: ['lastRunStartedAt' => null, 'stopped' => true, 'failedRunCount' => 0], jobQueue: ['waitingCount' => 1, 'failedCount' => 0, 'oldestWaitingSince' => null, 'stuck' => false]));
        $this->respond('GET', '/api/v1/migrations', 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => null]);
        $this->respond('GET', '/api/v1/searchState', 200, self::search(false, false, false, 4, null));
        $this->refuse('GET', '/api/v1/backups/status', 503, 'unavailable', 'The backups can\'t be read right now.');

        $server = self::text(InPlace::part((string) $this->get('/admin/system')->assertOk()->getContent(), ShowSystemStatus::SERVER));

        foreach (['No run yet.', '1 waiting, 0 failed.', 'Not set up.', 'The backups can\'t be read right now.'] as $line) {
            $this->assertStringContainsString($line, $server);
        }
        $this->assertStringNotContainsString('differ', $server, 'A group the engine could not count differs from nothing.');
    }

    public function test_a_refused_status_and_a_refused_list_are_drawn_in_place_of_their_cards(): void
    {
        $this->signInHolding(PermissionKey::SystemJobView);
        $this->refuse('GET', '/api/v1/systemStatus', 403, 'permissionMissing', 'You may not see the system status.');
        $this->refuse('GET', '/api/v1/migrations', 403, 'permissionMissing', 'You may not see the migrations.');

        $html = (string) $this->get('/admin/system')->assertForbidden()->getContent();

        $this->assertStringContainsString('You may not see the system status.', InPlace::part($html, ShowSystemStatus::DATABASE));
        $this->assertStringContainsString('You may not see the system status.', InPlace::part($html, ShowSystemStatus::SERVER));
        $this->assertStringContainsString('You may not see the migrations.', InPlace::part($html, ListBar::RESULTS));
    }

    public function test_each_migration_shows_its_status_its_upgrade_and_its_deferred_steps_in_every_state(): void
    {
        $this->signInHolding(PermissionKey::SystemJobView, PermissionKey::SystemScheduledJobView, PermissionKey::SystemScheduledJobCreate, PermissionKey::SystemScheduledJobDelete);
        $this->respond('GET', '/api/v1/systemStatus', 200, self::systemStatus(plugins: false));
        $this->respond('GET', '/api/v1/migrations', 200, ['items' => [
            self::migration(self::WAITING, 'waiting', null, true, 'waiting', [self::step(1, 'waiting'), self::step(null, 'waiting')]),
            self::migration(self::FAILED, 'applied', 7, true, 'failed', [self::step(1, 'succeeded'), self::step(2, 'failed', 'Ran out of disk.'), self::step(3, 'interrupted'), self::step(null, 'waiting')]),
            self::migration(self::RUNNING, 'applied', 6, true, 'running', [self::step(1, 'running'), self::step(null, 'waiting')]),
            self::migration(self::APPLIED, 'applied', 5, false, null, []),
        ], 'previousCursor' => null, 'nextCursor' => null]);

        $html = (string) $this->get('/admin/system')->assertOk()->getContent();

        $results = InPlace::part($html, ListBar::RESULTS);
        $this->assertSame(4, substr_count($results, 'data-testid="migration"'));
        $this->assertSame(1, substr_count($results, '/retry"'), 'Only a migration whose steps failed is offered Try again.');
        $this->assertStringContainsString('action="http://localhost/admin/system/migrations/'.self::FAILED.'/retry" data-mh-target="systemDatabase listResults systemServer"', $results);
        $this->assertStringContainsString('>Try again<span class="visually-hidden"> '.self::FAILED.'</span></button>', $results);
        $this->assertMatchesRegularExpression('#<code>'.self::APPLIED.'</code>\s*<div class="text-secondary small" data-testid="notInCode">Its file is not in this code\.</div>#', $results);
        $this->assertSame(1, substr_count($results, 'notInCode'));
        $this->assertMatchesRegularExpression('#data-name="'.self::WAITING.'">.*?>Waiting</span></td>\s*<td data-label="Upgrade">—</td>#s', $results);
        foreach (['Waiting', 'Failed', 'Running'] as $state) {
            $this->assertStringContainsString('data-testid="stepsState">'.$state.'</span>', $results);
        }
        $this->assertSame(3, substr_count($results, 'data-testid="steps"'), 'A migration with no steps has no row of them.');
        $this->assertStringContainsString('aria-label="The deferred steps of '.self::FAILED.'"', $results);
        foreach (['Succeeded', 'Failed', 'Interrupted', 'Running'] as $state) {
            $this->assertMatchesRegularExpression('#data-label="Status"><span class="badge [a-z-]+">'.$state.'</span>#', $results, $state);
        }
        $this->assertStringContainsString('<td data-label="Error">Ran out of disk.</td>', $results);
        $this->assertSame(3, substr_count($results, '<td data-label="Step">Cleanup</td>'));
        $this->assertStringContainsString('<td data-label="Step">3</td>', $results);
    }

    public function test_each_migration_shows_when_it_applied_or_that_it_was_not_recorded(): void
    {
        $appliedAt = gmdate('Y-m-d\TH:i:s\Z', time() - 900);
        $this->signInHolding(PermissionKey::SystemJobView);
        $this->respond('GET', '/api/v1/systemStatus', 200, self::systemStatus(plugins: false));
        $this->respond('GET', '/api/v1/migrations', 200, ['items' => [
            self::migration(self::WAITING, 'waiting', null),
            self::migration(self::RUNNING, 'applied', 6, appliedAt: $appliedAt),
            self::migration(self::APPLIED, 'applied', 5),
        ], 'previousCursor' => null, 'nextCursor' => null]);

        $results = InPlace::part((string) $this->get('/admin/system')->assertOk()->getContent(), ListBar::RESULTS);

        $this->assertMatchesRegularExpression('#<th[^>]*>Upgrade</th>\s*<th[^>]*>Applied</th>#', $results);
        $this->assertMatchesRegularExpression('#data-name="'.self::RUNNING.'">.*?data-testid="appliedAt"[^>]*>\s*<time datetime="'.$appliedAt.'">#s', $results);
        $this->assertMatchesRegularExpression('#data-name="'.self::APPLIED.'">.*?data-testid="appliedAt"[^>]*>\s*<span class="text-secondary">Not recorded</span>#s', $results);
        $this->assertSame(1, substr_count($results, 'Not recorded'), 'A migration that waits has no moment to record.');
    }

    public function test_the_list_sends_its_filters_by_apply_keeps_them_on_the_next_page_and_offers_its_views(): void
    {
        $this->signInHolding(PermissionKey::SystemJobView);
        $this->respond('GET', '/api/v1/systemStatus', 200, self::systemStatus(plugins: false));
        $this->respond('GET', '/api/v1/migrations', 200, ['items' => [self::migration(self::APPLIED)], 'previousCursor' => null, 'nextCursor' => 'nextMigrations']);

        $html = (string) $this->get('/admin/system?state=applied&stepsState=failed')->assertOk()->getContent();
        $this->get('/admin/system?state=applied&stepsState=failed&cursor=nextMigrations')->assertOk();

        $this->assertSame([['state' => 'applied', 'stepsState' => 'failed', 'returnTotalSize' => 'true'], ['state' => 'applied', 'stepsState' => 'failed', 'cursor' => 'nextMigrations', 'returnTotalSize' => 'true']], array_map(self::queryOf(...), $this->sent('GET', '/api/v1/migrations')));
        $this->assertStringContainsString('>Status: Applied<', $html);
        $this->assertStringContainsString('>Deferred steps: Failed<', $html);
        $this->assertStringContainsString('href="http://localhost/admin/system?state=applied&amp;stepsState=failed&amp;cursor=nextMigrations"', $html, 'The next page keeps the filters.');
        $this->assertStringContainsString('href="http://localhost/admin/system" data-mh-tour-target="barClearAll" data-mh-target="listBar listResults" data-testid="clearAll"', $html);
        $views = (string) strstr($html, 'data-testid="views"');
        $at = 0;
        foreach (['state=applied&amp;view=built-in-applied' => 'Applied', 'state=waiting&amp;view=built-in-waiting' => 'Waiting', 'stepsState=failed&amp;view=built-in-steps-failed' => 'Steps failed'] as $query => $name) {
            $here = strpos($views, 'href="http://localhost/admin/system?'.$query.'" data-mh-target="listBar listResults" aria-describedby="listBarBuiltIn">'.$name.'<span class="mh-bar__builtIn" title="Built-in view.');
            $this->assertNotFalse($here, $name);
            $this->assertGreaterThan($at, $here);
            $at = $here;
        }
        $this->assertEquals(MigrationList::declaration(), app(ListRegistry::class)->named(MigrationList::ROUTE, MigrationList::OPERATION));
    }

    public function test_try_again_schedules_the_steps_once_now_through_the_reauthentication_and_goes_back_to_the_page_with_its_filters(): void
    {
        $this->freezeTime();
        $this->signInHolding(PermissionKey::SystemJobView, PermissionKey::SystemScheduledJobView, PermissionKey::SystemScheduledJobCreate, PermissionKey::SystemScheduledJobDelete);
        $this->reauthenticationNeededFor('POST', '/api/v1/scheduledJobs');
        $this->respond('POST', '/api/v1/scheduledJobs', 201, self::scheduled());
        $action = '/admin/system/migrations/'.self::FAILED.'/retry';

        $this->post($action, ['state' => 'applied', 'cursor' => 'nextMigrations', 'view' => 'built-in-applied'])->assertRedirect();
        $this->assertSame(['operationId' => 'scheduleJob', 'pathParameters' => []], array_intersect_key(self::bodyOf($this->sent('POST', '/api/v1/frontendReauthentications')[0]), ['operationId' => 0, 'pathParameters' => 0]));

        $this->sendAgainAfterTheReauthentication($action)->assertRedirect('http://localhost/admin/system?state=applied&cursor=nextMigrations&view=built-in-applied');

        $calls = $this->sent('POST', '/api/v1/scheduledJobs');
        $this->assertCount(2, $calls);
        $this->assertSame(
            ['job' => 'database.deferredSteps', 'schedule' => 'once', 'runAt' => Carbon::now('UTC')->format('Y-m-d\TH:i:s\Z'), 'parameters' => ['migration' => self::FAILED]],
            self::bodyOf($calls[1]),
        );
        $this->assertSame('Steps scheduled', session('admin.done'));
    }

    public function test_try_again_in_place_redraws_the_cards_and_the_list_with_the_done_line(): void
    {
        $this->signInHolding(PermissionKey::SystemJobView, PermissionKey::SystemScheduledJobView, PermissionKey::SystemScheduledJobCreate, PermissionKey::SystemScheduledJobDelete);
        $this->respond('POST', '/api/v1/scheduledJobs', 201, self::scheduled());
        $page = 'http://localhost/admin/system?stepsState=failed';

        $this->call('POST', '/admin/system/migrations/'.self::FAILED.'/retry', ['stepsState' => 'failed'], [], [], InPlace::pressed(ShowSystemStatus::RETRY_TARGET, $page))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, $page);
        $this->respond('GET', '/api/v1/systemStatus', 200, self::systemStatus(database: [...self::database(), 'stepsWaiting' => [self::FAILED]], plugins: false));
        $this->respond('GET', '/api/v1/migrations', 200, ['items' => [self::migration(self::FAILED, 'applied', 7, true, 'waiting', [self::step(1, 'waiting'), self::step(null, 'waiting')])], 'previousCursor' => null, 'nextCursor' => null]);
        $html = (string) $this->get($page, InPlace::read(ShowSystemStatus::RETRY_TARGET))->assertOk()->getContent();

        $parts = InPlace::parts($html, ShowSystemStatus::RETRY_TARGET);
        $this->assertStringContainsString('Waiting to run: 1 migration.', $parts[ShowSystemStatus::DATABASE]);
        $this->assertStringContainsString('data-testid="stepsState">Waiting</span>', $parts[ListBar::RESULTS]);
        $this->assertStringNotContainsString('/retry"', $parts[ListBar::RESULTS], 'Steps that wait again are not offered Try again.');
        $this->assertStringContainsString('0 waiting, 0 failed.', $parts[ShowSystemStatus::SERVER]);
        $this->assertStringContainsString('data-mh-notice data-testid="done">Steps scheduled</div>', $html);
    }

    public function test_a_refused_try_again_is_drawn_beside_the_migration_in_the_servers_words(): void
    {
        $this->signInHolding(PermissionKey::SystemJobView, PermissionKey::SystemScheduledJobView, PermissionKey::SystemScheduledJobCreate, PermissionKey::SystemScheduledJobDelete);
        $this->refuse('POST', '/api/v1/scheduledJobs', 422, 'notSchedulable', 'The deferred steps of that migration are running now.');
        $page = 'http://localhost/admin/system';

        $this->call('POST', '/admin/system/migrations/'.self::FAILED.'/retry', [], [], [], InPlace::pressed(ShowSystemStatus::RETRY_TARGET, $page))->assertRedirect($page);
        $this->respond('GET', '/api/v1/systemStatus', 200, self::systemStatus(database: [...self::database(), 'stepsFailed' => [self::FAILED]], plugins: false));
        $this->respond('GET', '/api/v1/migrations', 200, ['items' => [self::migration(self::APPLIED), self::migration(self::FAILED, 'applied', 7, true, 'failed', [self::step(1, 'failed', 'Ran out of disk.')])], 'previousCursor' => null, 'nextCursor' => null]);
        $html = (string) $this->get($page)->assertOk()->getContent();

        $results = InPlace::part($html, ListBar::RESULTS);
        $this->assertMatchesRegularExpression('#data-name="'.self::FAILED.'">.*?</tr>\s*<tr data-testid="retryRefused">.*?The deferred steps of that migration are running now\.#s', $results);
        $this->assertSame(1, substr_count($html, 'The deferred steps of that migration are running now.'), 'Said once, beside its control.');
    }

    public function test_try_again_after_an_answer_whose_outcome_is_not_known_sends_the_same_key_and_moment(): void
    {
        $this->signInHolding(PermissionKey::SystemJobView, PermissionKey::SystemScheduledJobView, PermissionKey::SystemScheduledJobCreate, PermissionKey::SystemScheduledJobDelete);
        $this->refuse('POST', '/api/v1/scheduledJobs', 503, 'unavailable', 'The member system did not answer in time.');
        $this->respond('POST', '/api/v1/scheduledJobs', 201, self::scheduled());
        $page = 'http://localhost/admin/system';
        $failed = static fn (): array => ['items' => [self::migration(self::APPLIED), self::migration(self::FAILED, 'applied', 7, true, 'failed', [self::step(1, 'failed', 'Ran out of disk.')])], 'previousCursor' => null, 'nextCursor' => null];
        $this->respond('GET', '/api/v1/systemStatus', 200, self::systemStatus(database: [...self::database(), 'stepsFailed' => [self::FAILED]], plugins: false));
        $this->respond('GET', '/api/v1/migrations', 200, $failed());
        $drawn = (string) $this->get($page)->assertOk()->getContent();
        $this->assertSame(1, preg_match('/name="idempotencyKey" value="([0-9a-f]{32})"/', $drawn, $key));
        $this->assertSame(1, preg_match('/name="drawnAt" value="([^"]+)"/', $drawn, $at));
        $key = $key[1] ?? '';
        $at = $at[1] ?? '';
        $this->travel(5)->minutes();

        $sending = ['idempotencyKey' => $key, 'drawnAt' => $at];
        $this->call('POST', '/admin/system/migrations/'.self::FAILED.'/retry', $sending, [], [], InPlace::pressed(ShowSystemStatus::RETRY_TARGET, $page))->assertRedirect($page);
        $this->respond('GET', '/api/v1/systemStatus', 200, self::systemStatus(database: [...self::database(), 'stepsFailed' => [self::FAILED]], plugins: false));
        $this->respond('GET', '/api/v1/migrations', 200, $failed());
        $again = InPlace::part((string) $this->get($page)->assertOk()->getContent(), ListBar::RESULTS);
        $this->assertStringContainsString('name="idempotencyKey" value="'.$key.'"', $again, 'Its Try again keeps the key it sent.');
        $this->assertStringContainsString('name="drawnAt" value="'.$at.'"', $again, 'And the moment, so the same press is the same call.');
        $this->call('POST', '/admin/system/migrations/'.self::FAILED.'/retry', $sending, [], [], InPlace::pressed(ShowSystemStatus::RETRY_TARGET, $page))->assertNoContent();

        $calls = $this->sent('POST', '/api/v1/scheduledJobs');
        $this->assertSame([$key, $key], [$calls[0]->header('Idempotency-Key')[0] ?? null, $calls[1]->header('Idempotency-Key')[0] ?? null]);
        $this->assertSame(self::bodyOf($calls[0]), self::bodyOf($calls[1]));
    }

    public function test_the_page_drawn_without_the_permissions_to_schedule_or_see_more_draws_each_control_disabled(): void
    {
        $drawing = 0;
        $this->assertControlsDisabledNotLeftOut('/admin/system', [PermissionKey::SystemJobView, PermissionKey::SystemScheduledJobView], function () use (&$drawing): void {
            $drawing++;
            $this->respond('GET', '/api/v1/systemStatus', 200, self::systemStatus(database: [...self::database(), 'stepsFailed' => [self::FAILED]], plugins: $drawing === 1));
            $this->respond('GET', '/api/v1/migrations', 200, ['items' => [self::migration(self::FAILED, 'applied', 7, true, 'failed', [self::step(1, 'failed')])], 'previousCursor' => null, 'nextCursor' => null]);
            $this->respond('GET', '/api/v1/searchState', 200, self::search(true, true, false, 1, 1));
            $this->respond('GET', '/api/v1/backups/status', 200, self::backups(true, false, 'succeeded'));
        });

        $this->assertMatchesRegularExpression('#<button type="button" class="btn btn-outline-secondary btn-sm" disabled(?:="")? title="'.preg_quote(NoPermission::WORDS, '#').'" data-testid="retry-'.self::FAILED.'">Try again<#', (string) $this->get('/admin/system')->getContent());
    }

    public function test_the_menu_offers_the_page_disabled_to_a_person_who_may_not_view_the_jobs(): void
    {
        $this->signInHolding(PermissionKey::SystemSettingView);
        $this->homeWithNoTaskLists();
        $this->get('/admin')->assertOk()->assertSee('aria-disabled="true" title="'.NoPermission::WORDS.'"><span class="nav-link-title">System status</span>', false);
    }

    /**
     * The status as readSystemStatus answers it.
     *
     * @param  ?string  $version  The commit; null where it cannot be read.
     * @param  ?array<string, mixed>  $database  The database's part; null for one up to date.
     * @param  ?array<string, mixed>  $scheduler  The scheduler's part; null for one running well.
     * @param  ?array<string, mixed>  $jobQueue  The job queue's part; null for one with nothing waiting.
     * @param  bool  $plugins  Whether the answer holds the plugins, as for a caller who may see them.
     * @param  array{0: int, 1: int}  $pluginsWaiting  The plugins and the settings that wait.
     * @return array<string, mixed>
     */
    private static function systemStatus(?string $version = self::VERSION, ?array $database = null, ?array $scheduler = null, ?array $jobQueue = null, bool $plugins = true, array $pluginsWaiting = [0, 0]): array
    {
        return [
            'etag' => '"ra1394014c9cdfed7f0731d82caccf2a1"',
            'version' => $version,
            'database' => $database ?? self::database(),
            'scheduler' => $scheduler ?? ['lastRunStartedAt' => gmdate('Y-m-d\TH:i:s\Z', time() - 60), 'stopped' => false, 'failedRunCount' => 0],
            'jobQueue' => $jobQueue ?? ['waitingCount' => 0, 'failedCount' => 0, 'oldestWaitingSince' => null, 'stuck' => false],
            ...($plugins ? ['plugins' => ['waitingCount' => $pluginsWaiting[0], 'settingsWaitingCount' => $pluginsWaiting[1]]] : []),
        ];
    }

    /**
     * The database's part of the status, up to date with every deferred step run.
     *
     * @return array<string, mixed>
     */
    private static function database(): array
    {
        return [
            'upToDate' => true, 'appliedCount' => 12, 'waitingCount' => 0, 'waiting' => [], 'lastUpgrade' => 7,
            'stepsRunning' => [], 'stepsFailed' => [], 'stepsWaiting' => [], 'freeDiskBytes' => 21474836480, 'diskMarginBytes' => 1073741824,
        ];
    }

    /**
     * A migration as listMigrations answers it.
     *
     * @param  string  $name  Its name.
     * @param  string  $state  applied or waiting.
     * @param  ?int  $upgrade  The upgrade that applied it.
     * @param  bool  $inCode  Whether the code holds its file.
     * @param  ?string  $stepsState  How its steps stand; null for none.
     * @param  list<array<string, mixed>>  $steps  Its steps.
     * @param  ?string  $appliedAt  When it applied; null where that is not recorded.
     * @return array<string, mixed>
     */
    private static function migration(string $name, string $state = 'applied', ?int $upgrade = 5, bool $inCode = true, ?string $stepsState = null, array $steps = [], ?string $appliedAt = null): array
    {
        return ['etag' => '"rac69690cc04baf4db1781e7a7138eb73"', 'name' => $name, 'state' => $state, 'upgrade' => $upgrade, 'inCode' => $inCode, 'appliedAt' => $appliedAt, 'stepsState' => $stepsState, 'steps' => $steps];
    }

    /**
     * A deferred step, or the cleanup, as listMigrations answers it.
     *
     * @param  ?int  $position  Its place; null for the cleanup.
     * @param  string  $state  Where it stands.
     * @param  ?string  $error  Its last error.
     * @return array<string, mixed>
     */
    private static function step(?int $position, string $state, ?string $error = null): array
    {
        $started = $state === 'waiting' ? null : gmdate('Y-m-d\TH:i:s\Z', time() - 600);

        return [
            'type' => $position === null ? 'cleanup' : 'step',
            'position' => $position,
            'description' => $position === null ? 'Drop the old column.' : 'Copy the names, part '.$position.'.',
            'state' => $state,
            'attempts' => $state === 'waiting' ? 0 : 1,
            'startedAt' => $started,
            'endedAt' => in_array($state, ['succeeded', 'failed', 'interrupted'], true) ? gmdate('Y-m-d\TH:i:s\Z', time() - 300) : null,
            'error' => $error,
        ];
    }

    /**
     * The search engine as readSearchState answers it, with one group.
     *
     * @param  bool  $setUp  Whether it is set up.
     * @param  bool  $working  Whether it answers.
     * @param  bool  $rebuilding  Whether it is being brought up to date.
     * @param  int  $records  The group's records.
     * @param  ?int  $documents  The group's documents; null where the engine could not say.
     * @return array<string, mixed>
     */
    private static function search(bool $setUp, bool $working, bool $rebuilding, int $records, ?int $documents): array
    {
        return ['etag' => '"rf5b8410e9f52d4fa2ba9b1b54c012042"', 'setUp' => $setUp, 'working' => $working, 'rebuilding' => $rebuilding, 'groups' => [['group' => 'people', 'records' => $records, 'documents' => $documents], ['group' => 'clients', 'records' => 2, 'documents' => $documents === null ? null : 2]]];
    }

    /**
     * The backups as readBackupStatus answers them.
     *
     * @param  bool  $good  Whether there is a good backup.
     * @param  bool  $stale  Whether it is stale.
     * @param  string  $restore  How the last restore test ended.
     * @return array<string, mixed>
     */
    private static function backups(bool $good, bool $stale, string $restore): array
    {
        $made = ['finishedAt' => gmdate('Y-m-d\TH:i:s\Z', time() - 7200), 'sizeBytes' => 1234567, 'destination' => 'folderBackup', 'location' => 'backups/sample.dump.enc'];

        return ['etag' => '"r8100d74d6b6a1df716d7488db18a7549"', 'lastGoodBackup' => $good ? $made : null, 'lastRestoreTest' => ['finishedAt' => gmdate('Y-m-d\TH:i:s\Z', time() - 3600), 'outcome' => $restore], 'stale' => $stale, 'lastWholeStoredFiles' => $good ? $made : null];
    }

    /**
     * The scheduled job scheduleJob answers.
     *
     * @return array<string, mixed>
     */
    private static function scheduled(): array
    {
        return [
            'id' => 'Schedule',
            'etag' => '"rc1505b505ee2cf99ed230469fd160ccc"',
            'job' => 'database.deferredSteps',
            'builtIn' => false,
            'schedule' => 'once',
            'runAt' => gmdate('Y-m-d\TH:i:s\Z', time()),
            'parameters' => ['migration' => self::FAILED],
            'scheduledByPersonId' => self::PERSON_ID,
            'lastRunAt' => null,
            'lastSuccessAt' => null,
        ];
    }

    /**
     * The words of some markup, its tags removed and its spaces run together.
     *
     * @param  string  $html  The markup.
     */
    private static function text(string $html): string
    {
        return trim((string) preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($html), ENT_QUOTES)));
    }
}
