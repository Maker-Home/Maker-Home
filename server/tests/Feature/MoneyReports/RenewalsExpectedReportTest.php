<?php

declare(strict_types=1);

namespace Tests\Feature\MoneyReports;

use App\Contracts\Capabilities\SubscriptionReport;
use App\Contracts\Capabilities\SubscriptionReports;
use App\Contracts\Memberships\MembershipStandings;
use App\Enums\Catalogue\Permission;
use App\Enums\Integrations\SubscriptionReportType;
use App\Enums\Memberships\PlanTerm;
use App\Jobs\Reports\RunHeavyReport;
use App\Models\Memberships\Membership;
use App\Models\Memberships\Plan;
use App\Models\People\Person;
use App\Models\Reports\Export;
use App\Services\Billing\RenewalsByInvoice;
use App\Services\Memberships\PlanService;
use App\Services\People\SignInAddressService;
use App\Services\Reports\Money\RenewalsExpectedReport;
use App\Services\Reports\ReportDefinitions;
use App\Support\Memberships\Money;
use App\Support\Memberships\NewPlan;
use App\Support\Refusal;
use App\Support\Reports\ReportQuery;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Billing\BillingTestCase;
use Tests\Feature\Billing\MembershipTermDays;
use Tests\Support\FakeActorContext;
use Tests\Support\Files\LocalStorageInTest;

