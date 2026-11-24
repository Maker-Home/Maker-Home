<?php

declare(strict_types=1);

namespace Tests\Feature\Reports;

use App\Enums\Catalogue\Permission;
use App\Enums\Items\ItemPriceTerm;
use App\Enums\Memberships\PlanTerm;
use App\Http\Requests\RecurringItems\ListRecurringItemsRequest;
use App\Models\Items\ItemPrice;
use App\Models\Items\RecurringItem;
use App\Models\People\Person;
use App\Services\Memberships\MembershipDays;
use App\Services\Reports\ReportDefinitions;
use App\Support\Reports\ReportQuery;
use Database\Fixtures\ItemFixture;
use Database\Fixtures\RecurringItemFixture;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * The list of recurring items as a report (docs/design.md REP-3, ADM-1, SVC-7): it gives the holdings the
 * list gives under the same filters, by the same names, in the list's order, each standing as the list
 * works it out; a run for a past day holds the holdings on file by its end; a filter the list refuses
 * finds none; a caller who may list them but not see a holder's account is given no row of that holder;
 * Amount is totaled each currency apart; and a run costs the same statements for one holding as for
 * fifty-one.
 *
 * Holdings are made of items of the test's own and looked for by those items, since other tests of the
 * run leave holdings of their own. They are brought, as an import brings them, so each is paid through a
 * day the test chooses.
 */
final class RecurringItemListReportTest extends ReportsTestCase
{
    /** How many holdings the test of a run's cost adds. */
    private const int MORE_HOLDINGS = 50;

    /** What a caller who reads the whole of every holding holds. */
    private const array READS_ALL = [Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::MembersItemWaitlistEntryView, Permission::MembersRecurringItemView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::MembersMembershipView, Permission::MembersFreeMonthGrantView, Permission::MoneyAccountView];

    private ItemFixture $items;

