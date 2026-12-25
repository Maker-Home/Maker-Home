<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\Reports\RemoveReportSchedule;
use App\Http\Controllers\Admin\Reports\ShowReport;
use App\Http\Middleware\RespondToModal;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\Reauthentications;
use App\Support\Admin\AdminMenu;
use App\Support\Admin\AdminMenuEntry;
use App\Support\Admin\AdminMenuGroup;
use App\Support\Kit\NoPermission;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\InPlace;

/**
 * The admin's Reports screens: the catalogue under the area of each report's permission, a report's page drawn from
 * what the report says of itself, running, exporting through the dialog that confirms it is you for personal data,
 * saving, updating and deleting a view, and the schedules listed, made and deleted, with which operations each page
 * calls when it opens (REP-1 to REP-9, ADM-1).
 */
final class ReportsScreensTest extends AdminScreenTestCase
{
    /** The version tag a form sends back, as the record's read answers it. */
    private const string TAG = '"r0000000000000000000000000000a5a5"';

    private const array RUN = ['reports.report.view', 'reports.reportRun.create', 'reports.reportRun.view'];

    private const array SCHEDULES = ['reports.reportSchedule.create', 'reports.reportSchedule.delete', 'reports.reportSchedule.view'];

    private const string PERSONAL = 'reports.reportRun.exportPersonalData';

    /** The header the modal's script sends. */
    private const array FROM_MODAL = [RespondToModal::HEADER => '1'];

    /**
     * A report of one day that holds personal data, as the API answers it.
     *
     * @param  array<string, mixed>  $fields  Fields to put in place of the defaults.
     * @return array<string, mixed>
     */
    private static function peopleReport(array $fields = []): array
    {
        return ['etag' => '"r2eb1f774174c161dfd4748a396d1822f"', ...[
            'key' => 'peopleList',
            'name' => 'People',
            'description' => 'Everyone on record, with their standing.',
            'numbers' => [['name' => 'Status', 'definition' => 'Worked out from the payments on record at the end of the day.']],
            'parameters' => [['name' => 'status', 'description' => 'Only the people who stood so.', 'choices' => ['goodStanding', 'lapsed'], 'required' => false, 'filters' => 'account', 'requiredPermissions' => ['members.membership.view', 'members.freeMonthGrant.view']]],
            'sorts' => [],
            'columns' => [
                ['key' => 'name', 'etag' => '"r8248515f13c3096e03dbb46f470057ef"', 'title' => 'Name', 'type' => 'text', 'visibility' => null, 'totaled' => false],
                ['key' => 'status', 'etag' => '"r3bc7796ab4fa7ccf95f61792e9ec991a"', 'title' => 'Status', 'type' => 'text', 'visibility' => 'account', 'totaled' => false],
            ],
            'period' => 'day',
            'comparesPeriods' => false,
            'permission' => 'members.personList.view',
            'holdsPersonalData' => true,
            'downloadable' => false,
            'heavy' => false,
            'rowClass' => null,
            'pastDayClass' => 'account',
        ], ...$fields];
    }

    /**
     * A report of a period that compares periods and holds no personal data.
     *
     * @param  array<string, mixed>  $fields  Fields to put in place of the defaults.
     * @return array<string, mixed>
     */
    private static function incomeReport(array $fields = []): array
    {
        return ['etag' => '"r2437d72e9cf9d849c1c65b48f54e864f"', ...[
            'key' => 'incomeByType',
            'etag' => '"rcac715d86b1553fe2d3e7850b86a938f"',
            'name' => 'Income by type',
            'description' => 'What was received in each month, by type.',
            'numbers' => [],
            'parameters' => [],
            'sorts' => [],
            'columns' => [
                ['key' => 'account', 'etag' => '"r2442243c6fb1944e8aad2017f9a936b5"', 'title' => 'Account', 'type' => 'text', 'visibility' => null, 'totaled' => false],
                ['key' => 'payments', 'etag' => '"r134673f2db006d48ce6a55b27222b903"', 'title' => 'Payments', 'type' => 'integer', 'visibility' => null, 'totaled' => true],
                ['key' => 'received', 'etag' => '"rb5399ba63b5627b90c5ae1b1853bb780"', 'title' => 'Received', 'type' => 'money', 'visibility' => null, 'totaled' => true],
            ],
            'period' => 'period',
            'comparesPeriods' => true,
            'permission' => 'money.payment.view',
            'holdsPersonalData' => false,
            'downloadable' => false,
            'heavy' => false,
            'rowClass' => null,
            'pastDayClass' => null,
        ], ...$fields];
    }

    /**
     * A day, as the API writes one, some days before the tests' moment.
     *
     * @param  int  $daysBefore  How many days before.
     */
    private static function day(int $daysBefore = 0): string
    {
        return new \DateTimeImmutable(A::MOMENT)->modify(sprintf('%+d days', -$daysBefore))->format('Y-m-d');
    }

    /**
     * A run of the income report, done, with two rows, its totals and the period before's.
     *
     * @param  string  $word  The word its id is made from.
     * @param  array<string, mixed>  $fields  Fields to put in place of the defaults.
     * @return array<string, mixed>
     */
    private static function incomeRun(string $word, array $fields = []): array
    {
        return ['etag' => '"rab4bead514050bff812c0681d5871d42"', ...[
            'id' => A::id($word),
            'reportKey' => 'incomeByType',
            'state' => 'done',
            'from' => self::day(30),
            'to' => self::day(1),
            'comparePrevious' => true,
            'groupBy' => null,
            'parameters' => new \stdClass,
            'sort' => null,
            'createdAt' => A::MOMENT,
            'finishedAt' => A::MOMENT,
            'result' => [
                'columns' => self::incomeReport()['columns'],
                'rows' => [
                    ['personId' => null, 'cells' => [['column' => 'account', 'value' => 'Membership', 'currency' => null], ['column' => 'payments', 'value' => 1200, 'currency' => null], ['column' => 'received', 'value' => 450000, 'currency' => 'USD']], 'groupCount' => null],
                    ['personId' => null, 'cells' => [['column' => 'account', 'value' => 'Classes', 'currency' => null], ['column' => 'payments', 'value' => 3, 'currency' => null], ['column' => 'received', 'value' => null, 'currency' => null]], 'groupCount' => null],
                ],
                'rowCount' => 2,
                'totals' => [['column' => 'payments', 'value' => 1203, 'currency' => null], ['column' => 'received', 'value' => 450000, 'currency' => 'USD']],
                'previousTotals' => [['column' => 'payments', 'value' => 900, 'currency' => null], ['column' => 'received', 'value' => 310050, 'currency' => 'USD']],
                'truncated' => false,
            ],
        ], ...$fields];
    }

