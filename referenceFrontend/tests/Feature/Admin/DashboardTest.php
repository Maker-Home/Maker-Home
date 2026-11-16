<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\PermissionKey;
use App\Services\Admin\AdminDashboard;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Admin\ContractAnswers;
use Tests\Support\PluginAnswers;

/**
 * The admin home's cards (docs/design.md QUE-1, OPS-4, OPS-12, OPS-36, INT-15, SEC-28, MIG-3): what is
 * waiting for the person, and what needs attention, each card drawn only for a person the API says may
 * read it and fed by one operation, with what it says when there is nothing. The queues themselves,
 * their pages and the organization's details are HomeTest's.
 */
final class DashboardTest extends AdminTestCase
{
    /** The operations of the cards a system admin is shown, by method and path. */
    private const array SYSTEM_CARDS = [
        'GET /api/v1/health',
        'GET /api/v1/backups/status',
        'GET /api/v1/plugins',
        'GET /api/v1/jobQueueItems',
        'GET /api/v1/rateLimitHits',
        'GET /api/v1/integrationKeys',
        'GET /api/v1/importRuns',
    ];

    /** Every permission a card of the home is drawn for. */
    private const array EVERY_CARD = [
        PermissionKey::MembersPersonList,
        PermissionKey::MembersMembershipView,
        PermissionKey::SystemBackupView,
        PermissionKey::SystemPluginView,
        PermissionKey::SystemJobView,
        PermissionKey::SystemRateLimitView,
        PermissionKey::SystemIntegrationKeyView,
        PermissionKey::SystemImportView,
    ];

    public function test_a_person_whose_roles_give_no_card_sees_only_what_waits_for_them_and_nothing_else_is_asked(): void
    {
        $this->holding();
        $this->api->answer('GET', '/api/v1/queues', 200, self::page([['key' => 'systemFaults', 'count' => 2, 'oldestSince' => null]]));

        $response = $this->get('/admin')->assertOk();

        $response->assertSee('data-testid="waitingForYou"', false)->assertSee('Waiting for you');
        foreach (['findPerson', 'serverAndBackups', 'pluginFaults', 'failedJobs', 'overLimits', 'quietKeys', 'lastImport', 'membershipsByStanding'] as $card) {
            $response->assertDontSee('data-testid="'.$card.'"', false);
        }
        foreach (self::SYSTEM_CARDS as $call) {
            [$method, $path] = explode(' ', $call);
            $this->assertSame([], $this->api->callsTo($method, $path), $call.' is asked only for a person who may read it.');
        }
        self::assertNothingInline($response);
    }

    public function test_each_queue_is_a_tile_with_its_count_and_one_with_items_waiting_is_marked(): void
    {
        $this->holding();
        $this->api->answer('GET', '/api/v1/queues', 200, self::page([
            ['key' => 'systemFaults', 'count' => 18, 'oldestSince' => null],
            ['key' => 'unreachable', 'count' => 0, 'oldestSince' => null],
        ]));

        $html = (string) $this->get('/admin')->assertOk()->getContent();

        $this->assertMatchesRegularExpression('/data-testid="queue-systemFaults"\s*>\s*<a class="mh-tile mh-tile--attention" href="http:\/\/localhost\/admin\/queues\/systemFaults">\s*<span class="mh-tile__label">System faults<\/span>\s*<span class="mh-tile__figure" data-testid="count">18<\/span>/', $html);
        $this->assertMatchesRegularExpression('/data-testid="queue-unreachable"\s*>\s*<a class="mh-tile" href="http:\/\/localhost\/admin\/queues\/unreachable">/', $html);
    }

    public function test_an_employee_finds_a_person_from_the_home_by_the_people_list(): void
    {
        $this->holding(PermissionKey::MembersPersonList);
        $this->api->answer('GET', '/api/v1/queues', 200, self::page([]));

        $response = $this->get('/admin')->assertOk();

        $response->assertSee('data-testid="findPerson"', false);
        $response->assertSee('<form method="get" action="http://localhost/admin/people"', false);
        $response->assertSee('name="search"', false);
        $response->assertDontSee('data-testid="membershipsByStanding"', false);
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/people'), 'Finding a person asks nothing until the search is sent.');
    }

