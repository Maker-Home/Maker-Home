<?php

declare(strict_types=1);

namespace Tests\Feature\Reports;

use App\Contracts\ActorContext;
use App\Enums\Catalogue\Permission;
use App\Http\Requests\Access\ListAccessRecordsRequest;
use App\Http\Requests\Audit\ListAuditEntriesRequest;
use App\Http\Requests\Calendar\ListSessionsRequest;
use App\Http\Requests\Certifications\ListCertificationHoldingsRequest;
use App\Http\Requests\IntegrationKeys\ListIntegrationKeysRequest;
use App\Http\Requests\Invoices\ListInvoicesRequest;
use App\Http\Requests\Payments\ListPaymentsRequest;
use App\Http\Requests\RecurringItems\ListRecurringItemsRequest;
use App\Http\Requests\Tools\ListToolsRequest;
use App\Services\Ledger\Ledger;
use App\Services\Ledger\PaidLineHandlers;
use App\Services\Reports\ReportDefinitions;
use App\Support\Ledger\LedgerReferences;
use App\Support\Reports\ReportParameter;
use App\Support\System\SystemSettings;
use Database\Fixtures\LedgerFixture;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Audit\AuditedThing;
use Tests\Support\Audit\AuditTestTables;
use Tests\Support\Audit\Things;
use Tests\Support\FakeActorContext;

/**
 * The lists of invoices, of payments and of the audit trail as reports (docs/design.md REP-3, ADM-1,
 * AUD-7), and the saved views of one report: each report gives the rows its list gives under the same
 * filters, by the same names, to a caller the list lets in, and the audit trail's report holds no
 * sensitive value.
 */
final class ListReportsTest extends ReportsTestCase
{
    /** The form requests of the lists the tests compare with, forgotten after each call. */
    private const array LIST_REQUESTS = [ListInvoicesRequest::class, ListPaymentsRequest::class, ListAuditEntriesRequest::class];