    /**
     * A run of the people report, done, with one row.
     *
     * @param  string  $word  The word its id is made from.
     * @param  array<string, mixed>  $fields  Fields to put in place of the defaults.
     * @return array<string, mixed>
     */
    private static function peopleRun(string $word, array $fields = []): array
    {
        return ['etag' => '"r2867fb799f0f748b13844b1cf0d206f1"', ...[
            'id' => A::id($word),
            'reportKey' => 'peopleList',
            'state' => 'done',
            'from' => self::day(),
            'to' => self::day(),
            'comparePrevious' => false,
            'groupBy' => null,
            'parameters' => ['status' => 'lapsed'],
            'sort' => null,
            'createdAt' => A::MOMENT,
            'finishedAt' => A::MOMENT,
            'result' => [
                'columns' => self::peopleReport()['columns'],
                'rows' => [['personId' => A::id('rowPerson'), 'cells' => [['column' => 'name', 'value' => 'Sample Maker', 'currency' => null], ['column' => 'status', 'value' => null, 'currency' => null]], 'groupCount' => null]],
                'rowCount' => 1,
                'totals' => [],
                'previousTotals' => null,
                'truncated' => false,
            ],
        ], ...$fields];
    }

    /**
     * A saved view of the people report.
     *
     * @param  string  $word  The word its id is made from.
     * @param  string  $reportKey  The report it is a view of.
     * @param  bool  $theirs  Whether the caller may change and remove it, as the server answers it.
     * @return array<string, mixed>
     */
    private static function savedView(string $word, string $reportKey = 'peopleList', bool $theirs = true): array
    {
        return ['id' => A::id($word), 'etag' => '"r900766c51cb523fde37141b1870b4c8f"', 'reportKey' => $reportKey, 'name' => 'Lapsed by standing', 'groupBy' => 'status', 'parameters' => ['status' => 'lapsed'], 'sort' => null, 'shared' => true, 'madeBy' => null, 'yours' => ['mayChange' => $theirs, 'mayRemove' => $theirs], 'createdAt' => A::MOMENT, 'updatedAt' => A::MOMENT];
    }

    /**
     * A schedule as the API answers it.
     *
     * @param  string  $word  The word its id is made from.
     * @param  array<string, mixed>  $fields  Fields to put in place of the defaults.
     * @return array<string, mixed>
     */
    private static function schedule(string $word, array $fields = []): array
    {
        return ['etag' => '"rb88039180c8bf16c2daea5c8cf62847f"', ...['id' => A::id($word), 'reportKey' => 'incomeByType', 'savedViewId' => null, 'sort' => null, 'frequency' => 'monthly', 'roleId' => A::id('treasurer'), 'destination' => null, 'madeBy' => null, 'createdAt' => A::MOMENT, 'outlivedMaker' => false], ...$fields];
    }

    /**
     * The operations called, by method and path, beside the read of who is calling and of the organization.
     *
     * @return list<string>
     */
    private function called(): array
    {
        return array_values(array_map(static fn (array $call): string => $call['method'].' '.$call['path'], array_filter($this->api->callsBesideTheOrganization(), static fn (array $call): bool => ! in_array($call['path'], ['/api/v1/tokens/current', '/api/v1/people/'.A::id('signedIn')], true))));
    }

    public function test_the_catalogue_lists_each_report_under_its_area_and_reports_stands_by_its_label_in_reports(): void
    {
        $this->signInHolding([...self::RUN, ...self::SCHEDULES, 'system.auditEntry.view']);
        $this->api->respond('GET', '/api/v1/reports', 200, ['items' => [self::incomeReport(), self::peopleReport()], 'nextCursor' => null, 'previousCursor' => null]);

        $page = $this->get('/admin/reports');

        self::assertAdminPage($page);
        $this->assertSame(['GET /api/v1/reports'], $this->called());
        self::assertMenuOffers($page, 'Reports');
        $entries = array_values(array_filter($this->app->make(AdminMenu::class)->entries(), static fn (AdminMenuEntry $entry): bool => $entry->shownIn() === AdminMenuGroup::ReportsAndRecords));
        $this->assertSame('admin.reports.index', $entries[1]->routeName, 'Reports stands after the audit trail, by its label.');
        $this->assertTrue($entries[1]->holdsRoute('admin.reports.schedules.index') && $entries[1]->holdsRoute('admin.reports.run'));
        $page->assertSeeInOrder(['<h2 class="card-title" id="reportsArea0">Members</h2>', '>People</a>', '<h2 class="card-title" id="reportsArea1">Money</h2>', '>Income by type</a>'], false);
        $page->assertSee('href="http://localhost/admin/reports/incomeByType"', false)->assertSee('What was received in each month, by type.');
        $page->assertSee('data-testid="schedulesLink"', false);
        $page->assertDontSee('members.personList.view')->assertDontSee('money.payment.view');
    }

    public function test_the_catalogue_is_read_to_its_last_page(): void
    {
        $this->signInHolding(self::RUN);
        $this->api->respond('GET', '/api/v1/reports', 200, ['items' => [self::incomeReport()], 'nextCursor' => 'pageTwo', 'previousCursor' => null]);
        $this->api->respond('GET', '/api/v1/reports', 200, ['items' => [self::peopleReport()], 'nextCursor' => null, 'previousCursor' => 'pageOne']);

        $page = $this->get('/admin/reports');

        $page->assertOk()->assertSee('>Income by type</a>', false)->assertSee('>People</a>', false);
        $this->assertSame([['limit' => '200'], ['cursor' => 'pageTwo', 'limit' => '200']], array_column($this->api->callsTo('GET', '/api/v1/reports'), 'query'));
    }

    public function test_the_menu_offers_reports_only_to_a_person_who_may_run_them_and_schedules_only_to_who_manages_them(): void
    {
        $this->signInHolding([...self::RUN]);
        $this->api->respond('GET', '/api/v1/reports', 200, ['items' => [], 'nextCursor' => null, 'previousCursor' => null]);

        $page = $this->get('/admin/reports');

        self::assertAdminPage($page);
        self::assertControlDisabled($page, 'schedulesLink');
        $page->assertSee('data-testid="noReports"', false)->assertDontSee('href="http://localhost/admin/report-schedules"', false);
        $this->assertControlsDisabledNotLeftOut('/admin/reports', [PermissionKey::ReportsReportView, PermissionKey::ReportsReportRunCreate, PermissionKey::ReportsReportRunView], function (): void {
            $this->api->respond('GET', '/api/v1/reports', 200, ['items' => [], 'nextCursor' => null, 'previousCursor' => null]);
        });

        $this->api->forgetResponses();
        $this->app->forgetScopedInstances();
        $this->signInHolding(['system.setting.view']);
        $this->api->respond('GET', '/api/v1/taskLists', 200, A::list([]));
        self::assertMenuDisables($this->get('/admin')->assertOk(), 'Reports');
    }

