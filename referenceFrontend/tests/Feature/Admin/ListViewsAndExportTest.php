<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Services\Admin\AdminFeedback;
use App\Services\Admin\Reauthentications;
use Tests\Support\Admin\ContractAnswers as A;

/**
 * Saved views and Export on the admin's lists (docs/design.md ADM-1, REP-3, REP-7): People, Invoices,
 * Payments and the Audit trail, each drawn by the one part for every list with its filters as its report
 * takes them; a view opened on a list, read by its report's key, goes to the list with the view's
 * filters; Save view from a list keeps its filters and comes back to it; and Export runs the list's
 * report with them and gives the file, a report that names people after the dialog that confirms it is you.
 */
final class ListViewsAndExportTest extends AdminScreenTestCase
{
    private const string RUN = 'reports.report.run';

    private const string VIEWS = 'reports.savedView.own';

    private const string PERSONAL = 'reports.personalData.export';

    /** The organization's time zone in these tests, so a day and a moment differ. */
    private const string ZONE = 'America/New_York';

    /**
     * A saved view of a list's report.
     *
     * @param  string  $word  The word its id is made from.
     * @param  string  $reportKey  The report it is a view of.
     * @param  array<string, string>  $parameters  Its parameters.
     * @return array<string, mixed>
     */
    private static function savedView(string $word, string $reportKey, array $parameters): array
    {
        return ['id' => A::id($word), 'reportKey' => $reportKey, 'name' => 'Open and overdue', 'groupBy' => null, 'parameters' => $parameters === [] ? new \stdClass : $parameters, 'sort' => null, 'shared' => true, 'madeBy' => null, 'yours' => ['mayChange' => true], 'createdAt' => A::MOMENT, 'updatedAt' => A::MOMENT];
    }

    /**
     * The invoices report as the API answers it.
     *
     * @return array<string, mixed>
     */
    private static function invoiceReport(): array
    {
        return [
            'key' => 'invoiceList',
            'name' => 'Invoices',
            'description' => 'Every invoice, with what is owed.',
            'numbers' => [],
            'parameters' => [['name' => 'state', 'description' => 'Only the invoices with this status now.', 'choices' => ['open', 'partPaid'], 'required' => false, 'filters' => 'money']],
            'columns' => [['key' => 'invoice', 'title' => 'Invoice', 'type' => 'text', 'visibility' => 'money', 'totaled' => false]],
            'period' => 'day',
            'comparesPeriods' => false,
            'permission' => 'money.invoice.list',
            'holdsPersonalData' => true,
            'heavy' => false,
            'rowClass' => 'money',
            'pastDayClass' => 'money',
        ];
    }

    /**
     * A run of the invoices report.
     *
     * @param  string  $word  The word its id is made from.
     * @param  array<string, mixed>  $fields  Fields to put in place of the defaults.
     * @return array<string, mixed>
     */
    private static function invoiceRun(string $word, array $fields = []): array
    {
        $day = self::today();

        return [...[
            'id' => A::id($word),
            'reportKey' => 'invoiceList',
            'state' => 'done',
            'from' => $day,
            'to' => $day,
            'comparePrevious' => false,
            'groupBy' => null,
            'parameters' => ['state' => 'open'],
            'createdAt' => A::MOMENT,
            'finishedAt' => A::MOMENT,
            'result' => [
                'columns' => self::invoiceReport()['columns'],
                'rows' => [['personId' => null, 'cells' => [['column' => 'invoice', 'value' => 'I-SAMPLE', 'currency' => null]], 'groupCount' => null]],
                'rowCount' => 1,
                'totals' => [],
                'previousTotals' => null,
                'truncated' => false,
            ],
        ], ...$fields];
    }

    /**
     * The tests' day, as a day is written.
     */
    private static function today(): string
    {
        return new \DateTimeImmutable(A::MOMENT)->format('Y-m-d');
    }

    /**
     * The moment a day of the organization begins, as the API writes a moment.
     *
     * @param  string  $day  The day.
     */
    private static function dayBegins(string $day): string
    {
        return new \DateTimeImmutable($day, new \DateTimeZone(self::ZONE))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
    }