/**
 * The report of renewals expected in the coming weeks (docs/design.md REP-4, REP-1, REP-7, PAY-33), with
 * the clock stopped: its rows are the list of renewals expected for the same days, payer for payer; it
 * looks from 1 to 13 weeks ahead, 4 where none is asked, and refuses any other; a held renewal is listed
 * with its reasons and left out of the total; an item in another currency than the organization's is listed
 * and left out of the total; a renewal by invoice is marked; the list totals are added
 * up by currency; it is refused without the list's permission, and a payer a reader may not be given is in
 * no row and no total; its export names payers and asks the permission to export personal data; and it is
 * heavy, run by the worker, and reads the renewals once for a run's rows and totals. Each row is found by
 * its payer, since the run's database keeps what other tests left.
 *
 * Its tests that take seconds are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
final class RenewalsExpectedReportTest extends BillingTestCase
{
    use LocalStorageInTest;

    /** The permissions of a reader who sees every payer and their money. */
    private const array READER = [Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::MoneyBillingRunView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::MoneyAccountView];

    public function test_the_catalogue_holds_it_with_the_permission_of_the_list_it_reads(): void
    {
        $definition = $this->app->make(ReportDefinitions::class)->find('renewalsExpected');

        $this->assertInstanceOf(RenewalsExpectedReport::class, $definition);
        $this->assertSame([[Permission::MoneyBillingRunView], true, true], [$definition->permissions(), $definition->holdsPersonalData(), $definition->isHeavy()]);
    }

    #[Group('slow')]
    public function test_its_rows_are_the_renewals_the_list_gives_for_the_same_days_payer_for_payer(): void
    {
        $today = $this->billingToday();
        [$held] = $this->heldByLegacySubscription($this->namedPayer('Quillon'), $today);
        $byInvoice = $this->renewing($this->namedPayer('Brackett'), MembershipTermDays::after($today, 10));
        $this->app->make(RenewalsByInvoice::class)->change($byInvoice, true);
        $this->renewing($this->namedPayer('Fenwright'), MembershipTermDays::after($today, 3));
        [, $as] = $this->signedIn(self::READER);

        $listed = $this->callOperation('GET', '/api/v1/upcomingRenewals?from='.$today.'&until='.MembershipTermDays::after($today, 13 * 7 - 1), headers: $as)->assertStatus(200)->json('items');
        $this->assertIsArray($listed);
        $expected = array_map(static fn (array $item): array => [
            $item['dueOn'],
            $item['payer']['id'],
            $item['payer']['name'],
            // The report marks a thing a free month covers, which the run's database may hold from what other tests left.
            implode(', ', array_map(static fn (array $thing): string => $thing['freeMonth'] === true ? $thing['words'].' (free month)' : $thing['words'], $item['things'])),
            in_array(true, array_column($item['things'], 'renewsByInvoice'), true),
            $item['listTotal']['amount'],
        ], $listed);

        $response = $this->ran(['parameters' => ['weeks' => '13']], $as);
        $this->assertAnswersAsDeclared($response);
        $rows = $this->rowsOf($response);
        $this->assertSame($expected, array_map(static fn (array $row): array => [$row['dueOn'], $row['personId'], $row['payer'], $row['things'], $row['byInvoice'], $row['listTotal']], $rows));

        $invoiced = $this->rowOf($rows, $byInvoice->payer_person_id);
        $this->assertSame([true, ''], [$invoiced['byInvoice'], $invoiced['held']], 'A renewal by invoice is marked.');
        $heldRow = $this->rowOf($rows, $held->payer_person_id);
        $this->assertSame(['A subscription at the payment company still pays for it', 0], [$heldRow['held'], $heldRow['listTotal']], 'A held renewal is listed with its reasons and left out of its total.');

        $totals = array_column((array) $response->json('result.totals'), 'value', 'column');
        $this->assertSame(array_sum(array_column($rows, 'listTotal')), $totals['listTotal'], 'The list totals are added up by currency, a held renewal left out.');
    }

    #[Group('slow')]
    public function test_an_item_in_another_currency_than_the_organizations_is_listed_and_left_out_of_the_total(): void
    {
        $today = $this->billingToday();
        $due = MembershipTermDays::after($today, 5);
        $payer = $this->namedPayer('Ostrander');
        $this->renewing($payer, $due);
        $otherPlan = $this->app->make(PlanService::class)->create(new NewPlan(
            name: 'Sample Plan '.$this->ids->next()->value,
            price: new Money(4000, 'EUR'),
            term: PlanTerm::Monthly,
            peopleCovered: 1,
            gracePeriodSeconds: 7 * Plan::SECONDS_A_DAY,
            needsApproval: false,
            publicCanBuy: true,
        ));
        $this->assertInstanceOf(Plan::class, $otherPlan);
        $this->paidMembership($payer, $otherPlan, MembershipTermDays::monthBefore($due), MembershipTermDays::after($due, -1));
        [, $as] = $this->signedIn(self::READER);

        $listed = $this->callOperation('GET', '/api/v1/upcomingRenewals?from='.$due.'&until='.$due, headers: $as)->assertStatus(200)->json('items');
        $this->assertIsArray($listed);
        $mine = array_values(array_filter($listed, fn (array $item): bool => $item['payer']['id'] === $this->publicIdOf($payer->id)));
        $this->assertCount(1, $mine);
        $this->assertCount(2, $mine[0]['things'], 'Both items are listed.');
        $this->assertSame([2500, self::CURRENCY], [$mine[0]['listTotal']['amount'], $mine[0]['listTotal']['currency']], 'The total is the organization\'s currency alone.');

        $row = $this->rowOf($this->rowsOf($this->ran(['parameters' => ['weeks' => '1']], $as)), $payer->id);
        $this->assertSame(2500, $row['listTotal']);
    }

    #[Group('slow')]
    public function test_it_looks_one_to_thirteen_weeks_ahead_four_where_none_is_asked_and_refuses_any_other(): void
    {
        $today = $this->billingToday();
        $soon = $this->renewing($this->namedPayer('Soonfield'), MembershipTermDays::after($today, 3));
        $fourth = $this->renewing($this->namedPayer('Fourthwell'), MembershipTermDays::after($today, 27));
        $fifth = $this->renewing($this->namedPayer('Fifthmoor'), MembershipTermDays::after($today, 28));
        [, $as] = $this->signedIn(self::READER);
        $ours = [$soon->payer_person_id, $fourth->payer_person_id, $fifth->payer_person_id];
        $found = fn (array $body): array => array_values(array_intersect(array_column($this->rowsOf($this->ran($body, $as)), 'personId'), array_map($this->publicIdOf(...), $ours)));

        $this->assertSame([$this->publicIdOf($soon->payer_person_id)], $found(['parameters' => ['weeks' => '1']]));
        $this->assertSame(array_map($this->publicIdOf(...), [$soon->payer_person_id, $fourth->payer_person_id]), $found([]), 'Four weeks end on the 27th day after today.');
        $this->assertSame(array_map($this->publicIdOf(...), $ours), $found(['parameters' => ['weeks' => '13']]));
        foreach (['0', '14', 'four'] as $weeks) {
            $this->runReport(['parameters' => ['weeks' => $weeks]], $as)->assertStatus(400)->assertJsonPath('error.code', 'malformed');
        }
        $this->runReport(['on' => $today], $as)->assertStatus(400)->assertJsonPath('error.code', 'malformed');
    }

    #[Group('slow')]
    public function test_it_is_refused_without_the_lists_permission_and_keeps_a_payer_from_a_reader_not_given_their_name(): void
    {
        $today = $this->billingToday();
        $renewing = $this->renewing($this->namedPayer('Hollowmere'), MembershipTermDays::after($today, 3));
        $payer = $this->stored(Person::class)->findOrFail($renewing->payer_person_id);

        [, $without] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $this->runReport([], $without)->assertStatus(403)->assertJsonPath('error.permission', Permission::MoneyBillingRunView->value);

        [, $blind] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::MoneyBillingRunView]);
        $response = $this->ran([], $blind);
        $this->assertNotContains($payer->public_id, array_column($this->rowsOf($response), 'personId'));
        $this->assertStringNotContainsString($payer->display_name, (string) $response->getContent());
        $this->assertNotContains('listTotal', array_column((array) $response->json('result.totals'), 'column'), 'A total over a row the reader is not given is withheld.');

        [, $sees] = $this->signedIn(self::READER);
        $this->assertSame($payer->display_name, $this->rowOf($this->rowsOf($this->ran([], $sees)), $payer->id)['payer']);
    }

    #[Group('slow')]
    public function test_a_run_reads_the_renewals_once_for_its_rows_and_its_totals_and_the_next_run_reads_them_again(): void
    {
        $today = $this->billingToday();
        $this->renewing($this->namedPayer('Onceford'), MembershipTermDays::after($today, 3));
        $report = $this->app->make(RenewalsExpectedReport::class);
        $query = new ReportQuery($today, $today, CarbonImmutable::now()->toDateTimeImmutable());

        $this->assertGreaterThan(0, $this->statementsOf(static fn (): array => $report->rows($query, 1000)));
        $this->assertSame(0, $this->statementsOf(static fn (): array => $report->moneyTotals($query)), 'The totals of the run use the renewals its rows read.');
        $next = new ReportQuery($today, $today, CarbonImmutable::now()->toDateTimeImmutable());
        $this->assertGreaterThan(0, $this->statementsOf(static fn (): array => $report->moneyTotals($next)), 'The next run reads them again.');
    }

    /**
     * A payer with a saved card at the fake company, named with words no sample uses.
     *
     * @param  string  $word  Their family name.
     */
    private function namedPayer(string $word): Person
    {
        $payer = $this->people->person(name: 'Renewal '.$word.' '.$this->ids->next()->value);
        $this->savedFake($payer, $this->plugin, 'succeeded');

        return $payer;
    }

    /**
     * A monthly membership whose next term starts on a day.
     *
     * @param  Person  $payer  Who holds it and pays.
     * @param  string  $due  The day it renews, `Y-m-d`.
     */
    private function renewing(Person $payer, string $due): Membership
    {
        return $this->paidMembership($payer, $this->planOf(), MembershipTermDays::monthBefore($due), MembershipTermDays::after($due, -1));
    }

    /**
     * A membership whose renewal a subscription at the payment company holds, its last term paid by the
     * subscription, and the day it would renew.
     *
     * @param  Person  $payer  Who holds it and pays.
     * @param  string  $today  Today, `Y-m-d`.
     * @return array{0: Membership, 1: string}
     */
    private function heldByLegacySubscription(Person $payer, string $today): array
    {
        $this->onDay($today);
        $email = 'held-'.$this->ids->next()->value.'@example.org';
        $this->actors->actingAs(FakeActorContext::person(), fn (): mixed => DB::transaction(fn (): mixed => $this->app->make(SignInAddressService::class)->changeOwn($payer, $email)));
        $membership = $this->paidMembership($payer, $this->planOf(), MembershipTermDays::monthBefore($today), MembershipTermDays::after($today, -1));
        $this->assertTrue($this->actors->actingAs(FakeActorContext::job('queuedJob:workIncomingWebhooks'), fn (): true|Refusal => DB::transaction(fn (): true|Refusal => $this->app->make(SubscriptionReports::class)->record(
            $this->plugin,
            new SubscriptionReport(SubscriptionReportType::PaymentReceived, 'I-HELD-'.$this->ids->next()->value, CarbonImmutable::now()->toDateTimeImmutable(), 'PAY-HELD-'.$this->ids->next()->value, 'Completed', new Money(2500, self::CURRENCY), 1, $email),
        ))));
        $paidThrough = (string) $this->app->make(MembershipStandings::class)->factsOf([$membership])[$membership->id]->paidThrough();

        return [$membership, MembershipTermDays::after($paidThrough, 1)];
    }

    /**
     * Run the report.
     *
     * @param  array<string, mixed>  $body  The run's body.
     * @param  array<string, string>  $headers  Who runs it.
     * @return TestResponse<Response>
     */
    private function runReport(array $body, array $headers): TestResponse
    {
        return $this->callOperation('POST', '/api/v1/reports/renewalsExpected/runs', $body, $headers);
    }

    /**
     * Run the report, which is heavy, through the worker's job, and read the run when it is done.
     *
     * @param  array<string, mixed>  $body  The run's body.
     * @param  array<string, string>  $headers  Who runs it.
     * @return TestResponse<Response>
     */
    private function ran(array $body, array $headers): TestResponse
    {
        $started = $this->runReport($body, $headers)->assertStatus(202);
        $this->assertAnswersAsDeclared($started);
        $this->assertSame('waiting', $started->json('state'), 'It is heavy.');
        $runId = (string) $started->json('id');
        $this->app->call([new RunHeavyReport($runId, 100), 'handle']);
        $read = $this->callOperation('GET', '/api/v1/reportRuns/'.$runId, null, $headers)->assertStatus(200);
        $this->assertSame('done', $read->json('state'));

        return $read;
    }

    /**
     * A run's rows, each its cells by column with the row's person.
     *
     * @param  TestResponse<Response>  $response  The run.
     * @return list<array<string, mixed>>
     */
    private function rowsOf(TestResponse $response): array
    {
        return array_map(static fn (array $row): array => ['personId' => $row['personId'], ...array_column((array) $row['cells'], 'value', 'column')], array_values((array) $response->json('result.rows')));
    }

    /**
     * The one row of a payer, by the payer's row key.
     *
     * @param  list<array<string, mixed>>  $rows  The rows.
     * @param  int  $payerKey  The payer's row key.
     * @return array<string, mixed>
     */
    private function rowOf(array $rows, int $payerKey): array
    {
        $mine = array_values(array_filter($rows, fn (array $row): bool => $row['personId'] === $this->publicIdOf($payerKey)));
        $this->assertCount(1, $mine);

        return $mine[0];
    }

    /**
     * A person's public id, by their row key.
     *
     * @param  int  $key  The row key.
     */
    private function publicIdOf(int $key): string
    {
        return (string) $this->stored(Person::class)->whereKey($key)->value('public_id');
    }

    /**
     * How many statements something sends to the database.
     *
     * @param  \Closure(): mixed  $work  The work.
     */
    private function statementsOf(\Closure $work): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $work();
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    }
}