    public function test_a_report_of_one_day_opens_with_its_form_its_definitions_and_the_ways_to_save_a_view(): void
    {
        $this->signInHolding([...self::RUN]);
        $this->api->respond('GET', '/api/v1/reports/peopleList', 200, self::peopleReport());
        $this->api->respond('GET', '/api/v1/savedViews', 200, A::list([self::savedView('mine')]));

        $page = $this->get('/admin/reports/peopleList');

        self::assertAdminPage($page);
        $this->assertSame(['GET /api/v1/reports/peopleList', 'GET /api/v1/savedViews'], $this->called());
        $this->assertSame(['reportKey' => 'peopleList', 'mine' => 'true', 'limit' => '200'], $this->api->callsTo('GET', '/api/v1/savedViews')[0]['query']);
        $html = (string) $page->getContent();
        $this->assertMatchesRegularExpression('/<input type="date" class="form-control" id="run-on" name="on"\s+value=""/', $html);
        $this->assertStringNotContainsString('name="from"', $html);
        $this->assertStringContainsString('<option value="goodStanding" >Good standing</option>', $html);
        $this->assertStringContainsString('<option value="status" >Status</option>', $html, 'A column that is not added up is a group.');
        $this->assertStringNotContainsString('comparePrevious', $html);
        $page->assertSee('Worked out from the payments on record at the end of the day.');
        $page->assertSee('href="http://localhost/admin/reports/peopleList/saved-views" data-mh-modal data-mh-page data-testid="savedViews"', false);
        $page->assertSee('href="http://localhost/admin/reports/peopleList/saved-views/new" data-mh-modal data-mh-page data-testid="saveView"', false);
        $page->assertDontSee('data-testid="updateView"', false)->assertDontSee('data-testid="exportForm"', false)->assertDontSee('data-testid="reportResult"', false);
    }

    public function test_a_report_of_a_period_asks_from_and_to_and_offers_the_comparison_and_saved_views_to_everyone_who_opens_it(): void
    {
        $this->signInHolding([...self::RUN]);
        $this->api->respond('GET', '/api/v1/reports/incomeByType', 200, self::incomeReport());

        $page = $this->get('/admin/reports/incomeByType');

        self::assertAdminPage($page);
        $this->assertSame(['GET /api/v1/reports/incomeByType', 'GET /api/v1/savedViews'], $this->called(), 'Every person who may open the report keeps views of it.');
        $page->assertSee('name="from"', false)->assertSee('name="to"', false)->assertDontSee('name="on"', false);
        $page->assertSee('name="comparePrevious" value="1"', false)->assertSee('Compare with the previous period');
        $page->assertSee('This report gives no definitions.')->assertSee('data-testid="saveView"', false);
    }

    public function test_a_report_of_the_present_says_in_place_of_the_days_that_it_takes_none(): void
    {
        $this->signInHolding([...self::RUN]);
        $this->api->respond('GET', '/api/v1/reports/incomeByType', 200, self::incomeReport(['period' => 'now', 'comparesPeriods' => false]));

        $page = $this->get('/admin/reports/incomeByType')->assertOk();

        $page->assertDontSee('name="on"', false)->assertDontSee('name="from"', false)->assertDontSee('name="to"', false);
        $page->assertSee('data-testid="reportReadsNow">Shows things as they stand when it is run. It takes no day.</p>', false);
    }

    public function test_running_sends_only_what_was_given_and_goes_to_the_runs_page(): void
    {
        $this->signInHolding([...self::RUN]);
        $this->api->respond('POST', '/api/v1/reports/incomeByType/runs', 202, self::incomeRun('run'));

        $sent = $this->post('/admin/reports/incomeByType/runs', ['on' => '', 'from' => self::day(30), 'to' => self::day(1), 'comparePrevious' => '1', 'groupBy' => '', 'parameters' => ['status' => '']]);

        $sent->assertRedirect('http://localhost/admin/reports/incomeByType/runs/'.A::id('run'));
        $this->assertSame(['from' => self::day(30), 'to' => self::day(1), 'comparePrevious' => true], $this->api->callsTo('POST', '/api/v1/reports/incomeByType/runs')[0]['body']);
    }

    public function test_a_run_asked_from_a_view_goes_to_its_page_under_the_view(): void
    {
        $this->signInHolding([...self::RUN]);
        $this->api->respond('POST', '/api/v1/reports/peopleList/runs', 202, self::peopleRun('run'));

        $sent = $this->post('/admin/reports/peopleList/runs', ['on' => self::day(3), 'groupBy' => 'status', 'parameters' => ['status' => 'lapsed'], 'savedViewId' => A::id('mine')]);

        $sent->assertRedirect('http://localhost/admin/reports/peopleList/saved-views/'.A::id('mine').'/runs/'.A::id('run'));
        $this->assertSame(['on' => self::day(3), 'groupBy' => 'status', 'parameters' => ['status' => 'lapsed']], $this->api->callsTo('POST', '/api/v1/reports/peopleList/runs')[0]['body']);
    }

    public function test_a_refused_run_goes_back_to_the_form_with_the_servers_words_on_its_field(): void
    {
        $this->signInHolding([...self::RUN]);
        $this->api->respond('POST', '/api/v1/reports/peopleList/runs', 400, A::refusal('invalidArgument', 'The day cannot be after today.', ['on' => 'Choose today or a day before.']));
        $this->api->respond('GET', '/api/v1/reports/peopleList', 200, self::peopleReport());

        $sent = $this->from('/admin/reports/peopleList')->post('/admin/reports/peopleList/runs', ['on' => self::day(-2)]);

        $this->assertBackWithRefusal($sent, 'http://localhost/admin/reports/peopleList', 'The day cannot be after today.', 'run-on');
    }

    public function test_a_done_run_shows_its_rows_its_total_and_the_period_before_and_no_export(): void
    {
        $this->signInHolding([...self::RUN]);
        $this->api->respond('GET', '/api/v1/reports/incomeByType', 200, self::incomeReport());
        $this->api->respond('GET', '/api/v1/reportRuns/'.A::id('run'), 200, self::incomeRun('run'));

        $page = $this->get('/admin/reports/incomeByType/runs/'.A::id('run'));

        self::assertAdminPage($page);
        $this->assertSame(['GET /api/v1/reports/incomeByType', 'GET /api/v1/savedViews', 'GET /api/v1/reportRuns/'.A::id('run')], $this->called());
        $page->assertSee('From '.self::day(30).' to '.self::day(1));
        $page->assertSee('value="'.self::day(30).'"', false)->assertSee('name="comparePrevious" value="1" checked', false);
        $page->assertSeeInOrder(['Membership', '1,200', '$4,500.00', 'Classes', '3', '—'], false);
        $page->assertSeeInOrder(['data-testid="totalRow"', 'Total', '1,203', '$4,500.00', 'data-testid="previousRow"', 'Previous period', '900', '$3,100.50'], false);
        $page->assertSee('2 rows');
        $page->assertDontSee('data-testid="exportForm"', false);
    }