    public function test_the_invoices_header_offers_saved_views_save_view_and_export_with_the_filters_as_the_report_takes_them(): void
    {
        $this->signInHolding(['money.invoice.list', self::RUN, self::VIEWS], self::ZONE);
        $this->api->answer('GET', '/api/v1/invoices', 200, A::list([]));
        $day = self::today();

        $page = $this->get('/admin/invoices?state=open&overdue=yes&raisedFrom='.$day);

        self::assertAdminPage($page);
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/savedViews'), 'The list reads no view until one is chosen.');
        $html = (string) $page->getContent();
        $this->assertStringContainsString('href="http://localhost/admin/reports/invoiceList/savedViews?list=%2Fadmin%2Finvoices" data-mh-modal data-testid="savedViews"', $html);
        $saveView = 'http://localhost/admin/reports/invoiceList/savedViews/new?'.http_build_query(['parameters' => ['state' => 'open', 'overdue' => 'true', 'raisedFrom' => self::dayBegins($day)], 'list' => '/admin/invoices']);
        $this->assertStringContainsString('href="'.e($saveView).'" data-mh-modal data-testid="saveView"', $html);
        $this->assertStringContainsString('action="http://localhost/admin/reports/invoiceList/export" data-testid="exportForm"', $html);
        $this->assertStringContainsString('<input type="hidden" name="parameters[state]" value="open">', $html);
        $this->assertStringContainsString('<input type="hidden" name="parameters[overdue]" value="true">', $html);
        $this->assertStringContainsString('<input type="hidden" name="parameters[raisedFrom]" value="'.self::dayBegins($day).'">', $html);
        $this->assertStringContainsString('<input type="hidden" name="list" value="/admin/invoices">', $html);
    }

    public function test_the_people_payments_and_audit_trail_headers_carry_their_reports_and_the_filters_each_takes(): void
    {
        $this->signInHolding(['members.person.list', 'money.payment.list', 'system.audit.view', self::RUN, self::VIEWS], self::ZONE);
        $this->api->answer('GET', '/api/v1/people', 200, A::list([]));
        $this->api->answer('GET', '/api/v1/payments', 200, A::list([]));
        $this->api->answer('GET', '/api/v1/auditEntries', 200, ['items' => [], 'nextCursor' => null, 'recordsNotFollowed' => 0]);
        $typed = self::today().'T08:00';

        $people = (string) $this->get('/admin/people?search=ada&standing=lapsed&suspended=yes')->assertOk()->getContent();
        $payments = (string) $this->get('/admin/payments?personId='.A::id('payer'))->assertOk()->getContent();
        $audit = (string) $this->get('/admin/audit?'.http_build_query(['from' => $typed, 'type' => 'sensitiveRead']))->assertOk()->getContent();

        $this->assertStringContainsString('action="http://localhost/admin/reports/peopleList/export"', $people);
        $this->assertStringContainsString('<input type="hidden" name="parameters[standing]" value="lapsed">', $people);
        $this->assertStringNotContainsString('name="parameters[search]"', $people, 'The report takes the standing alone.');
        $this->assertStringNotContainsString('name="parameters[suspended]"', $people);
        $this->assertStringContainsString('<input type="hidden" name="list" value="/admin/people">', $people);
        $this->assertStringContainsString('action="http://localhost/admin/reports/paymentList/export"', $payments);
        $this->assertStringContainsString('<input type="hidden" name="parameters[personId]" value="'.A::id('payer').'">', $payments);
        $this->assertStringContainsString('href="http://localhost/admin/reports/paymentList/savedViews?list=%2Fadmin%2Fpayments"', $payments);
        $this->assertStringContainsString('action="http://localhost/admin/reports/auditTrail/export"', $audit);
        $moment = new \DateTimeImmutable($typed, new \DateTimeZone(self::ZONE))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
        $this->assertStringContainsString('<input type="hidden" name="parameters[from]" value="'.$moment.'">', $audit);
        $this->assertStringContainsString('<input type="hidden" name="parameters[type]" value="sensitiveRead">', $audit);
    }

    public function test_a_list_offers_no_views_to_who_keeps_none_and_no_export_to_who_may_not_run_reports(): void
    {
        $this->signInHolding(['money.invoice.list']);
        $this->api->answer('GET', '/api/v1/invoices', 200, A::list([]));

        $page = $this->get('/admin/invoices');

        self::assertAdminPage($page);
        $page->assertDontSee('data-testid="savedViews"', false)->assertDontSee('data-testid="saveView"', false)->assertDontSee('data-testid="exportForm"', false);
    }

    public function test_a_view_chosen_on_a_list_is_read_by_its_reports_key_and_opens_the_list_with_its_filters(): void
    {
        $this->signInHolding(['money.invoice.list', self::VIEWS], self::ZONE);
        $day = self::today();
        $this->api->answer('GET', '/api/v1/savedViews', 200, A::list([self::savedView('mine', 'invoiceList', ['state' => 'open', 'overdue' => 'true', 'raisedFrom' => self::dayBegins($day)])]));

        $opened = $this->get('/admin/invoices?savedViewId='.A::id('mine'));

        $opened->assertRedirect('/admin/invoices?state=open&overdue=yes&raisedFrom='.$day);
        $this->assertSame([['reportKey' => 'invoiceList', 'mine' => 'true', 'limit' => '200']], array_column($this->api->callsTo('GET', '/api/v1/savedViews'), 'query'));
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/invoices'));
    }

