<?php

declare(strict_types=1);

namespace Tests\Feature\Reports;

use App\Enums\Catalogue\Permission;
use App\Http\Requests\Invoices\ListInvoicesRequest;
use App\Jobs\Reports\SendReportSchedules;
use App\Models\Reports\ReportSchedule;
use App\Services\Ledger\Ledger;
use App\Services\Ledger\PaidLineHandlers;
use App\Services\Lists\DayRanges;
use App\Support\Ledger\LedgerReferences;
use App\Support\Reports\ReportsSettings;
use App\Support\System\SystemSettings;
use Carbon\CarbonImmutable;
use Database\Fixtures\LedgerFixture;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\ApiTestCase;

/**
 * A list's preset of days in a saved view, a schedule and a run (docs/design.md ADM-1, REP-3, REP-5): the
 * view and the schedule keep the preset as asked, and each run is given the bounds it resolves to on the
 * run's day, in the organization's time zone, so a view of "this month" run in a later month covers that
 * month, a monthly schedule of it sent on the first covers the month just ended, and a run read later
 * still answers the bounds it covered; a run of the last quarter keeps the quarter's bounds, and a view
 * keeps a count of days as asked. A preset beside a bound, and a value that is no preset, are refused on a
 * view and on a run.
 */
final class DatePresetReportsTest extends ReportsTestCase
{
    /** The organization's time zone in these tests, whose offset is not UTC's. */
    private const string ZONE = 'America/New_York';

    /** What running and saving the invoices' report asks. */
    private const array RUNS = [Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::MoneyInvoiceView, Permission::MoneyAccountView, Permission::MembersPersonView];

    private LedgerFixture $ledgerRows;