    private LedgerFixture $ledgerRows;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        // The ledger is used by itself: no part's handler of a type of line is called.
        $this->swap(PaidLineHandlers::class, new PaidLineHandlers);
        $this->app->forgetInstance(Ledger::class);
        $this->settings->set(SystemSettings::ORGANIZATION_CURRENCY, 'USD');
        $this->ledgerRows = $this->app->make(LedgerFixture::class);
    }

    public function test_the_invoices_report_gives_the_invoices_the_list_gives_under_the_same_filters(): void
    {
        $payer = $this->people->person();
        $open = $this->ledgerRows->invoice($payer, [1000]);
        $paid = $this->ledgerRows->invoice($payer, [500]);
        $this->ledgerRows->pay($paid);
        $this->ledgerRows->invoice(amounts: [300]);
        [, $admin] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::MoneyInvoiceView, Permission::MoneyAccountView, Permission::MembersPersonView]);

        foreach ([['personId' => $payer->public_id], ['personId' => $payer->public_id, 'state' => 'paid'], ['personId' => $payer->public_id, 'state' => 'open', 'overdue' => 'false']] as $filters) {
            $listed = $this->callOperation('GET', '/api/v1/invoices?'.http_build_query([...$filters, 'limit' => 200]), null, $admin)->assertStatus(200);
            $references = array_column((array) $listed->json('items'), 'reference');
            $reported = array_column($this->rows($this->runReport('invoiceList', $filters, $admin)), 'reference');
            $this->assertSame($references, $reported, 'The report keeps to the list under '.json_encode($filters));
        }

        $rows = $this->rows($this->runReport('invoiceList', ['personId' => $payer->public_id], $admin));
        $this->assertSame([LedgerReferences::of($paid->public_id), LedgerReferences::of($open->public_id)], array_column($rows, 'reference'), 'The newest first.');
        $this->assertSame([$payer->display_name, 'paid', 0, false], [$rows[0]['payer'], $rows[0]['state'], $rows[0]['owed'], $rows[0]['overdue']]);
        $this->assertSame(['open', 1000], [$rows[1]['state'], $rows[1]['owed']]);
    }

    public function test_the_payments_report_gives_the_payments_the_list_gives_under_the_same_filter(): void
    {
        $payer = $this->people->person();
        $first = $this->ledgerRows->pay($this->ledgerRows->invoice($payer, [100]));
        $second = $this->ledgerRows->pay($this->ledgerRows->invoice($payer, [200]));
        $this->ledgerRows->pay($this->ledgerRows->invoice(amounts: [300]));
        [, $admin] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::MoneyChargeView, Permission::MoneyPaymentView, Permission::MoneyRefundOrderView, Permission::MoneyAccountView, Permission::MembersPersonView]);

        foreach ([['personId' => $payer->public_id]] as $filters) {
            $listed = $this->callOperation('GET', '/api/v1/payments?'.http_build_query([...$filters, 'limit' => 200]), null, $admin)->assertStatus(200);
            $references = array_column((array) $listed->json('items'), 'reference');
            $reported = array_column($this->rows($this->runReport('paymentList', $filters, $admin)), 'reference');
            $this->assertSame($references, $reported);
        }

        $rows = $this->rows($this->runReport('paymentList', ['personId' => $payer->public_id], $admin));
        $this->assertSame([LedgerReferences::of($second->public_id), LedgerReferences::of($first->public_id)], array_column($rows, 'reference'));
        $this->assertSame([$payer->display_name, 200, 0], [$rows[0]['payer'], $rows[0]['amount'], $rows[0]['refunded']]);
        $this->assertSame([], $this->rows($this->runReport('paymentList', ['personId' => $this->unknownId()->value], $admin)), 'A payer not on file keeps every payment out, as the list does.');
    }

    public function test_a_run_for_a_past_day_holds_the_invoices_and_payments_on_file_by_its_end(): void
    {
        $payer = $this->people->person();
        $early = $this->ledgerRows->invoice($payer, [100]);
        $earlyPayment = $this->ledgerRows->pay($early);
        $this->travel(2)->days();
        $this->ledgerRows->pay($this->ledgerRows->invoice($payer, [200]));
        [, $admin] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::MoneyInvoiceView, Permission::MoneyChargeView, Permission::MoneyPaymentView, Permission::MoneyRefundOrderView, Permission::MoneyAccountView, Permission::MembersPersonView]);
        $yesterday = now()->subDay()->format('Y-m-d');
        $run = fn (string $key): TestResponse => $this->callOperation('POST', '/api/v1/reports/'.$key.'/runs', ['on' => $yesterday, 'parameters' => ['personId' => $payer->public_id]], $admin)->assertStatus(202);

        $this->assertSame([LedgerReferences::of($early->public_id)], array_column($this->rows($run('invoiceList')), 'reference'));
        $this->assertSame([LedgerReferences::of($earlyPayment->public_id)], array_column($this->rows($run('paymentList')), 'reference'));
        $this->assertCount(2, $this->rows($this->runReport('invoiceList', ['personId' => $payer->public_id], $admin)), 'Today holds both.');
    }

    public function test_a_caller_the_list_refuses_is_refused_the_report_and_one_who_sees_every_payers_money_is_given_its_rows(): void
    {
        $payer = $this->people->person();
        $this->ledgerRows->invoice($payer, [700]);
        [, $reportsAlone] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView]);
        [, $noNames] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::MoneyInvoiceView, Permission::MoneyAccountView, Permission::MoneyChargeView, Permission::MoneyPaymentView, Permission::MoneyRefundOrderView]);

        $this->callOperation('GET', '/api/v1/invoices', null, $reportsAlone)->assertStatus(403);
        $this->callOperation('POST', '/api/v1/reports/invoiceList/runs', [], $reportsAlone)->assertStatus(403)->assertJsonPath('error.permission', 'money.invoice.view');
        $this->callOperation('POST', '/api/v1/reports/paymentList/runs', [], $reportsAlone)->assertStatus(403)->assertJsonPath('error.permission', 'money.payment.view');
        $this->callOperation('POST', '/api/v1/reports/auditTrail/runs', [], $reportsAlone)->assertStatus(403)->assertJsonPath('error.permission', 'system.auditEntry.view');

        $this->callOperation('GET', '/api/v1/invoices', null, $noNames)->assertStatus(200);
        foreach (['invoiceList', 'paymentList'] as $key) {
            $this->runReport($key, ['personId' => $payer->public_id], $noNames);
        }
        $this->assertCount(1, $this->rows($this->runReport('invoiceList', ['personId' => $payer->public_id], $noNames)), 'A row is the list\'s own, given by its permissions whoever its payer is.');
    }

    public function test_a_filter_the_list_would_refuse_finds_nothing(): void
    {
        $payer = $this->people->person();
        $this->ledgerRows->invoice($payer, [400]);
        [, $admin] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::MoneyInvoiceView, Permission::MoneyAccountView, Permission::MembersPersonView, Permission::SystemAuditEntryView]);

        $this->callOperation('GET', '/api/v1/invoices?raisedFrom=yesterday', null, $admin)->assertStatus(400);
        $this->assertSame([], $this->rows($this->runReport('invoiceList', ['personId' => $payer->public_id, 'raisedFrom' => 'yesterday'], $admin)));
        $this->assertSame([], $this->rows($this->runReport('auditTrail', ['recordType' => 'person', 'recordId' => 'not an id'], $admin)));
        $this->callOperation('POST', '/api/v1/reports/invoiceList/runs', ['parameters' => ['state' => 'lost']], $admin)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['parameters']]]);
        $this->callOperation('POST', '/api/v1/reports/invoiceList/runs', ['parameters' => ['colour' => 'red']], $admin)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['parameters']]]);
    }

    public function test_the_audit_trail_report_gives_the_lists_entries_with_each_fields_name_and_no_sensitive_value(): void
    {
        $person = $this->people->person(name: 'Audited Person '.$this->ids->next()->value);
        [, $admin] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::SystemAuditEntryView, Permission::MembersPersonView]);
        $filters = ['recordType' => 'person', 'recordId' => $person->public_id];

        $response = $this->runReport('auditTrail', $filters, $admin);
        $listed = $this->callOperation('GET', '/api/v1/auditEntries?'.http_build_query($filters), null, $admin)->assertStatus(200);
        $this->assertStringContainsString($person->display_name, (string) $listed->getContent(), 'The list shows the name to a caller who may see it.');
        $rows = $this->rows($response);

        $this->assertNotSame([], $rows);
        $this->assertSame(array_column((array) $listed->json('items'), 'id'), array_column($rows, 'id'));
        $this->assertSame(['person', $person->public_id], [$rows[0]['recordType'], $rows[0]['recordId']]);
        $made = end($rows);
        $this->assertNotFalse($made);
        $this->assertStringContainsString('displayName', (string) $made['changes'], 'The entry that made the person names each field it set.');
        $content = (string) $response->getContent();
        $this->assertStringNotContainsString($person->display_name, $content, 'A sensitive value is never in the report.');
        $this->assertStringNotContainsString((string) $person->date_of_birth, $content);
        $this->assertSame([null], array_unique(array_column((array) $response->json('result.rows'), 'personId')), 'A row is about nobody, as the list shows every entry to whoever it lets in.');
    }

    public function test_the_audit_trail_report_takes_the_lists_filter_by_who_acted(): void
    {
        AuditTestTables::ensure();
        [, $admin] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::SystemAuditEntryView]);
        $actors = $this->app->make(ActorContext::class);
        $thing = $actors->actingAs(FakeActorContext::job(), static fn (): AuditedThing => DB::transaction(static fn (): AuditedThing => Things::create(['name' => 'made by a job'])));
        $actors->actingAs(FakeActorContext::person($this->ids->next()->value), static fn (): bool => DB::transaction(static fn (): bool => $thing->forceFill(['name' => 'changed by a person'])->save()));
        $filters = ['recordType' => $thing->getAuditRecordType(), 'recordId' => $thing->public_id];

        foreach (['request,commandLine' => 'person', 'job,import' => 'system'] as $origins => $actor) {
            $rows = $this->rows($this->runReport('auditTrail', [...$filters, 'actorOrigin' => $origins], $admin));
            $listed = (array) $this->callOperation('GET', '/api/v1/auditEntries?'.http_build_query([...$filters, 'actorOrigin' => $origins]), null, $admin)->assertStatus(200)->json('items');
            $this->assertSame([$actor], array_column($rows, 'actor'));
            $this->assertSame(array_column($listed, 'id'), array_column($rows, 'id'));
        }
        $this->assertCount(2, $this->rows($this->runReport('auditTrail', $filters, $admin)));
    }

    public function test_each_list_report_takes_exactly_its_lists_filters(): void
    {
        $definitions = $this->app->make(ReportDefinitions::class);
        foreach (['invoiceList' => new ListInvoicesRequest, 'paymentList' => new ListPaymentsRequest, 'auditTrail' => new ListAuditEntriesRequest, 'toolList' => new ListToolsRequest, 'integrationKeyList' => new ListIntegrationKeysRequest, 'recurringItemList' => new ListRecurringItemsRequest, 'certificationHoldingList' => new ListCertificationHoldingsRequest, 'accessRecordList' => new ListAccessRecordsRequest, 'managedSessionList' => new ListSessionsRequest] as $key => $list) {
            $definition = $definitions->find($key);
            $this->assertNotNull($definition);
            // The list of sessions' filter of the caller's own registrations is no report's: a run is for the organization.
            $filters = array_values(array_diff(array_keys($list->rules()), ['cursor', 'limit', 'returnTotalSize', ...($key === 'managedSessionList' ? ['mine'] : [])]));
            $this->assertSame($filters, array_map(static fn (ReportParameter $parameter): string => $parameter->name, $definition->parameters()), $key);
        }
    }

    public function test_saved_views_are_listed_for_one_report_by_its_key(): void
    {
        [, $owner] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::MembersPersonIdentify, Permission::MembersPersonListView, Permission::MoneyInvoiceView, Permission::MoneyAccountView, Permission::MembersPersonView]);
        $save = fn (string $report, string $name): string => (string) $this->callOperation('POST', '/api/v1/savedViews', ['reportKey' => $report, 'name' => $name], [...$owner, 'Idempotency-Key' => self::idempotencyKey()])->assertStatus(201)->json('id');
        $people = $save('peopleList', 'Everyone');
        $invoices = $save('invoiceList', 'Open invoices');

        // The caller's own views alone: the views other tests of the run share are listed to anyone without it.
        $listed = $this->callOperation('GET', '/api/v1/savedViews?reportKey=invoiceList&mine=true', null, $owner)->assertStatus(200);
        $this->assertRespondsAsDeclared($listed);
        $this->assertSame([$invoices], array_column((array) $listed->json('items'), 'id'));
        $this->assertSame([$people, $invoices], array_column((array) $this->callOperation('GET', '/api/v1/savedViews?mine=true', null, $owner)->assertStatus(200)->json('items'), 'id'));
        $this->assertSame([], $this->callOperation('GET', '/api/v1/savedViews?reportKey=noSuchReport', null, $owner)->assertStatus(200)->json('items'), 'A key of no report answers an empty page.');
        $this->callOperation('GET', '/api/v1/savedViews?reportKey=not-a-key', null, $owner)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['reportKey']]]);
        $this->callOperation('GET', '/api/v1/savedViews?colour=red', null, $owner)->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
    }

    /**
     * Call an operation, as the base class does, forgetting the lists' form requests after it.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $uri  The path, with any query.
     * @param  ?array<string, mixed>  $body  The JSON body; null sends none.
     * @param  array<string, string>  $headers  Headers to send.
     * @return TestResponse<Response>
     */
    #[\Override]
    protected function callOperation(string $method, string $uri, ?array $body = null, array $headers = []): TestResponse
    {
        $response = parent::callOperation($method, $uri, $body, $headers);
        foreach (self::LIST_REQUESTS as $formRequest) {
            $this->app->forgetInstance($formRequest);
        }

        return $response;
    }

    /**
     * Run a list's report for today with some of its filters, answered as declared.
     *
     * @param  string  $key  The report's key.
     * @param  array<string, string>  $filters  The list's filters, by name.
     * @param  array<string, string>  $headers  Who runs it.
     * @return TestResponse<Response>
     */
    private function runReport(string $key, array $filters, array $headers): TestResponse
    {
        $response = $this->callOperation('POST', '/api/v1/reports/'.$key.'/runs', $filters === [] ? [] : ['parameters' => $filters], $headers)->assertStatus(202);
        $this->assertRespondsAsDeclared($response);
        $this->assertSame('done', $response->json('state'));

        return $response;
    }

    /**
     * A run's rows, each its cells by column.
     *
     * @param  TestResponse<Response>  $response  The run.
     * @return list<array<string, mixed>>
     */
    private function rows(TestResponse $response): array
    {
        return array_map(static fn (array $row): array => array_column((array) $row['cells'], 'value', 'column'), array_values((array) $response->json('result.rows')));
    }
}