    public function test_a_view_chosen_on_the_people_list_opens_it_with_the_standing(): void
    {
        $this->signInHolding(['members.person.list', self::VIEWS]);
        $this->api->answer('GET', '/api/v1/savedViews', 200, A::list([self::savedView('mine', 'peopleList', ['standing' => 'lapsed'])]));

        $this->get('/admin/people?savedViewId='.A::id('mine'))->assertRedirect('http://localhost/admin/people?standing=lapsed');

        $this->assertSame('peopleList', $this->api->callsTo('GET', '/api/v1/savedViews')[0]['query']['reportKey']);
    }

    public function test_a_view_that_is_not_one_of_the_callers_is_not_found_on_the_list(): void
    {
        $this->signInHolding(['money.payment.list', self::VIEWS]);
        $this->api->answer('GET', '/api/v1/savedViews', 200, A::list([self::savedView('mine', 'paymentList', [])]));

        $this->get('/admin/payments?savedViewId='.A::id('someoneElses'))->assertNotFound()->assertSee('This saved view was not found.');

        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/payments'));
    }

    public function test_the_saved_views_of_a_list_each_open_the_list(): void
    {
        $this->signInHolding([self::VIEWS]);
        $this->api->answer('GET', '/api/v1/reports/invoiceList', 200, self::invoiceReport());
        $this->api->answer('GET', '/api/v1/savedViews', 200, A::list([self::savedView('mine', 'invoiceList', ['state' => 'open'])]));

        $page = $this->get('/admin/reports/invoiceList/savedViews?list=%2Fadmin%2Finvoices');

        self::assertAdminPage($page);
        $page->assertSee('href="/admin/invoices?savedViewId='.A::id('mine').'"', false);
        $page->assertSee('href="/admin/invoices" data-mh-modal-close', false);
        $this->assertSame('invoiceList', $this->api->callsTo('GET', '/api/v1/savedViews')[0]['query']['reportKey']);
    }

    public function test_an_address_off_the_admin_pages_is_never_a_list_to_go_back_to(): void
    {
        $this->signInHolding([self::VIEWS]);
        $this->api->answer('GET', '/api/v1/reports/invoiceList', 200, self::invoiceReport());
        $this->api->answer('GET', '/api/v1/savedViews', 200, A::list([self::savedView('mine', 'invoiceList', [])]));

        $page = $this->get('/admin/reports/invoiceList/savedViews?list='.urlencode('//elsewhere.example/admin/invoices'));

        $page->assertSee('href="http://localhost/admin/reports/invoiceList/savedViews/'.A::id('mine').'"', false);
        $page->assertDontSee('elsewhere.example');
    }

    public function test_saving_a_view_from_a_list_keeps_its_filters_and_comes_back_to_the_list_opened_with_it(): void
    {
        $this->signInHolding(['money.invoice.list', self::VIEWS]);
        $this->api->answer('GET', '/api/v1/reports/invoiceList', 200, self::invoiceReport());

        $form = $this->get('/admin/reports/invoiceList/savedViews/new?'.http_build_query(['parameters' => ['state' => 'open'], 'list' => '/admin/invoices']));

        self::assertAdminPage($form);
        $form->assertSee('<input type="hidden" name="parameters[state]" value="open">', false)->assertSee('<input type="hidden" name="list" value="/admin/invoices">', false);
        $form->assertSee('A view keeps the list\'s filters.', false);

        $this->api->answer('POST', '/api/v1/savedViews', 201, self::savedView('made', 'invoiceList', ['state' => 'open']));
        $sent = $this->post('/admin/reports/invoiceList/savedViews', ['name' => 'Open', 'groupBy' => '', 'parameters' => ['state' => 'open'], 'list' => '/admin/invoices', 'idempotencyKey' => str_repeat('v', 20)]);

        $sent->assertRedirect('/admin/invoices?savedViewId='.A::id('made'))->assertSessionHas(AdminFeedback::DONE, 'The view was saved.');
        $this->assertSame(['reportKey' => 'invoiceList', 'name' => 'Open', 'parameters' => ['state' => 'open']], $this->api->callsTo('POST', '/api/v1/savedViews')[0]['body']);

        $this->api->answer('GET', '/api/v1/savedViews', 200, A::list([self::savedView('made', 'invoiceList', ['state' => 'open'])]));
        $this->get('/admin/invoices?savedViewId='.A::id('made'))->assertRedirect('/admin/invoices?state=open')->assertSessionHas(AdminFeedback::DONE, 'The view was saved.');
    }

