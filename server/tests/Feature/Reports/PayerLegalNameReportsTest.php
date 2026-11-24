<?php

declare(strict_types=1);

namespace Tests\Feature\Reports;

use App\Contracts\People\PersonRecords;
use App\Enums\Catalogue\Permission;
use App\Enums\WorkingTable;
use App\Jobs\Reports\RunHeavyReport;
use App\Models\Ledger\Refund;
use App\Models\People\Person;
use App\Services\Audit\WorkingStore;
use App\Services\Ledger\Ledger;
use App\Services\Ledger\LedgerReader;
use App\Services\Ledger\PaidLineHandlers;
use App\Services\Memberships\MembershipDays;
use App\Support\Ledger\NewRefund;
use App\Support\Ledger\RefundPart;
use App\Support\People\DetailsChange;
use App\Support\System\SystemSettings;
use Database\Fixtures\LedgerFixture;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Response;

/**
 * The payer's legal name in the money reports (docs/design.md MEM-13, SEC-10, REP-1): the lists of
 * invoices and of payments, the accounting file, what is owed by age, and refunds and disputes each give
 * the column `payerLegalName` beside `payer`. It is filled for a runner who sees the payer's profile, and
 * empty for one who does not: an adult of the payer's household, who sees the payer's money and name and
 * not the profile. The accounting file's export shows the same. A run kept before the column was added
 * reads with it empty. The name each gives is the one its invoice or payment keeps, as it was made: the
 * payer's legal name changed afterwards is given by none of them.
 *
 * The export writes a file through a local disk store of the test's own, so it is in the group `slow`,
 * run by `mh test phpunit integration --group slow`.
 */
final class PayerLegalNameReportsTest extends ReportsTestCase
{
    private const string LEGAL = 'Legal Payer Of Record';

    private const string SHOWN = 'Shown Payer';

    private const string LATER = 'Later Legal Name';

    /** The five reports, each with the permission it is run with. */
    private const array REPORTS = [
        'invoiceList' => Permission::MoneyInvoiceView,
        'paymentList' => Permission::MoneyPaymentList,
        'accountingExport' => Permission::MoneyAccountingExportView,
        'agedReceivables' => Permission::MoneyInvoiceView,
        'refundsAndDisputes' => Permission::MoneyPaymentList,
    ];