    public function test_the_memberships_card_leads_to_the_list_of_people_by_standing_and_counts_nothing(): void
    {
        $this->holding(PermissionKey::MembersPersonList, PermissionKey::MembersMembershipView);
        $this->api->answer('GET', '/api/v1/queues', 200, self::page([]));

        $response = $this->get('/admin')->assertOk();

        $response->assertSee('data-testid="membershipsByStanding"', false);
        $response->assertSeeInOrder(['Pending', 'In grace', 'Lapsed']);
        foreach (['pending', 'grace', 'lapsed'] as $standing) {
            $response->assertSee('href="http://localhost/admin/people?standing='.$standing.'"', false);
        }
        $response->assertDontSee('admin/memberships', false);
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/memberships'), 'No figure is shown, so no list is read.');
    }

    public function test_a_system_admin_with_nothing_wrong_reads_that_each_part_is_fine(): void
    {
        $this->holding(...self::EVERY_CARD);
        $this->api->answer('GET', '/api/v1/queues', 200, self::page([]));
        $this->api->answer('GET', '/api/v1/health', 200, ['status' => 'ok']);
        $this->api->answer('GET', '/api/v1/backups/status', 200, [
            'lastGoodBackup' => ['finishedAt' => self::at('-2 hours'), 'sizeBytes' => 1234567, 'destination' => 'folderBackup', 'location' => 'backups/sample.dump.enc'],
            'lastWholeStoredFiles' => ['finishedAt' => self::at('-2 hours'), 'sizeBytes' => 2345, 'destination' => 'folderBackup', 'location' => 'backups/sample.files.enc'],
            'lastRestoreTest' => ['finishedAt' => self::at('-1 hour'), 'outcome' => 'succeeded'],
            'stale' => false,
        ]);
        $this->api->answer('GET', '/api/v1/plugins', 200, self::page([self::plugin('PluginFine000000000001', 'Sample mail')]));
        foreach (['/api/v1/jobQueueItems', '/api/v1/rateLimitHits', '/api/v1/integrationKeys', '/api/v1/importRuns'] as $list) {
            $this->api->answer('GET', $list, 200, self::page([]));
        }

        $response = $this->get('/admin')->assertOk();

        $response->assertSeeInOrder(['Waiting for you', 'Find a person', 'The server and its backups', 'Plugins', 'Failed jobs', 'Over a limit now', 'Keys gone quiet', 'The last import', 'Memberships']);
        $response->assertSee('The server answers.')->assertSee('The backup is up to date.');
        $response->assertSee(self::shown('-2 hours'))->assertSee(self::shown('-1 hour'))->assertSee('It held.');
        $response->assertSee('No plugin has a recent fault.')->assertDontSee('Sample mail');
        $response->assertSee('No job has failed.');
        $response->assertSee('Nobody is over a limit now.');
        $response->assertSee('Every key that should call is calling.');
        $response->assertSee('No import has run.');
        $response->assertSee('href="http://localhost/admin/backups"', false);
        self::assertNothingInline($response);
    }

    public function test_a_failing_server_a_stale_backup_and_a_failed_restore_are_each_said(): void
    {
        $this->holding(PermissionKey::SystemBackupView);
        $this->api->answer('GET', '/api/v1/queues', 200, self::page([]));
        $this->api->answer('GET', '/api/v1/health', 200, ['status' => 'failing']);
        $this->api->answer('GET', '/api/v1/backups/status', 200, [
            'lastGoodBackup' => null,
            'lastWholeStoredFiles' => null,
            'lastRestoreTest' => ['finishedAt' => self::at('-3 hours'), 'outcome' => 'failed'],
            'stale' => true,
        ]);

        $response = $this->get('/admin')->assertOk();

        $response->assertSee('The server answers that it is failing.');
        $response->assertSee('There is no good backup, or the last one is older than the setting allows.');
        $response->assertSee('There has been no good backup.');
        $response->assertSee('It failed.')->assertDontSee('It held.');
    }