    public function test_a_done_run_of_a_report_given_as_a_file_offers_its_export(): void
    {
        $this->signInHolding([...self::RUN, self::PERSONAL]);
        $this->api->respond('GET', '/api/v1/reports/peopleList', 200, self::peopleReport(['downloadable' => true]));
        $this->api->respond('GET', '/api/v1/reportRuns/'.A::id('run'), 200, self::peopleRun('run'));

        $page = $this->get('/admin/reports/peopleList/runs/'.A::id('run'));

        self::assertAdminPage($page);
        $page->assertSee('action="http://localhost/admin/reports/peopleList/runs/'.A::id('run').'/export" data-mh-page data-testid="exportForm"', false);
    }

    public function test_a_run_being_worked_says_running_and_is_read_again_and_a_failed_one_says_so(): void
    {
        $this->signInHolding([...self::RUN]);
        $this->api->respond('GET', '/api/v1/reports/incomeByType', 200, self::incomeReport());
        $this->api->respond('GET', '/api/v1/reportRuns/'.A::id('run'), 200, self::incomeRun('run', ['state' => 'waiting', 'finishedAt' => null, 'result' => null]));
        $this->api->respond('GET', '/api/v1/reportRuns/'.A::id('run'), 200, self::incomeRun('run', ['state' => 'failed', 'result' => null]));

        $page = $this->get('/admin/reports/incomeByType/runs/'.A::id('run'));

        self::assertAdminPage($page);
        $page->assertSee('id="reportResult" data-mh-part  data-mh-read-again="3" data-mh-read-again-for="'.A::id('run').'" data-mh-target="reportHead"', false)->assertDontSee('checkAgain.js', false);
        $page->assertSee('href="http://localhost/admin/reports/incomeByType/runs/'.A::id('run').'">Check again</a>', false);
        $page->assertDontSee('data-testid="exportForm"', false);

        $failed = $this->get('/admin/reports/incomeByType/runs/'.A::id('run'));
        $failed->assertSee('data-testid="runFailed"', false)->assertDontSee('data-mh-read-again', false);
    }

    public function test_a_run_cut_short_says_to_narrow_it_and_offers_no_export(): void
    {
        $this->signInHolding([...self::RUN, self::PERSONAL]);
        $run = self::incomeRun('run');
        $run['result']['truncated'] = true;
        $this->api->respond('GET', '/api/v1/reports/incomeByType', 200, self::incomeReport(['downloadable' => true]));
        $this->api->respond('GET', '/api/v1/reportRuns/'.A::id('run'), 200, $run);

        $page = $this->get('/admin/reports/incomeByType/runs/'.A::id('run'));

        self::assertAdminPage($page);
        $page->assertSee('Narrow the report to see every row.')->assertDontSee('data-testid="exportForm"', false);
    }

    public function test_a_run_of_another_report_is_shown_at_its_own_reports_address(): void
    {
        $this->signInHolding([...self::RUN]);
        $this->api->respond('GET', '/api/v1/reports/peopleList', 200, self::peopleReport());
        $this->api->respond('GET', '/api/v1/reportRuns/'.A::id('run'), 200, self::incomeRun('run'));

        $this->get('/admin/reports/peopleList/runs/'.A::id('run'))->assertRedirect('http://localhost/admin/reports/incomeByType/runs/'.A::id('run'));
    }

    public function test_a_report_given_as_a_file_offers_no_export_to_who_may_not_export_personal_data(): void
    {
        $this->signInHolding([...self::RUN]);
        $this->api->respond('GET', '/api/v1/reports/peopleList', 200, self::peopleReport(['downloadable' => true]));
        $this->api->respond('GET', '/api/v1/reportRuns/'.A::id('run'), 200, self::peopleRun('run'));

        $page = $this->get('/admin/reports/peopleList/runs/'.A::id('run'));

        self::assertAdminPage($page);
        $page->assertSee('Sample Maker');
        self::assertControlDisabled($page, 'exportForm');
        $page->assertSee('<option value="lapsed" selected>Lapsed</option>', false);
        $this->assertControlsDisabledNotLeftOut('/admin/reports/peopleList/runs/'.A::id('run'), [PermissionKey::ReportsReportView, PermissionKey::ReportsReportRunCreate, PermissionKey::ReportsReportRunView], function (): void {
            $this->api->respond('GET', '/api/v1/reports/peopleList', 200, self::peopleReport(['downloadable' => true]));
            $this->api->respond('GET', '/api/v1/reportRuns/'.A::id('run'), 200, self::peopleRun('run'));
        });
    }

    public function test_exporting_a_report_given_as_a_file_asks_to_confirm_it_is_you_and_then_gives_the_file(): void
    {
        $this->signInHolding([...self::RUN, self::PERSONAL]);
        $runPage = 'http://localhost/admin/reports/peopleList/runs/'.A::id('run');
        $export = '/api/v1/reportRuns/'.A::id('run').'/exportPersonalData';
        $this->api->respond('POST', $export, 403, A::refusal('reauthenticationNeeded', 'Prove it is you first.'));
        $this->api->respondWithFile('POST', $export, "name\nSample Maker\n", 'text/csv', 'peopleList.csv');
        $this->api->respond('POST', '/api/v1/frontendReauthentications', 200, A::begunReauthentication());
        $this->api->respond('POST', '/api/v1/frontendReauthentications/'.A::id('reauthentication').'/answers', 204, null);

        $this->from($runPage)->post('/admin/reports/peopleList/runs/'.A::id('run').'/export')->assertRedirect($runPage);

        $begun = $this->api->callsTo('POST', '/api/v1/frontendReauthentications');
        $this->assertSame(['operationId' => 'exportPersonalReportRun', 'pathParameters' => ['reportRunId' => A::id('run')]], $begun[0]['body']);
        $dialog = session(Reauthentications::DIALOG_KEY);
        $this->assertIsArray($dialog, 'The run\'s page draws the dialog.');
        $state = $dialog['state'];
        $this->assertIsString($state);

        $file = $this->from($runPage)->post('/admin/reports/peopleList/runs/'.A::id('run').'/export', [Reauthentications::STATE_FIELD => $state, Reauthentications::WAY_FIELD => 'authenticatorCode', Reauthentications::ANSWER_FIELD => '123456']);

        $file->assertOk()->assertHeader('Content-Disposition', 'attachment; filename="peopleList.csv"');
        $this->assertSame("name\nSample Maker\n", $file->getContent());
        $this->assertCount(2, $this->api->callsTo('POST', $export), 'The export is asked again once the reauthentication is given.');
    }

    public function test_a_saved_view_opens_the_report_with_its_filters_and_offers_to_update_and_delete_it(): void
    {
        $this->signInHolding([...self::RUN]);
        $this->api->respond('GET', '/api/v1/reports/peopleList', 200, self::peopleReport());
        $this->api->respond('GET', '/api/v1/savedViews', 200, A::list([self::savedView('mine')]));

        $page = $this->get('/admin/reports/peopleList/saved-views/'.A::id('mine'));

        self::assertAdminPage($page);
        $page->assertSee('<option value="lapsed" selected>Lapsed</option>', false)->assertSee('<option value="status" selected>Status</option>', false);
        $page->assertSee('<input type="hidden" name="savedViewId" value="'.A::id('mine').'">', false);
        $page->assertSee('href="http://localhost/admin/reports/peopleList/saved-views/'.A::id('mine').'/edit?groupBy=status&amp;parameters%5Bstatus%5D=lapsed" data-mh-modal data-mh-target="'.ShowReport::VIEW.'" data-testid="updateView"', false);
        $page->assertSee('action="http://localhost/admin/reports/peopleList/saved-views/'.A::id('mine').'"', false)->assertSee('data-testid="removeView"', false);
    }

