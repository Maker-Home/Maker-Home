<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Services\Admin\Reauthentications;
use Tests\Support\Admin\ContractAnswers as A;

/**
 * Export, which every admin list draws in its header (docs/design.md ADM-1, REP-7): it runs the list's
 * report with its filters and gives the file, a report that names people after the dialog that confirms
 * it is you; a run not done yet goes to the run's page, a refused one back to the list, and an address
 * off the admin pages is never a list to go back to.
 */
final class ListExportTest extends AdminScreenTestCase
{
    private const string RUN = 'reports.report.run';

    private const string PERSONAL = 'reports.personalData.export';

    /**
     * The invoices report as the API answers it.
     *
     * @return array<string, mixed>
     */
    private static function invoiceReport(): array
    {
        return [
            'key' => 'invoiceList',
            'etag' => '"r204f15f549ffbd080e458a0f91e27015"',
            'name' => 'Invoices',
            'description' => 'Every invoice, with what is owed.',
            'numbers' => [],
            'parameters' => [['name' => 'state', 'description' => 'Only the invoices with this status now.', 'choices' => ['open', 'partPaid'], 'required' => false, 'filters' => 'money', 'requiredPermissions' => ['money.account.view']]],
            'sorts' => [],
            'columns' => [['key' => 'invoice', 'etag' => '"r791f1ac303290f68314561898b438085"', 'title' => 'Invoice', 'type' => 'text', 'visibility' => 'money', 'totaled' => false]],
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

        return ['etag' => '"rcdefe77cb563c4734ddca0fe986b2c2b"', ...[
            'id' => A::id($word),
            'reportKey' => 'invoiceList',
            'state' => 'done',
            'from' => $day,
            'to' => $day,
            'comparePrevious' => false,
            'groupBy' => null,
            'parameters' => ['state' => 'open'],
            'sort' => null,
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

    public function test_an_address_off_the_admin_pages_is_never_a_list_to_go_back_to(): void
    {
        $this->signInHolding(['money.invoice.list', self::RUN]);
        $this->api->answer('POST', '/api/v1/reports/invoiceList/runs', 403, A::refusal('permissionMissing', 'Running this report needs a permission you do not hold.'));

        $this->post('/admin/reports/invoiceList/export', ['list' => '//elsewhere.example/admin/invoices'])->assertRedirect('http://localhost/admin/reports/invoiceList');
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