    public function test_the_plugins_card_lists_only_the_plugins_with_recent_faults_or_in_use_and_not_fitting(): void
    {
        $this->holding(PermissionKey::SystemPluginView);
        $this->api->answer('GET', '/api/v1/queues', 200, self::page([]));
        $this->api->answer('GET', '/api/v1/plugins', 200, self::page([
            self::plugin('PluginFaults0000000001', 'Faulty mail', ['recentFaultCount' => 3]),
            self::plugin('PluginFine000000000001', 'Quiet storage'),
            self::plugin('PluginUnfit00000000001', 'Unfit payments', ['fits' => false, 'unfitReason' => 'It needs a newer version.']),
            self::plugin('PluginOffUnfit00000001', 'Unfit and off', ['fits' => false, 'state' => 'off']),
        ]));

        $response = $this->get('/admin')->assertOk();

        $response->assertSeeInOrder(['Faulty mail', '3 recent faults', 'Unfit payments', 'Not used']);
        $response->assertSee('href="http://localhost/admin/plugins/PluginFaults0000000001"', false);
        $response->assertDontSee('Quiet storage')->assertDontSee('Unfit and off');
        $this->assertSame(['limit' => '200'], $this->api->callsTo('GET', '/api/v1/plugins')[0]['query']);
    }

    public function test_where_the_plugins_run_past_one_page_the_card_says_it_looked_at_the_first_only(): void
    {
        $this->holding(PermissionKey::SystemPluginView);
        $this->api->answer('GET', '/api/v1/queues', 200, self::page([]));
        $this->api->answer('GET', '/api/v1/plugins', 200, self::page([self::plugin('PluginFine000000000001', 'Quiet storage')], 'theNextCursor'));

        $this->get('/admin')->assertOk()->assertSee('None of the first plugins listed has a recent fault.')->assertDontSee('No plugin has a recent fault.');
    }

    public function test_the_failed_jobs_card_shows_the_first_five_failed_and_leads_to_them_all(): void
    {
        $this->holding(PermissionKey::SystemJobView);
        $this->api->answer('GET', '/api/v1/queues', 200, self::page([]));
        $this->api->answer('GET', '/api/v1/jobQueueItems', 200, self::page([self::failedJob()], 'theNextCursor'));

        $response = $this->get('/admin')->assertOk();

        $response->assertSee('data-testid="failedJob"', false)->assertSee('hook.deliver')->assertSee('Tried 3 times');
        $response->assertSee('href="http://localhost/admin/jobs/queue?state=failed"', false);
        $this->assertSame(['state' => 'failed', 'limit' => (string) AdminDashboard::FIRST], $this->api->callsTo('GET', '/api/v1/jobQueueItems')[0]['query']);
    }

    public function test_the_card_of_who_is_over_a_limit_names_each_and_when_it_may_call_again(): void
    {
        $this->holding(PermissionKey::SystemRateLimitView);
        $this->api->answer('GET', '/api/v1/queues', 200, self::page([]));
        $this->api->answer('GET', '/api/v1/rateLimitHits', 200, self::page([ContractAnswers::rateLimitHit('publicReading', '203.0.113.9')]));

        $response = $this->get('/admin')->assertOk();

        $response->assertSee('203.0.113.9')->assertSee('counted by address')->assertSee('it may call again in 42 seconds');
        $response->assertSee('href="http://localhost/admin/limits"', false);
        $this->assertSame(['limit' => (string) AdminDashboard::FIRST], $this->api->callsTo('GET', '/api/v1/rateLimitHits')[0]['query']);
    }

    public function test_the_card_of_keys_gone_quiet_asks_for_the_quiet_ones_and_leads_to_each(): void
    {
        $this->holding(PermissionKey::SystemIntegrationKeyView);
        $this->api->answer('GET', '/api/v1/queues', 200, self::page([]));
        $this->api->answer('GET', '/api/v1/integrationKeys', 200, self::page([ContractAnswers::integrationKey('doorReader', 'Door reader', quiet: true)]));

        $response = $this->get('/admin')->assertOk();

        $response->assertSee('Door reader')->assertSee('It has never called.');
        $response->assertSee('href="http://localhost/admin/keys/'.ContractAnswers::id('doorReader').'"', false);
        $response->assertSee('href="http://localhost/admin/keys?quiet=yes"', false);
        $this->assertSame(['quiet' => 'true', 'limit' => (string) AdminDashboard::FIRST], $this->api->callsTo('GET', '/api/v1/integrationKeys')[0]['query']);
    }