    public function test_a_shared_view_the_server_says_the_caller_may_not_change_draws_update_and_delete_disabled(): void
    {
        $this->signInHolding([...self::RUN]);
        $this->api->respond('GET', '/api/v1/reports/peopleList', 200, self::peopleReport());
        $this->api->respond('GET', '/api/v1/savedViews', 200, A::list([self::savedView('shared', theirs: false)]));

        $html = (string) $this->get('/admin/reports/peopleList/saved-views/'.A::id('shared'))->assertOk()->getContent();

        InPlace::assertDisabledIn($html, 'updateView');
        InPlace::assertDisabledIn($html, 'removeView');
        $this->assertStringNotContainsString('/saved-views/'.A::id('shared').'/edit', $html);
    }

    public function test_a_saved_view_that_is_not_the_callers_is_not_found(): void
    {
        $this->signInHolding([...self::RUN]);
        $this->api->respond('GET', '/api/v1/reports/peopleList', 200, self::peopleReport());
        $this->api->respond('GET', '/api/v1/savedViews', 200, A::list([self::savedView('mine')]));

        $this->get('/admin/reports/peopleList/saved-views/'.A::id('someoneElses'))->assertNotFound()->assertSee('This saved view was not found.');
    }

    public function test_the_saved_views_page_asks_for_the_views_of_the_report_by_its_key_and_follows_their_pages(): void
    {
        $this->signInHolding([...self::RUN]);
        $this->api->respond('GET', '/api/v1/reports/peopleList', 200, self::peopleReport());
        $this->api->respond('GET', '/api/v1/savedViews', 200, A::list([self::savedView('mine')], 'viewsNext'));
        $this->api->respond('GET', '/api/v1/savedViews', 200, A::list([self::savedView('second')]));

        $page = $this->get('/admin/reports/peopleList/saved-views', self::FROM_MODAL);

        self::assertAdminPage($page);
        $this->assertSame(1, substr_count((string) $page->getContent(), 'data-mh-modal-body'));
        $this->assertSame([['reportKey' => 'peopleList', 'mine' => 'true', 'limit' => '200'], ['reportKey' => 'peopleList', 'mine' => 'true', 'cursor' => 'viewsNext', 'limit' => '200']], array_column($this->api->callsTo('GET', '/api/v1/savedViews'), 'query'));
        $page->assertSee('href="http://localhost/admin/reports/peopleList/saved-views/'.A::id('mine').'"', false);
        $page->assertSee('href="http://localhost/admin/reports/peopleList/saved-views/'.A::id('second').'"', false);
    }

    public function test_saving_a_view_keeps_the_filters_shown_and_sends_them_with_a_name_once(): void
    {
        $this->signInHolding([...self::RUN]);
        $this->api->respond('GET', '/api/v1/reports/peopleList', 200, self::peopleReport());

        $form = $this->get('/admin/reports/peopleList/saved-views/new?groupBy=status&parameters%5Bstatus%5D=lapsed', self::FROM_MODAL);

        self::assertAdminPage($form);
        $html = (string) $form->getContent();
        $this->assertStringContainsString('<input type="hidden" name="parameters[status]" value="lapsed">', $html);
        $this->assertStringContainsString('<input type="hidden" name="groupBy" value="status">', $html);
        $this->assertMatchesRegularExpression('/name="idempotencyKey" value="[^"]{16,}"/', $html);
        $form->assertSeeInOrder(['It keeps', 'Status', 'Lapsed', 'Group by', 'Status']);

        $this->api->respond('POST', '/api/v1/savedViews', 201, self::savedView('made'));
        $sent = $this->post('/admin/reports/peopleList/saved-views', ['name' => 'Lapsed by standing', 'groupBy' => 'status', 'parameters' => ['status' => 'lapsed'], 'idempotencyKey' => str_repeat('k', 20)]);

        $sent->assertRedirect('http://localhost/admin/reports/peopleList/saved-views/'.A::id('made'))->assertSessionHas(AdminFeedback::DONE, 'View saved');
        $call = $this->api->callsTo('POST', '/api/v1/savedViews')[0];
        $this->assertSame(['reportKey' => 'peopleList', 'name' => 'Lapsed by standing', 'groupBy' => 'status', 'parameters' => ['status' => 'lapsed']], $call['body']);
        $this->assertSame(str_repeat('k', 20), $call['headers']['Idempotency-Key']);
    }

    public function test_updating_a_view_puts_the_filters_shown_in_place_and_deleting_it_goes_back_to_the_report(): void
    {
        $this->signInHolding([...self::RUN]);
        $this->api->respond('GET', '/api/v1/reports/peopleList', 200, self::peopleReport());
        $this->api->respond('GET', '/api/v1/savedViews', 200, A::list([self::savedView('mine')]));

        $form = $this->get('/admin/reports/peopleList/saved-views/'.A::id('mine').'/edit', self::FROM_MODAL);

        self::assertAdminPage($form);
        $form->assertSee('value="Lapsed by standing"', false)->assertSee('No filters and no group: the report as it comes.');

        $this->api->respond('PATCH', '/api/v1/savedViews/'.A::id('mine'), 200, self::savedView('mine'));
        $this->patch('/admin/reports/peopleList/saved-views/'.A::id('mine'), ['etag' => self::TAG, 'name' => 'Everyone', 'groupBy' => ''])
            ->assertRedirect('http://localhost/admin/reports/peopleList/saved-views/'.A::id('mine'))
            ->assertSessionHas(AdminFeedback::DONE, 'View saved');
        $this->assertSame(['name' => 'Everyone', 'groupBy' => null, 'parameters' => []], $this->api->callsTo('PATCH', '/api/v1/savedViews/'.A::id('mine'))[0]['body']);

        $this->api->respond('DELETE', '/api/v1/savedViews/'.A::id('mine'), 204);
        $this->delete('/admin/reports/peopleList/saved-views/'.A::id('mine'), ['etag' => self::TAG])
            ->assertRedirect('http://localhost/admin/reports/peopleList')
            ->assertSessionMissing(AdminFeedback::DONE);
    }