    /** The first day of this month where the organization is, before any test moves the clock. */
    private CarbonImmutable $thisMonth;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        // The ledger is used by itself: no part's handler of a type of line is called.
        $this->swap(PaidLineHandlers::class, new PaidLineHandlers);
        $this->app->forgetInstance(Ledger::class);
        $this->settings->set(SystemSettings::ORGANIZATION_CURRENCY, 'USD');
        $this->settings->set(SystemSettings::ORGANIZATION_TIME_ZONE, self::ZONE);
        $this->settings->set(ReportsSettings::RUN_KEEP_HOURS, 24 * 31);
        $this->ledgerRows = $this->app->make(LedgerFixture::class);
        $this->thisMonth = CarbonImmutable::now(self::ZONE)->startOfMonth();
    }

    public function test_a_view_of_this_month_run_in_a_later_month_covers_that_month_and_its_run_read_later_answers_those_bounds(): void
    {
        $this->travelTo($this->monthsOn(1)->addDays(14)->setTime(12, 0));
        [$person, $admin] = $this->signedIn(self::RUNS);
        $payer = $this->people->person();
        $this->ledgerRows->invoice($payer, [500]);
        $this->saveView($admin, ['personId' => $payer->public_id, 'raisedPreset' => 'thisMonth']);
        $this->travelTo($this->monthsOn(2)->addDays(14)->setTime(12, 0));
        $admin = $this->signedInAgain($person);
        $later = $this->ledgerRows->invoice($payer, [700]);

        $kept = (array) $this->callOperation('GET', '/api/v1/savedViews?reportKey=invoiceList&mine=true', null, $admin)->assertStatus(200)->json('items.0.parameters');
        $run = $this->callOperation('POST', '/api/v1/reports/invoiceList/runs', ['parameters' => $kept], $admin)->assertStatus(202);
        $this->travel(30)->days();
        $admin = $this->signedInAgain($person);
        $read = $this->callOperation('GET', '/api/v1/reportRuns/'.$run->json('id'), null, $admin)->assertStatus(200);

        $bounds = ['personId' => $payer->public_id, 'raisedFrom' => self::startOf($this->monthsOn(2)), 'raisedBefore' => self::startOf($this->monthsOn(3))];
        $this->assertSame(['personId' => $payer->public_id, 'raisedPreset' => 'thisMonth'], ApiTestCase::withoutTags($kept), 'The view keeps the preset as asked.');
        $this->assertSame([LedgerReferences::of($later->public_id)], array_column($this->rows($run), 'reference'), 'The run covers the month it is run in.');
        $this->assertSame($bounds, $run->json('parameters'));
        $this->assertSame($bounds, $read->json('parameters'), 'A run read a month later answers the bounds it covered.');
    }

    public function test_a_monthly_schedule_of_this_month_sent_on_the_first_covers_the_month_just_ended(): void
    {
        $this->useRealActors();
        $plugin = $this->realNotifier();
        $this->travelTo($this->monthsOn(1)->setTime(12, 0));
        [, $maker] = $this->signedIn([...self::RUNS, Permission::ReportsReportScheduleCreate, Permission::ReportsReportScheduleDelete, Permission::ReportsReportScheduleView]);
        $payer = $this->people->person();
        $ended = $this->ledgerRows->invoice($payer, [500]);
        $viewId = $this->saveView($maker, ['personId' => $payer->public_id, 'raisedPreset' => 'thisMonth']);
        $made = $this->callOperation('POST', '/api/v1/reportSchedules', ['reportKey' => 'invoiceList', 'savedViewId' => $viewId, 'frequency' => 'monthly', 'destination' => ['pluginId' => $plugin->id->value, 'destination' => 'placeholderChannel']], [...$maker, 'Idempotency-Key' => $this->ids->next()->value])->assertStatus(201);
        $this->travelTo($this->monthsOn(2)->setTime(12, 0));
        $this->ledgerRows->invoice($payer, [700]);

        $this->runScheduled(SendReportSchedules::class);

        $sent = DB::table('report_runs')->where('schedule_public_id', $made->json('id'))->get(['parameters', 'result']);
        $this->assertCount(1, $sent);
        $run = $sent->first();
        $this->assertNotNull($run);
        $this->assertSame(['personId' => $payer->public_id, 'raisedPreset' => 'thisMonth'], ApiTestCase::withoutTags($this->stored(ReportSchedule::class)->where('public_id', $made->json('id'))->firstOrFail()->parameters), 'The schedule keeps the preset as asked.');
        $this->assertSame(['personId' => $payer->public_id, 'raisedFrom' => self::startOf($this->monthsOn(1)), 'raisedBefore' => self::startOf($this->monthsOn(2))], ApiTestCase::withoutTags(json_decode((string) $run->parameters, true, 16, JSON_THROW_ON_ERROR)));
        $this->assertStringContainsString(LedgerReferences::of($ended->public_id), (string) $run->result, 'The send holds the invoice of the month just ended.');
    }

    public function test_a_preset_beside_a_bound_is_refused_on_a_view_and_on_a_run(): void
    {
        [, $admin] = $this->signedIn(self::RUNS);
        $both = ['raisedPreset' => 'thisMonth', 'raisedBefore' => self::startOf($this->monthsOn(1))];

        $this->callOperation('POST', '/api/v1/savedViews', ['reportKey' => 'invoiceList', 'name' => 'Both', 'parameters' => $both], [...$admin, 'Idempotency-Key' => $this->ids->next()->value])
            ->assertStatus(400)->assertJsonPath('error.fields.parameters', DayRanges::BOTH);
        $this->callOperation('POST', '/api/v1/reports/invoiceList/runs', ['parameters' => $both], $admin)
            ->assertStatus(400)->assertJsonPath('error.fields.parameters', DayRanges::BOTH);
    }

    public function test_a_run_of_the_last_quarter_keeps_the_bounds_it_covered_and_a_view_keeps_a_count_of_days(): void
    {
        $quarter = $this->thisMonth->firstOfQuarter();
        $this->travelTo($quarter->addMonthsNoOverflow(1)->addDays(9)->setTime(12, 0));
        [, $admin] = $this->signedIn(self::RUNS);
        $payer = $this->people->person();
        $this->saveView($admin, ['personId' => $payer->public_id, 'raisedPreset' => 'last14Days']);

        $run = $this->callOperation('POST', '/api/v1/reports/invoiceList/runs', ['parameters' => ['personId' => $payer->public_id, 'raisedPreset' => 'lastQuarter']], $admin)->assertStatus(202);
        $kept = (array) $this->callOperation('GET', '/api/v1/savedViews?reportKey=invoiceList&mine=true', null, $admin)->assertStatus(200)->json('items.0.parameters');

        $this->assertSame(['personId' => $payer->public_id, 'raisedFrom' => self::startOf($quarter->subMonthsNoOverflow(3)), 'raisedBefore' => self::startOf($quarter)], self::withoutTags($run->json('parameters')));
        $this->assertSame(['personId' => $payer->public_id, 'raisedPreset' => 'last14Days'], ApiTestCase::withoutTags($kept), 'The view keeps the count as asked.');
    }

    public function test_a_value_that_is_no_preset_is_refused_on_a_view_and_on_a_run(): void
    {
        [, $admin] = $this->signedIn(self::RUNS);
        $wrong = ['raisedPreset' => 'last0Days'];

        $this->callOperation('POST', '/api/v1/savedViews', ['reportKey' => 'invoiceList', 'name' => 'Wrong', 'parameters' => $wrong], [...$admin, 'Idempotency-Key' => $this->ids->next()->value])
            ->assertStatus(400)->assertJsonPath('error.fields.parameters', DayRanges::UNKNOWN);
        $this->callOperation('POST', '/api/v1/reports/invoiceList/runs', ['parameters' => $wrong], $admin)
            ->assertStatus(400)->assertJsonPath('error.fields.parameters', DayRanges::UNKNOWN);
    }

    /**
     * Save a view of the invoices' report.
     *
     * @param  array<string, string>  $headers  Who saves it.
     * @param  array<string, string>  $parameters  Its parameters.
     * @return string Its id.
     */
    private function saveView(array $headers, array $parameters): string
    {
        return (string) $this->callOperation('POST', '/api/v1/savedViews', ['reportKey' => 'invoiceList', 'name' => 'Raised this month', 'parameters' => $parameters], [...$headers, 'Idempotency-Key' => $this->ids->next()->value])->assertStatus(201)->json('id');
    }

    /**
     * The first day of a month some months after this one, where the organization is, at its start.
     *
     * @param  int  $months  How many months on.
     */
    private function monthsOn(int $months): CarbonImmutable
    {
        return $this->thisMonth->addMonthsNoOverflow($months);
    }

    /**
     * The first moment of a day where the organization is, as a run's parameters write it.
     *
     * @param  CarbonImmutable  $day  The day.
     */
    private static function startOf(CarbonImmutable $day): string
    {
        return CarbonImmutable::parse($day->format('Y-m-d'), self::ZONE)->format('Y-m-d\TH:i:sP');
    }

    /**
     * Call an operation, as the base class does, forgetting the invoices' form request after it.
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
        $this->app->forgetInstance(ListInvoicesRequest::class);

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