    public function test_the_last_import_card_shows_its_state_when_it_ended_and_what_it_could_not_place(): void
    {
        $this->holding(PermissionKey::SystemImportView);
        $this->api->answer('GET', '/api/v1/queues', 200, self::page([]));
        $this->api->answer('GET', '/api/v1/importRuns', 200, self::page([self::importRun()], 'theNextCursor'));

        $response = $this->get('/admin')->assertOk();

        $response->assertSee('Finished')->assertSee(self::shown('-55 minutes'));
        $response->assertSeeInOrder(['Records it could not place', '2']);
        $response->assertSee('href="http://localhost/admin/plugins/SourceSourceSource0001/runs/RunRunRunRunRunRunRun1"', false);
        $response->assertDontSee('data-testid="importWaiting"', false);
        $this->assertSame(['limit' => '1'], $this->api->callsTo('GET', '/api/v1/importRuns')[0]['query']);
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/plugins/SourceSourceSource0001'), 'A person who may not place records is not asked about them.');
    }

    public function test_where_the_last_run_left_records_waiting_the_home_says_so_in_one_line_to_a_person_who_may_place_them(): void
    {
        $this->holding(PermissionKey::SystemImportView, PermissionKey::SystemImportRun);
        $this->api->always('GET', '/api/v1/queues', 200, self::page([]));
        $this->api->always('GET', '/api/v1/importRuns', 200, self::page([self::importRun()]));
        $this->api->answer('GET', '/api/v1/plugins/SourceSourceSource0001', 200, self::importSource(2));
        $this->api->answer('GET', '/api/v1/plugins/SourceSourceSource0001', 200, self::importSource(0));

        $waiting = $this->get('/admin')->assertOk();
        $none = $this->get('/admin')->assertOk();

        $waiting->assertSeeInOrder(['data-testid="importWaiting"', '2 records from Sample source wait for a person to place.', 'href="http://localhost/admin/plugins/SourceSourceSource0001"', 'Place them'], false);
        $none->assertDontSee('data-testid="importWaiting"', false);
    }

    public function test_a_card_the_api_refuses_shows_the_refusal_in_its_words_and_the_page_still_stands(): void
    {
        $this->holding(PermissionKey::SystemJobView, PermissionKey::SystemRateLimitView);
        $this->api->answer('GET', '/api/v1/queues', 200, self::page([['key' => 'systemFaults', 'count' => 1, 'oldestSince' => null]]));
        $this->api->answer('GET', '/api/v1/jobQueueItems', 429, self::refusal('overLimit', 'Too many calls just now. Wait a minute.'));
        $this->api->answer('GET', '/api/v1/rateLimitHits', 200, self::page([]));

        $response = $this->get('/admin')->assertOk();

        $response->assertSee('data-testid="failedJobs"', false)->assertSee('Too many calls just now. Wait a minute.')->assertDontSee('No job has failed.');
        $response->assertSee('Nobody is over a limit now.')->assertSee('System faults');
        $response->assertDontSee('A developer message');
    }

    public function test_a_card_the_api_refuses_for_want_of_a_permission_is_left_out(): void
    {
        $this->holding(PermissionKey::SystemImportView, PermissionKey::SystemBackupView);
        $this->api->answer('GET', '/api/v1/queues', 200, self::page([]));
        $this->api->answer('GET', '/api/v1/importRuns', 403, self::refusal('permissionMissing', 'You may not do that.'));
        $this->api->answer('GET', '/api/v1/backups/status', 403, self::refusal('permissionMissing', 'You may not do that.'));

        $response = $this->get('/admin')->assertOk();

        $response->assertDontSee('data-testid="lastImport"', false)->assertDontSee('data-testid="serverAndBackups"', false)->assertDontSee('You may not do that.');
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/health'), 'The health is asked only where the backups card is drawn.');
    }