    public function test_export_runs_the_lists_report_with_its_filters_and_sends_the_form_on_to_that_runs_export(): void
    {
        $this->signInHolding(['money.invoice.list', self::RUN, self::PERSONAL]);
        $this->api->answer('POST', '/api/v1/reports/invoiceList/runs', 202, self::invoiceRun('run'));

        $sent = $this->from('/admin/invoices?state=open')->post('/admin/reports/invoiceList/export', ['parameters' => ['state' => 'open'], 'list' => '/admin/invoices']);

        $sent->assertStatus(307)->assertRedirect('http://localhost/admin/reports/invoiceList/runs/'.A::id('run').'/export');
        $this->assertSame(['parameters' => ['state' => 'open']], $this->api->callsTo('POST', '/api/v1/reports/invoiceList/runs')[0]['body']);
    }

    public function test_export_of_a_run_not_done_yet_goes_to_the_runs_page_and_a_refused_run_back_to_the_list(): void
    {
        $this->signInHolding(['money.invoice.list', self::RUN]);
        $this->api->answer('POST', '/api/v1/reports/invoiceList/runs', 202, self::invoiceRun('waiting', ['state' => 'waiting', 'finishedAt' => null, 'result' => null]));
        $this->api->answer('POST', '/api/v1/reports/invoiceList/runs', 403, A::refusal('permissionMissing', 'Running this report needs a permission you do not hold.'));

        $this->post('/admin/reports/invoiceList/export', ['list' => '/admin/invoices'])->assertStatus(303)->assertRedirect('http://localhost/admin/reports/invoiceList/runs/'.A::id('waiting'));
        $refused = $this->post('/admin/reports/invoiceList/export', ['list' => '/admin/invoices']);

        $refused->assertRedirect('/admin/invoices');
        $this->api->answer('GET', '/api/v1/invoices', 200, A::list([]));
        $this->get('/admin/invoices')->assertSee('Running this report needs a permission you do not hold.');
    }

    public function test_export_from_a_list_of_a_report_that_names_people_asks_to_confirm_it_is_you_on_the_list_and_then_gives_the_file(): void
    {
        $this->signInHolding(['money.invoice.list', self::RUN, self::PERSONAL]);
        $this->api->fallback('GET', '/api/v1/reports/invoiceList', 200, self::invoiceReport());
        $list = 'http://localhost/admin/invoices?state=open';
        $runExport = '/admin/reports/invoiceList/runs/'.A::id('run').'/export';
        $export = '/api/v1/reportRuns/'.A::id('run').'/personalExports';
        $this->api->answer('POST', $export, 403, A::refusal('reauthenticationNeeded', 'Prove it is you first.'));
        $this->api->answerFile('POST', $export, "invoice\nI-SAMPLE\n", 'text/csv', 'invoiceList.csv');
        $this->api->answer('POST', '/api/v1/frontendReauthentications', 200, A::begunReauthentication());
        $this->api->answer('POST', '/api/v1/frontendReauthentications/'.A::id('reauthentication').'/answers', 204, null);

        $this->from($list)->post($runExport, ['parameters' => ['state' => 'open'], 'list' => '/admin/invoices'])->assertRedirect($list);

        $begun = $this->api->callsTo('POST', '/api/v1/frontendReauthentications');
        $this->assertSame(['operationId' => 'exportPersonalReportRun', 'pathParameters' => ['reportRunId' => A::id('run')]], $begun[0]['body']);
        $dialog = session(Reauthentications::DIALOG_KEY);
        $this->assertIsArray($dialog, 'The list draws the dialog.');
        $this->assertSame($runExport, $dialog['sendTo'], 'The dialog\'s answer exports the run made, and runs nothing again.');
        $state = $dialog['state'];
        $this->assertIsString($state);

        $file = $this->from($list)->post($runExport, [Reauthentications::STATE_FIELD => $state, Reauthentications::WAY_FIELD => 'authenticatorCode', Reauthentications::ANSWER_FIELD => '123456']);

        $file->assertOk()->assertHeader('Content-Disposition', 'attachment; filename="invoiceList.csv"');
        $this->assertSame("invoice\nI-SAMPLE\n", $file->getContent());
        $this->assertCount(2, $this->api->callsTo('POST', $export));
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/reports/invoiceList/runs'));
    }
}