    public function test_the_schedules_name_what_each_sends_and_to_whom_and_say_which_no_longer_send(): void
    {
        $this->signInHolding([...self::RUN, ...self::SCHEDULES, 'system.role.view', 'system.plugin.view', 'members.person.view', 'members.personPhoto.view']);
        $this->api->respond('GET', '/api/v1/reportSchedules', 200, A::list([
            self::schedule('mineToRole', ['madeBy' => A::id('signedIn')]),
            self::schedule('toChannel', ['reportKey' => 'peopleList', 'savedViewId' => A::id('mine'), 'frequency' => 'weekly', 'roleId' => null, 'destination' => ['pluginId' => A::id('chat'), 'destination' => 'board-reports'], 'madeBy' => A::id('another'), 'outlivedMaker' => true]),
        ], 'schedulesNext'));
        $this->api->respond('GET', '/api/v1/reports', 200, ['items' => [self::incomeReport(), self::peopleReport()], 'nextCursor' => null, 'previousCursor' => null]);
        $this->api->respond('GET', '/api/v1/savedViews', 200, A::list([self::savedView('mine')]));
        $this->api->respond('GET', '/api/v1/roles', 200, A::list([A::role('treasurer', 'Treasurer')]));
        $this->api->respond('GET', '/api/v1/plugins', 200, A::list([]));

        $page = $this->get('/admin/report-schedules');

        self::assertAdminPage($page);
        $this->assertSame(['GET /api/v1/reportSchedules', 'GET /api/v1/reports', 'GET /api/v1/roles', 'GET /api/v1/plugins', 'GET /api/v1/savedViews'], $this->called(), 'What the schedules name is read together once they are given.');
        $this->assertSame(['reportKey' => 'peopleList', 'mine' => 'true', 'limit' => '200'], $this->api->callsTo('GET', '/api/v1/savedViews')[0]['query'], 'Only the reports of schedules that name a view are asked for views.');
        $page->assertSeeInOrder(['Income by type', 'None', 'Monthly', 'Role: Treasurer', 'You', 'Active'], false);
        $page->assertSeeInOrder(['People', 'Lapsed by standing', 'Weekly', 'Chat: board-reports', 'Another admin', 'Not sending: its maker can no longer send it'], false);
        $page->assertSee('href="http://localhost/admin/people/'.A::id('another').'"', false);
        $page->assertSee('href="http://localhost/admin/report-schedules?cursor=schedulesNext"', false);
        $page->assertSee('href="http://localhost/admin/report-schedules/new" data-testid="newSchedule">New schedule</a>', false);
    }