    private LedgerFixture $ledgerRows;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        // The ledger is used by itself: no part's handler of a type of line is called.
        $this->app->instance(PaidLineHandlers::class, new PaidLineHandlers);
        $this->app->forgetInstance(Ledger::class);
        $this->settings->set(SystemSettings::ORGANIZATION_CURRENCY, 'USD');
        $this->ledgerRows = $this->app->make(LedgerFixture::class);
    }

    public function test_each_report_fills_the_legal_name_for_a_runner_who_sees_profiles_and_leaves_it_empty_for_a_household_adult(): void
    {
        ['payer' => $payer, 'adult' => $adult] = $this->people->household();
        $payer = $this->payerOfRecord($payer);
        $admin = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, ...array_values(self::REPORTS), Permission::MoneyAccountView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView])[1];
        [, $household] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, ...array_values(self::REPORTS), Permission::MoneyAccountView], person: $adult);

        foreach (array_keys(self::REPORTS) as $key) {
            $seen = $this->rowsOf($this->runReport($key, $admin), $payer);
            $this->assertNotSame([], $seen, $key);
            foreach ($seen as $row) {
                $this->assertSame([self::SHOWN, self::LEGAL], [$row['payer'], $row['payerLegalName']], $key);
            }

            $response = $this->runReport($key, $household);
            $unseen = $this->rowsOf($response, $payer);
            $this->assertCount(count($seen), $unseen, "{$key}: the household adult is given the same rows.");
            foreach ($unseen as $row) {
                $this->assertSame([self::SHOWN, null], [$row['payer'], $row['payerLegalName']], $key);
            }
            $this->assertStringNotContainsString(self::LEGAL, (string) $response->getContent(), $key);
            $this->assertStringNotContainsString(self::LATER, (string) $this->runReport($key, $admin)->getContent(), "{$key}: the name changed after the rows were made is not given.");
        }
    }

    #[Group('slow')]
    public function test_the_accounting_file_shows_the_legal_name_to_a_runner_who_sees_profiles_and_not_to_a_household_adult(): void
    {
        $this->storage();
        ['payer' => $payer, 'adult' => $adult] = $this->people->household();
        $this->payerOfRecord($payer);
        $permissions = [Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::ReportsReportRunExportPersonalData, Permission::MoneyAccountingExportView, Permission::MoneyAccountView];
        [, $admin] = $this->signedIn([...$permissions, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        [, $household] = $this->signedIn($permissions, person: $adult);

        $seen = $this->exported($this->runReport('accountingExport', $admin), $admin);
        $this->assertStringContainsString('Payer,"Payer\'s legal name"', $seen);
        $this->assertStringContainsString('"'.self::SHOWN.'","'.self::LEGAL.'"', $seen);
        $this->assertStringNotContainsString(self::LATER, $seen);

        $unseen = $this->exported($this->runReport('accountingExport', $household), $household);
        $this->assertStringContainsString('"'.self::SHOWN.'",,', $unseen);
        $this->assertStringNotContainsString(self::LEGAL, $unseen);
    }

    public function test_a_run_kept_before_the_column_was_added_reads_with_it_empty(): void
    {
        $payer = $this->payerOfRecord($this->people->person());
        [, $admin] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::MoneyChargeView, Permission::MoneyPaymentView, Permission::MoneyRefundOrderView, Permission::MoneyAccountView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $runId = (string) $this->runReport('paymentList', $admin)->json('id');
        $result = json_decode((string) DB::table('report_runs')->where('public_id', $runId)->value('result'), true, 64, JSON_THROW_ON_ERROR);
        $this->assertIsArray($result);
        $result['rows'] = array_map(static function (array $row): array {
            unset($row['c']['payerLegalName']);

            return $row;
        }, $result['rows']);
        $this->app->make(WorkingStore::class)->write(WorkingTable::ReportRuns, static fn (Builder $runs): int => $runs->where('public_id', $runId)->update(['result' => json_encode($result, JSON_THROW_ON_ERROR)]));

        $read = $this->callOperation('GET', '/api/v1/reportRuns/'.$runId, null, $admin)->assertStatus(200);
        $this->assertAnswersAsDeclared($read);
        $rows = $this->rowsOf($read, $payer);
        $this->assertNotSame([], $rows);
        foreach ($rows as $row) {
            $this->assertSame([self::SHOWN, null], [$row['payer'], $row['payerLegalName']]);
        }
    }

    /**
     * Give a payer a legal name and a different display name, an invoice paid, a refund of part of it, and
     * an invoice still owed, and then a later legal name, which none of those rows keeps.
     *
     * @param  Person  $person  The payer.
     */
    private function payerOfRecord(Person $person): Person
    {
        $records = $this->app->make(PersonRecords::class);
        $this->assertInstanceOf(Person::class, $records->setLegalName($person, self::LEGAL));
        $payer = $records->changeDetails($person->refresh(), new DetailsChange(displayName: self::SHOWN));
        $this->assertInstanceOf(Person::class, $payer);
        $invoice = $this->ledgerRows->invoice($payer, [2000]);
        $payment = $this->ledgerRows->pay($invoice);
        [$line] = $this->app->make(LedgerReader::class)->linesOf($invoice);
        $this->assertInstanceOf(Refund::class, $this->app->make(Ledger::class)->refund(new NewRefund($payment, 'refund.'.$this->unknownId()->value, 'Part back.', [new RefundPart($line, 500)])));
        $this->ledgerRows->invoice($payer, [800], dueInDays: -5);
        $this->assertInstanceOf(Person::class, $records->setLegalName($payer->refresh(), self::LATER));

        return $payer->refresh();
    }

    /**
     * Run a report for today, and read it once it is done: a heavy one is worked by its job, as a worker
     * would, and then read.
     *
     * @param  string  $key  The report's key.
     * @param  array<string, string>  $headers  The runner's headers.
     * @return TestResponse<Response>
     */
    private function runReport(string $key, array $headers): TestResponse
    {
        $today = $this->app->make(MembershipDays::class)->today();
        $body = in_array($key, ['accountingExport', 'refundsAndDisputes'], true) ? ['from' => $today, 'to' => $today] : [];
        $response = $this->callOperation('POST', '/api/v1/reports/'.$key.'/runs', $body, $headers)->assertStatus(202);
        $this->assertAnswersAsDeclared($response);
        if ($response->json('state') === 'waiting') {
            $runId = (string) $response->json('id');
            $this->app->call([new RunHeavyReport($runId, 100), 'handle']);
            $response = $this->callOperation('GET', '/api/v1/reportRuns/'.$runId, null, $headers)->assertStatus(200);
            $this->assertAnswersAsDeclared($response);
        }
        $this->assertSame('done', $response->json('state'), $key);

        return $response;
    }

    /**
     * A run's rows of one payer, each its cells by column.
     *
     * @param  TestResponse<Response>  $response  The run.
     * @param  Person  $payer  The payer.
     * @return list<array<string, mixed>>
     */
    private function rowsOf(TestResponse $response, Person $payer): array
    {
        $rows = array_filter((array) $response->json('result.rows'), static fn (array $row): bool => ($row['personId'] ?? null) === $payer->public_id);

        return array_values(array_map(static fn (array $row): array => array_column((array) $row['cells'], 'value', 'column'), $rows));
    }

    /**
     * The file a run's personal export writes.
     *
     * @param  TestResponse<Response>  $run  The run.
     * @param  array<string, string>  $headers  The runner's headers.
     */
    private function exported(TestResponse $run, array $headers): string
    {
        return (string) $this->callOperation('POST', '/api/v1/reportRuns/'.$run->json('id').'/exportPersonalData', null, $headers)->assertStatus(200)->streamedContent();
    }
}