    public function test_the_home_with_every_card_is_not_stored(): void
    {
        $this->holding(...self::EVERY_CARD);
        $this->api->answer('GET', '/api/v1/queues', 200, self::page([]));
        $this->api->answer('GET', '/api/v1/health', 200, ['status' => 'ok']);
        $this->api->answer('GET', '/api/v1/backups/status', 200, ['lastGoodBackup' => null, 'lastWholeStoredFiles' => null, 'lastRestoreTest' => null, 'stale' => true]);
        foreach (['/api/v1/plugins', '/api/v1/jobQueueItems', '/api/v1/rateLimitHits', '/api/v1/integrationKeys', '/api/v1/importRuns'] as $list) {
            $this->api->answer('GET', $list, 200, self::page([]));
        }

        $response = $this->get('/admin')->assertOk();

        $response->assertHeader('Cache-Control', 'no-store, private');
        self::assertEveryCardIsLabelled($response);
    }

    /**
     * Each card on the page is a section named by its own title, and no two titles share an id.
     *
     * @param  TestResponse<Response>  $response  The page.
     */
    private static function assertEveryCardIsLabelled(TestResponse $response): void
    {
        $html = (string) $response->getContent();
        preg_match_all('/<section class="card mh-card[^"]*" aria-labelledby="([^"]+)"/', $html, $labels);
        self::assertCount(9, $labels[1], 'Every card but the organization\'s details, which is HomeTest\'s, is drawn for a person who may read every part.');
        self::assertSame($labels[1], array_values(array_unique($labels[1])));
        foreach ($labels[1] as $id) {
            self::assertSame(1, substr_count($html, 'id="'.$id.'"'), $id.' names one title.');
        }
    }

    /**
     * A plugin as listPlugins answers it.
     *
     * @param  string  $id  Its id.
     * @param  string  $name  Its name.
     * @param  array<string, mixed>  $fields  Fields to put in place of the defaults.
     * @return array<string, mixed>
     */
    private static function plugin(string $id, string $name, array $fields = []): array
    {
        return PluginAnswers::withSettings([
            'id' => $id,
            'name' => $name,
            'capability' => 'messageTransportInterface',
            'interfaceVersion' => '1.2',
            'state' => 'inUse',
            'fits' => true,
            'unfitReason' => null,
            'noDevelopmentMode' => false, 'devMode' => false, 'allowedOnThisMachine' => false,
            'abilities' => [],
            'settings' => [],
            'leastAuthority' => null,
            'incomingWebhookAddress' => null,
            'listensTo' => [],
            'recentFaultCount' => 0,
            ...$fields,
        ]);
    }

    /**
     * A failed item of the job queue as listJobQueueItems answers it.
     *
     * @return array<string, mixed>
     */
    private static function failedJob(): array
    {
        return [
            'id' => 'JobJobJobJobJobJobJob1',
            'type' => 'hook.deliver',
            'state' => 'failed',
            'attempts' => 3,
            'nextAttemptAt' => null,
            'lastError' => 'The address answered 500.',
            'requestId' => 'Request0000000000000001',
            'createdAt' => self::at('-1 hour'),
        ];
    }

    /**
     * The import source of the last run as readPlugin answers it to a person who may see its runs and not
     * its settings.
     *
     * @param  int  $waiting  How many records its last run left waiting for a person.
     * @return array<string, mixed>
     */
    private static function importSource(int $waiting): array
    {
        return PluginAnswers::without('SourceSourceSource0001', 'Sample source', 'importSourceInterface', [
            PluginAnswers::section('importRuns', ['pluginId' => 'SourceSourceSource0001', 'mayStartRuns' => true, 'mayPlaceRecords' => true, 'mayRefreshPeople' => false, 'waitingForAPerson' => $waiting]),
        ]);
    }

    /**
     * An import run that finished, as listImportRuns answers it.
     *
     * @return array<string, mixed>
     */
    private static function importRun(): array
    {
        return [
            'id' => 'RunRunRunRunRunRunRun1',
            'pluginId' => 'SourceSourceSource0001',
            'dryRun' => false,
            'personId' => null,
            'state' => 'finished',
            'startedByPersonId' => self::ME,
            'startedAt' => self::at('-1 hour'),
            'finishedAt' => self::at('-55 minutes'),
            'comparison' => [],
            'unplacedCount' => 2,
            'possibleDuplicateCount' => 0,
            'failure' => null,
            'madeCount' => 3,
            'changedCount' => 1,
            'unchangedCount' => 120,
            'refusedCount' => 0,
            'settledCount' => 0,
        ];
    }
}