    public function test_the_new_schedule_form_offers_the_reports_views_and_roles_and_makes_a_schedule_after_the_reauthentication(): void
    {
        $this->signInHolding([...self::RUN, ...self::SCHEDULES, 'system.role.view']);
        $this->api->fallback('GET', '/api/v1/reports', 200, ['items' => [self::incomeReport(), self::peopleReport()], 'nextCursor' => null, 'previousCursor' => null]);
        $this->api->respond('GET', '/api/v1/savedViews', 200, A::list([]));
        $this->api->respond('GET', '/api/v1/savedViews', 200, A::list([self::savedView('mine')]));
        $this->api->fallback('GET', '/api/v1/savedViews', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/roles', 200, A::list([A::role('treasurer', 'Treasurer')]));

        $form = $this->get('/admin/report-schedules/new');

        self::assertAdminPage($form);
        $this->assertSame(['incomeByType', 'peopleList'], array_column(array_column($this->api->callsTo('GET', '/api/v1/savedViews'), 'query'), 'reportKey'), 'The views of each report the person may run are read by its key.');
        $html = (string) $form->getContent();
        $this->assertStringContainsString('<option value="incomeByType" >Income by type</option>', $html);
        $this->assertStringContainsString('<option value="'.A::id('mine').'" >People: Lapsed by standing</option>', $html);
        $this->assertStringContainsString('<option value="'.A::id('treasurer').'" >Treasurer</option>', $html);
        $this->assertMatchesRegularExpression('#<select class="form-select" id="schedule-pluginId" name="pluginId"\s+data-testid="schedulePluginId" disabled aria-describedby="schedule-pluginId-hint">\s*</select>\s*<div class="form-hint" id="schedule-pluginId-hint">'.NoPermission::WORDS.'</div>#', $html, 'The chat service is drawn disabled.');
        $this->assertMatchesRegularExpression('#<input type="text" class="form-control" id="schedule-destination" name="destination" value=""\s+data-testid="scheduleChannel" disabled>#', $html, 'The channel is drawn disabled.');
        $this->assertStringContainsString('data-mh-shown-when="sendTo:destination"', $html);

        $input = ['reportKey' => 'peopleList', 'savedViewId' => A::id('mine'), 'frequency' => 'weekly', 'roleId' => A::id('treasurer'), 'pluginId' => '', 'destination' => '', 'idempotencyKey' => str_repeat('s', 20)];
        $made = $this->sendThroughReauthentication('POST', '/api/v1/reportSchedules', 201, self::schedule('made'), 'http://localhost/admin/report-schedules/new', 'POST', '/admin/report-schedules', $input, 'createReportSchedule', []);

        $made->assertRedirect('http://localhost/admin/report-schedules')->assertSessionHas(AdminFeedback::DONE, 'Schedule created');
        $call = $this->api->callsTo('POST', '/api/v1/reportSchedules')[1];
        $this->assertSame(['reportKey' => 'peopleList', 'frequency' => 'weekly', 'savedViewId' => A::id('mine'), 'roleId' => A::id('treasurer')], $call['body']);
        $this->assertSame(str_repeat('s', 20), $call['headers']['Idempotency-Key']);
    }

    public function test_the_new_schedule_form_draws_the_role_disabled_for_a_person_who_may_not_list_roles(): void
    {
        $script = function (): void {
            $this->api->fallback('GET', '/api/v1/reports', 200, ['items' => [self::incomeReport()], 'nextCursor' => null, 'previousCursor' => null]);
            $this->api->fallback('GET', '/api/v1/roles', 200, A::list([A::role('treasurer', 'Treasurer')]));
            $this->api->fallback('GET', '/api/v1/plugins', 200, A::list([]));
        };
        $this->signInHolding([...self::RUN, ...self::SCHEDULES]);
        $script();

        $form = $this->get('/admin/report-schedules/new');

        self::assertAdminPage($form);
        $this->assertMatchesRegularExpression('#<select class="form-select" id="schedule-roleId" name="roleId"\s+data-testid="scheduleRoleId" disabled aria-describedby="schedule-roleId-hint">#', (string) $form->getContent(), 'The role is drawn disabled.');
        $form->assertSee('<div class="form-hint" id="schedule-roleId-hint">'.NoPermission::WORDS.'</div>', false)->assertDontSee('Treasurer');
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/roles'), 'The roles are not asked of the API.');
        $this->assertControlsDisabledNotLeftOut('/admin/report-schedules/new', [PermissionKey::ReportsReportView, PermissionKey::ReportsReportRunCreate, PermissionKey::ReportsReportRunView, PermissionKey::ReportsReportScheduleCreate, PermissionKey::ReportsReportScheduleDelete, PermissionKey::ReportsReportScheduleView], $script);
        $this->assertControlsDisabledNotLeftOut('/admin/report-schedules', [PermissionKey::ReportsReportView, PermissionKey::ReportsReportRunCreate, PermissionKey::ReportsReportRunView, PermissionKey::ReportsReportScheduleCreate, PermissionKey::ReportsReportScheduleDelete, PermissionKey::ReportsReportScheduleView], function () use ($script): void {
            $script();
            $this->api->respond('GET', '/api/v1/reportSchedules', 200, A::list([self::schedule('toRole', ['madeBy' => A::id('another')])]));
        });
    }

    public function test_a_new_schedules_page_is_its_form_under_the_head_with_back_alone_and_create(): void
    {
        $this->signInHolding([...self::RUN, ...self::SCHEDULES]);
        $this->api->fallback('GET', '/api/v1/reports', 200, ['items' => [self::incomeReport()], 'nextCursor' => null, 'previousCursor' => null]);
        $this->api->fallback('GET', '/api/v1/savedViews', 200, A::list([]));

        $page = $this->get('/admin/report-schedules/new');

        self::assertAdminPage($page);
        $html = (string) $page->getContent();
        $this->assertStringNotContainsString('data-mh-modal-body', $html, 'It is no modal.');
        $head = substr($html, (int) strpos($html, 'data-testid="recordHead"'), (int) strpos($html, 'id="scheduleBody"') - (int) strpos($html, 'data-testid="recordHead"'));
        $this->assertStringContainsString('<h1 class="page-title">New schedule</h1>', $head);
        $this->assertStringContainsString('aria-label="Back to Report schedules" data-testid="stepping"', $head, 'Back says where it leads.');
        $this->assertStringContainsString('href="http://localhost/admin/report-schedules" title="Back to Report schedules" data-testid="back"', $head);
        $this->assertMatchesRegularExpression('#form="scheduleForm" id="scheduleHeadSave" data-mh-record-save(="")? data-testid="save">Create</button>#', $head, 'Create stands where Save stands, to press.');
        $this->assertStringNotContainsString('data-testid="more"', $head);
        $this->assertStringNotContainsString('data-testid="discard"', $head);
        $this->assertStringNotContainsString('data-testid="sectionLinks"', $head, 'A page of one section draws no links.');
        $this->assertStringContainsString('<form id="scheduleForm" class="mh-record__form" method="post" action="http://localhost/admin/report-schedules" data-mh-page data-testid="scheduleForm">', $html);
        $this->assertSame(1, substr_count($html, 'data-mh-record-section'), 'Its fields stand in one section of the form.');
        $this->assertMatchesRegularExpression('/name="idempotencyKey" value="[^"]{16,}"/', $html);
    }

    public function test_a_refused_schedule_comes_back_to_its_page_with_the_refusal_at_its_field_and_what_was_typed_kept(): void
    {
        $this->signInHolding([...self::RUN, ...self::SCHEDULES]);
        $this->api->fallback('GET', '/api/v1/reports', 200, ['items' => [self::incomeReport(), self::peopleReport()], 'nextCursor' => null, 'previousCursor' => null]);
        $this->api->fallback('GET', '/api/v1/savedViews', 200, A::list([]));
        $this->api->respond('POST', '/api/v1/reportSchedules', 422, A::refusal('unknownReference', 'Check the report.', ['reportKey' => 'This report cannot be sent on a schedule.']));

        $this->from('/admin/report-schedules/new')->post('/admin/report-schedules', ['reportKey' => 'peopleList', 'savedViewId' => '', 'frequency' => 'weekly', 'sendTo' => 'role', 'roleId' => '', 'idempotencyKey' => str_repeat('p', 20)])
            ->assertRedirect('http://localhost/admin/report-schedules/new');
        $page = $this->get('/admin/report-schedules/new');

        $page->assertSee('data-testid="scheduleRefused"', false)->assertSee('data-mh-record-changed', false);
        $html = (string) $page->getContent();
        $this->assertMatchesRegularExpression('#class="form-select is-invalid" id="schedule-reportKey"#', $html, 'The refusal stands at its field.');
        $this->assertStringContainsString('This report cannot be sent on a schedule.', $html);
        $this->assertMatchesRegularExpression('#<option value="peopleList"\s*selected\s*>People</option>#', $html, 'What was chosen is kept.');
        $this->assertMatchesRegularExpression('#value="weekly"\s+checked#', $html);
    }

    public function test_a_new_schedules_page_draws_its_fields_and_create_disabled_for_a_person_who_may_not_make_one(): void
    {
        $this->signInHolding([...self::RUN, 'reports.reportSchedule.view']);
        $this->api->fallback('GET', '/api/v1/reports', 200, ['items' => [self::incomeReport()], 'nextCursor' => null, 'previousCursor' => null]);
        $this->api->fallback('GET', '/api/v1/savedViews', 200, A::list([]));
        $this->api->respond('GET', '/api/v1/reportSchedules', 200, A::list([]));

        $page = $this->get('/admin/report-schedules/new');

        self::assertControlDisabled($page, 'save');
        $this->assertStringContainsString('<fieldset disabled class="mh-record__fields">', (string) $page->getContent(), 'Its fields are drawn disabled, never left out.');
        $page->assertSee('name="reportKey"', false)->assertSee('data-testid="scheduleNoPermission"', false);
        self::assertControlDisabled($this->get('/admin/report-schedules'), 'newSchedule');
    }

    public function test_a_schedule_to_a_chat_channel_sends_the_place_and_no_role(): void
    {
        $this->signInHolding([...self::RUN, ...self::SCHEDULES]);
        $this->api->respond('POST', '/api/v1/reportSchedules', 201, self::schedule('made'));

        $this->post('/admin/report-schedules', ['reportKey' => 'incomeByType', 'savedViewId' => '', 'frequency' => 'daily', 'sendTo' => 'destination', 'roleId' => A::id('treasurer'), 'pluginId' => A::id('chat'), 'destination' => 'board-reports', 'idempotencyKey' => str_repeat('p', 20)])
            ->assertRedirect('http://localhost/admin/report-schedules');

        $this->assertSame(['reportKey' => 'incomeByType', 'frequency' => 'daily', 'destination' => ['pluginId' => A::id('chat'), 'destination' => 'board-reports']], $this->api->callsTo('POST', '/api/v1/reportSchedules')[0]['body']);
    }

    public function test_a_schedule_with_no_frequency_is_not_sent_and_deleting_one_goes_back_to_the_list(): void
    {
        $this->signInHolding([...self::RUN, ...self::SCHEDULES]);

        $this->from('/admin/report-schedules/new')->post('/admin/report-schedules', ['reportKey' => 'incomeByType', 'frequency' => 'hourly', 'sendTo' => 'role'])
            ->assertRedirect('http://localhost/admin/report-schedules/new')->assertSessionHas(AdminFeedback::REFUSAL);
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/reportSchedules'));

        $this->api->respond('DELETE', '/api/v1/reportSchedules/'.A::id('gone'), 204);
        $this->delete('/admin/report-schedules/'.A::id('gone'), ['etag' => self::TAG])
            ->assertRedirect('http://localhost/admin/report-schedules')
            ->assertSessionMissing(AdminFeedback::DONE);
    }

    public function test_a_view_updated_in_the_modal_on_its_own_page_closes_into_the_head_its_name_and_the_form_redrawn(): void
    {
        $this->signInHolding([...self::RUN]);
        $viewPage = 'http://localhost/admin/reports/peopleList/saved-views/'.A::id('mine');
        $this->api->respond('PATCH', '/api/v1/savedViews/'.A::id('mine'), 200, ['name' => 'Everyone', 'groupBy' => null] + self::savedView('mine'));

        $this->call('PATCH', '/admin/reports/peopleList/saved-views/'.A::id('mine'), ['etag' => self::TAG, 'name' => 'Everyone', 'groupBy' => ''], [], [], InPlace::fromModal($viewPage))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, $viewPage);
        $this->api->respond('GET', '/api/v1/reports/peopleList', 200, self::peopleReport());
        $this->api->respond('GET', '/api/v1/savedViews', 200, A::list([['name' => 'Everyone', 'groupBy' => null] + self::savedView('mine')]));
        $html = (string) $this->get($viewPage, InPlace::read(ShowReport::VIEW))->assertOk()->getContent();

        $parts = InPlace::parts($html, ShowReport::VIEW);
        $this->assertStringContainsString('Everyone', $parts['reportViewName']);
        $this->assertStringContainsString('data-mh-target="'.ShowReport::VIEW.'" data-testid="updateView"', $parts['reportHead']);
        $this->assertStringNotContainsString('<option value="status" selected>', $parts['reportRunForm']);
        $this->assertStringContainsString('data-mh-notice data-testid="done">View saved</div>', $html);
    }