    private RecurringItemFixture $holdings;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->items = $this->app->make(ItemFixture::class);
        $this->holdings = $this->app->make(RecurringItemFixture::class);
    }

    public function test_the_report_gives_the_holdings_the_list_gives_under_each_filter(): void
    {
        $item = $this->items->item(numbered: false);
        $term = $this->items->term($item, PlanTerm::Yearly);
        $current = $this->holdings->brought($this->people->person(), $term, null, 20);
        $lapsed = $this->holdings->brought($this->people->person(), $term, null, -25);
        $this->holdings->brought($this->people->person(), $this->items->term($this->items->item(numbered: false), PlanTerm::Yearly), null);
        [, $admin] = $this->signedIn(self::READS_ALL);
        $soon = (new \DateTimeImmutable($this->app->make(MembershipDays::class)->today()))->modify('+30 days')->format('Y-m-d');

        $itemId = $item->public_id;
        foreach ([['itemId' => $itemId], ['itemId' => $itemId, 'state' => 'active'], ['itemId' => $itemId, 'state' => 'expired'], ['itemId' => $itemId, 'expiringBefore' => $soon], ['itemId' => $itemId, 'included' => 'false'], ['itemId' => $itemId, 'included' => 'true'], ['itemId' => $itemId, 'billedBy' => 'importSource'], ['itemId' => $itemId, 'billedBy' => 'here']] as $filters) {
            $listed = (array) $this->callOperation('GET', '/api/v1/recurringItems?'.http_build_query([...$filters, 'limit' => 200]), null, $admin)->assertStatus(200)->json('items');
            $rows = $this->rows($this->runReport($filters, $admin));
            $what = 'The report keeps to the list under '.json_encode($filters);
            $this->assertSame(array_column(array_column($listed, 'holder'), 'name'), array_column($rows, 'holder'), $what);
            $this->assertSame(array_column($listed, 'state'), array_column($rows, 'state'), $what);
            $this->assertSame(array_column($listed, 'paidThrough'), array_column($rows, 'paidThrough'), $what);
            $this->assertSame(array_column($listed, 'nextDueOn'), array_column($rows, 'nextDueOn'), $what);
        }

        $rows = $this->rows($this->runReport(['itemId' => $itemId], $admin));
        $this->assertSame([$this->holderName($current), $this->holderName($lapsed)], array_column($rows, 'holder'), 'The oldest first, of the item alone.');
        $this->assertSame(['active', 'expired'], array_column($rows, 'state'));
        $this->assertSame([6000, 6000], array_column($rows, 'amount'));
        $this->assertSame([$current->started_on, $lapsed->started_on], array_column($rows, 'startedOn'));
        $this->assertSame([$this->holderName($current)], array_column($this->rows($this->runReport(['itemId' => $itemId, 'state' => 'active'], $admin)), 'holder'));
        $this->assertSame([], $this->rows($this->runReport(['itemId' => $itemId, 'billedBy' => 'here'], $admin)));
    }

    public function test_a_run_for_a_past_day_holds_the_holdings_on_file_by_its_end(): void
    {
        $item = $this->items->item(numbered: false);
        $term = $this->items->term($item, PlanTerm::Yearly);
        $early = $this->holdings->brought($this->people->person(), $term, null);
        $this->travel(2)->days();
        $this->holdings->brought($this->people->person(), $term, null);
        [, $admin] = $this->signedIn(self::READS_ALL);
        $yesterday = now()->subDay()->format('Y-m-d');

        $past = $this->callOperation('POST', '/api/v1/reports/recurringItemList/runs', ['on' => $yesterday, 'parameters' => ['itemId' => $item->public_id]], $admin)->assertStatus(202);
        $this->assertSame([$this->holderName($early)], array_column($this->rows($past), 'holder'));
        $this->assertCount(2, $this->rows($this->runReport(['itemId' => $item->public_id], $admin)), 'Today holds both.');
    }

    public function test_a_filter_the_list_would_refuse_finds_nothing(): void
    {
        $item = $this->items->item(numbered: false);
        $this->holdings->brought($this->people->person(), $this->items->term($item, PlanTerm::Yearly), null);
        [, $admin] = $this->signedIn(self::READS_ALL);

        $this->callOperation('GET', '/api/v1/recurringItems?itemId='.$item->public_id.'&expiringBefore=tomorrow', null, $admin)->assertStatus(400);
        $this->assertSame([], $this->rows($this->runReport(['itemId' => $item->public_id, 'expiringBefore' => 'tomorrow'], $admin)));
        $this->callOperation('GET', '/api/v1/recurringItems?itemId='.$this->unknownId()->value, null, $admin)->assertStatus(422);
        $this->assertSame([], $this->rows($this->runReport(['itemId' => $this->unknownId()->value], $admin)), 'An item not on file keeps every holding out.');
    }

    public function test_a_caller_who_may_list_them_but_not_see_a_holders_account_is_given_no_row_of_that_holder(): void
    {
        $item = $this->items->item(numbered: false);
        $holding = $this->holdings->brought($this->people->person(), $this->items->term($item, PlanTerm::Yearly), null);
        $name = $this->holderName($holding);
        [, $reportsAlone] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView]);
        // A role that lists them sees every account at the same level, so a key holds the list alone.
        $noAccounts = $this->key([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::ReportsReportRunExportPersonalData, Permission::MembersItemWaitlistEntryView, Permission::MembersRecurringItemView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);

        $this->callOperation('GET', '/api/v1/recurringItems', null, $reportsAlone)->assertStatus(403);
        $this->callOperation('POST', '/api/v1/reports/recurringItemList/runs', [], $reportsAlone)
            ->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'members.recurringItem.list');

        $listed = $this->callOperation('GET', '/api/v1/recurringItems?limit=200', null, $noAccounts)->assertStatus(200);
        $this->assertStringNotContainsString($name, (string) $listed->getContent());
        $response = $this->runReport([], $noAccounts);
        $this->assertNotContains($name, array_column($this->rows($response), 'holder'), 'A row of a holder whose account the caller may not see is left out.');
        $this->assertStringNotContainsString($name, (string) $response->getContent());
        $this->callOperation('GET', '/api/v1/recurringItems?itemId='.$item->public_id, null, $noAccounts)->assertStatus(403);
        $this->callOperation('POST', '/api/v1/reports/recurringItemList/runs', ['parameters' => ['itemId' => $item->public_id]], $noAccounts)
            ->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'members.membership.view');
    }

    public function test_amount_is_totaled_each_currency_apart(): void
    {
        $item = $this->items->item(numbered: false);
        $yearly = $this->items->term($item, PlanTerm::Yearly);
        $other = $yearly->price_currency === 'EUR' ? 'CAD' : 'EUR';
        $monthly = DB::transaction(static function () use ($item, $other): ItemPrice {
            $price = new ItemPrice(['item_id' => $item->id, 'term' => ItemPriceTerm::Monthly, 'price_amount' => 700, 'price_currency' => $other, 'offered' => true]);
            $price->save();

            return $price;
        });
        $this->holdings->brought($this->people->person(), $yearly, null);
        $this->holdings->brought($this->people->person(), $yearly, null);
        $this->holdings->brought($this->people->person(), $monthly, null);
        [, $admin] = $this->signedIn(self::READS_ALL);

        $totals = array_values(array_filter((array) $this->runReport(['itemId' => $item->public_id], $admin)->json('result.totals'), static fn (array $total): bool => $total['column'] === 'amount'));
        $expected = [[$yearly->price_currency, 12000], [$other, 700]];
        usort($expected, static fn (array $a, array $b): int => strcmp($a[0], $b[0]));
        $this->assertSame($expected, array_map(static fn (array $total): array => [$total['currency'], $total['value']], $totals));
    }

    public function test_a_run_costs_the_same_statements_for_one_holding_as_for_fifty_one(): void
    {
        $item = $this->items->item(numbered: false);
        $term = $this->items->term($item, PlanTerm::Yearly);
        $definition = $this->app->make(ReportDefinitions::class)->find('recurringItemList');
        $this->assertNotNull($definition);
        $days = $this->app->make(MembershipDays::class);
        $this->holdings->brought($this->people->person(), $term, null);
        $query = static fn (): ReportQuery => new ReportQuery($days->today(), $days->today(), $days->now(), ['itemId' => $item->public_id]);
        // A first run reads once whether the included units' table is there, which the reader keeps.
        $definition->rows($query(), 10_000);
        $before = $this->queriesOf(static fn (): array => $definition->rows($query(), 10_000));
        foreach (range(1, self::MORE_HOLDINGS) as $ignored) {
            $this->holdings->brought($this->people->person(), $term, null);
        }
        $rows = [];
        $after = $this->queriesOf(static function () use ($definition, $query, &$rows): array {
            return $rows = $definition->rows($query(), 10_000);
        });

        $this->assertCount(self::MORE_HOLDINGS + 1, $rows);
        $this->assertSame($before, $after, 'Fifty more holdings take no read of their own.');
        $this->assertCount(4, $definition->rows($query(), 3), 'A run gives its limit and one row past it.');
    }

    /**
     * Call an operation, as the base class does, forgetting the list's form request after it.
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
        $this->app->forgetInstance(ListRecurringItemsRequest::class);

        return $response;
    }

    /**
     * The name of a holding's holder, as a row shows it.
     *
     * @param  RecurringItem  $holding  The holding.
     */
    private function holderName(RecurringItem $holding): string
    {
        return (string) $this->stored(Person::class)->whereKey($holding->holder_person_id)->value('display_name');
    }

    /**
     * Run the report for today with some of its filters, answered as declared.
     *
     * @param  array<string, string>  $filters  The list's filters, by name.
     * @param  array<string, string>  $headers  Who runs it.
     * @return TestResponse<Response>
     */
    private function runReport(array $filters, array $headers): TestResponse
    {
        $response = $this->callOperation('POST', '/api/v1/reports/recurringItemList/runs', $filters === [] ? [] : ['parameters' => $filters], $headers)->assertStatus(202);
        $this->assertAnswersAsDeclared($response);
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

    /**
     * How many statements a piece of work sends to the database.
     *
     * @param  \Closure(): mixed  $work  The work.
     */
    private function queriesOf(\Closure $work): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $work();
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    }
}