    public function test_each_schedules_delete_goes_with_its_own_tag_and_after_a_change_since_only_the_refused_row_keeps_the_tag_it_sent(): void
    {
        $this->signInHolding([...self::RUN, ...self::SCHEDULES]);
        $list = 'http://localhost/admin/report-schedules';
        $drawn = '"r00000000000000000000000000000001"';
        $other = '"r00000000000000000000000000000002"';
        $this->api->fallback('GET', '/api/v1/reports', 200, ['items' => [self::incomeReport()], 'nextCursor' => null, 'previousCursor' => null]);
        $this->api->fallback('GET', '/api/v1/roles', 200, A::list([A::role('treasurer', 'Treasurer')]));
        $this->api->respond('GET', '/api/v1/reportSchedules', 200, A::list([self::schedule('gone', ['etag' => $drawn]), self::schedule('kept', ['etag' => $other])]));
        $this->api->respond('DELETE', '/api/v1/reportSchedules/'.A::id('gone'), 412, A::refusal('changedSinceRead', 'Someone changed this since you opened it. Open it again and make your change there.'));
        $this->api->respond('GET', '/api/v1/reportSchedules', 200, A::list([self::schedule('gone', ['etag' => '"r0000000000000000000000000000beef"']), self::schedule('kept', ['etag' => $other])]));
        $rowTag = static fn (string $html, string $word): string => preg_match('#action="[^"]*/admin/report-schedules/'.A::id($word).'".*?name="etag" value="([^"]*)"#s', $html, $found) === 1 ? html_entity_decode($found[1]) : '';

        $first = (string) $this->get($list)->assertOk()->getContent();
        $this->call('DELETE', '/admin/report-schedules/'.A::id('gone'), ['etag' => $drawn, RemoveReportSchedule::SCHEDULE => A::id('gone')], [], [], InPlace::pressed('schedulesList', $list))->assertRedirect($list);
        $again = InPlace::part((string) $this->get($list, InPlace::read('schedulesList'))->assertOk()->getContent(), 'schedulesList');

        $this->assertSame([$drawn, $other], [$rowTag($first, 'gone'), $rowTag($first, 'kept')]);
        $this->assertSame($drawn, $this->api->callsTo('DELETE', '/api/v1/reportSchedules/'.A::id('gone'))[0]['headers']['If-Match'] ?? null);
        $this->assertStringContainsString('Someone changed this since you opened it. Open it again and make your change there.', $again);
        $this->assertSame([$drawn, $other], [$rowTag($again, 'gone'), $rowTag($again, 'kept')], 'The refused row keeps the tag it sent; the other carries its own.');
    }

    public function test_delete_in_place_redraws_the_schedules_and_a_refusal_stands_inside_the_list(): void
    {
        $this->signInHolding([...self::RUN, ...self::SCHEDULES]);
        $list = 'http://localhost/admin/report-schedules';
        $this->api->respond('DELETE', '/api/v1/reportSchedules/'.A::id('gone'), 204);
        $this->api->respond('DELETE', '/api/v1/reportSchedules/'.A::id('kept'), 403, A::refusal('permissionMissing', 'You may not manage report schedules.', [], 'reports.reportSchedule.delete'));

        $this->call('DELETE', '/admin/report-schedules/'.A::id('gone'), ['etag' => self::TAG], [], [], InPlace::pressed('schedulesList', $list))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, $list);
        $this->api->respond('GET', '/api/v1/reportSchedules', 200, A::list([self::schedule('kept')]));
        $this->api->respond('GET', '/api/v1/reports', 200, ['items' => [self::incomeReport()], 'nextCursor' => null, 'previousCursor' => null]);
        $this->api->respond('GET', '/api/v1/roles', 200, A::list([A::role('treasurer', 'Treasurer')]));
        $deleted = (string) $this->get($list, InPlace::read('schedulesList'))->assertOk()->getContent();
        $this->call('DELETE', '/admin/report-schedules/'.A::id('kept'), ['etag' => self::TAG], [], [], InPlace::pressed('schedulesList', $list))->assertRedirect($list);
        $refused = (string) $this->get($list, InPlace::read('schedulesList'))->assertOk()->getContent();

        $this->assertSame(1, substr_count(InPlace::part($deleted, 'schedulesList'), 'data-testid="schedule"'));
        $this->assertStringNotContainsString('data-testid="done"', $deleted);
        $this->assertMatchesRegularExpression('#You may not manage report schedules\..*data-testid="schedule"#s', InPlace::part($refused, 'schedulesList'));
    }

    public function test_the_presses_of_a_report_that_lead_to_another_address_are_pages(): void
    {
        $this->signInHolding([...self::RUN]);
        $this->api->respond('GET', '/api/v1/reports/peopleList', 200, self::peopleReport());
        $this->api->respond('GET', '/api/v1/savedViews', 200, A::list([self::savedView('mine')]));

        $html = (string) $this->get('/admin/reports/peopleList/saved-views/'.A::id('mine'))->assertOk()->getContent();

        $this->assertStringContainsString('action="http://localhost/admin/reports/peopleList/runs" data-mh-page>', $html);
        $this->assertStringContainsString('action="http://localhost/admin/reports/peopleList/saved-views/'.A::id('mine').'" data-mh-page >', $html);
    }
}
