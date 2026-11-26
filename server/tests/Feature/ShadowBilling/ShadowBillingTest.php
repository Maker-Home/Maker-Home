<?php

declare(strict_types=1);

namespace Tests\Feature\ShadowBilling;

use App\Contracts\NamedLock;
use App\Enums\Catalogue\Permission;
use App\Enums\Imports\ImportRunState;
use App\Enums\Integrations\PluginState;
use App\Enums\Ledger\RenewalHoldReason;
use App\Enums\Memberships\MembershipBiller;
use App\Enums\Memberships\PlanTerm;
use App\Jobs\ShadowBilling\WorkShadowBilling;
use App\Models\LegacySubscriptions\LegacySubscription;
use App\Models\Memberships\Membership;
use App\Models\People\Person;
use App\Services\Billing\BillingSchedule;
use App\Services\Imports\ImportEngine;
use App\Services\Integrations\PluginFolders;
use App\Services\Integrations\PluginRegistry;
use App\Services\LegacySubscriptions\LegacySubscriptions;
use App\Services\Memberships\MembershipDays;
use App\Services\ShadowBilling\ShadowBillingReport;
use App\Services\ShadowBilling\ShadowComparison;
use App\Services\ShadowBilling\SourceTaxReport;
use App\Support\Billing\BillingDay;
use App\Support\Imports\ImportRunRecord;
use App\Support\Imports\ReadPause;
use App\Support\Ledger\DueItem;
use App\Support\Memberships\Money;
use App\Support\Reports\ReportQuery;
use App\Support\Reports\ReportRowValues;
use App\Support\Seams\RenewalHolds;
use App\Support\ShadowBilling\ComparedCharge;
use Carbon\CarbonImmutable;
use Database\Fixtures\ItemFixture;
use Database\Fixtures\RecurringItemFixture;
use Database\Fixtures\ShadowBillingFixture;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\LoggerInterface;
use Tests\Feature\Billing\BillingTestCase;
use Tests\Feature\Billing\MembershipTermDays;
use Tests\Support\FakeActorContext;
use Tests\Support\Imports\HeldImportSource;
use Tests\Support\Imports\HeldRecords;
use Tests\Support\Imports\RecordingReadPause;
use Tests\Support\Lists\OrganizationDays;

/**
 * Shadow billing through its job, its list and its two reports (docs/design.md MIG-15, MIG-40), with the
 * clock moved and never waited for: a month of days writes one shadow charge a term, on the day it fell
 * due, and a second run writes nothing; each difference is found, and a charge that agrees has none; a
 * membership under a renewal hold and a service holding write no charge; and nothing is invoiced, charged,
 * queued or announced. Each test looks only at its own payers, since the run's tables keep what every
 * earlier test made.
 *
 * Its tests that take seconds are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
final class ShadowBillingTest extends BillingTestCase
{
    /** The tables a run of shadow billing must leave as they were. */
    private const array UNTOUCHED = ['invoices', 'invoice_lines', 'invoice_line_taxes', 'payments', 'payment_allocations', 'credits', 'charges', 'jobs', 'hook_outbox', 'billing_run_rows'];

    private ShadowBillingFixture $shadow;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->shadow = $this->app->make(ShadowBillingFixture::class);
    }

    #[Group('slow')]
    public function test_a_month_of_days_writes_one_charge_a_term_on_the_day_it_fell_due_and_a_second_run_writes_nothing(): void
    {
        $today = $this->billingToday();
        $billingDay = new BillingDay($today);
        [$payer, $membership] = $this->sourceMember();
        $next = $billingDay->monthsAfter($today, 1);

        for ($day = $today; $day <= $next; $day = MembershipTermDays::after($day, 1)) {
            $this->onDay($day);
            $this->runJob();
            if ($day === $today || $day === $next) {
                $this->shadow->sourceRenewal($payer, $day, 2500, paid: true);
                $this->shadow->renewedAtSource($membership, $day, MembershipTermDays::lastOf($billingDay, $day));
            }
        }
        $this->runJob();

        $rows = $this->rowsOf($membership);
        $this->assertSame([[$today, 2500, 0, 2500, $payer->id], [$next, 2500, 0, 2500, $payer->id]], array_map(static fn (array $row): array => [$row['on_day'], (int) $row['before_tax'], (int) $row['tax'], (int) $row['total'], (int) $row['payer_person_id']], $rows));
        $items = $this->listed($payer);
        $this->assertSame([[$next, [], 2500, 'USD'], [$today, [], 2500, 'USD']], array_map(static fn (array $item): array => [$item['onDay'], $item['differences'], $item['charged']['total']['amount'], $item['expected']['total']['currency']], $items), 'Each term agrees with the renewal the source raised the same day, newest first.');
        $this->assertSame([$membership->public_id, $payer->public_id, 2500], [$items[0]['membershipId'], $items[0]['payer']['id'], $items[0]['charged']['paid']['amount']]);
    }

    #[Group('slow')]
    public function test_each_difference_is_found_and_a_charge_that_agrees_has_none(): void
    {
        $today = $this->billingToday();
        [$agrees] = $this->sourceMember();
        [$amount] = $this->sourceMember(2500);
        [$taxed] = $this->sourceMember();
        [$late] = $this->sourceMember();
        [$missing] = $this->sourceMember();
        $unexpected = $this->payer(null);
        $this->shadow->sourceMembership($unexpected, $this->planOf(), $today, MembershipTermDays::after($today, 20));

        $this->runJob();
        $this->shadow->sourceRenewal($agrees, $today, 2500);
        $this->shadow->sourceRenewal($amount, $today, 3000);
        $this->shadow->sourceRenewal($taxed, $today, 2500, [['Sales tax', 75000, 188]]);
        $this->shadow->sourceRenewal($late, MembershipTermDays::after($today, 3), 2500);
        $this->shadow->sourceRenewal($unexpected, $today, 2500);

        // Read through the service: a route keeps the controller it first made, with the plugins of that moment.
        $this->assertSame([[]], array_map(static fn (ComparedCharge $charge): array => $charge->differences, array_values(array_filter($this->app->make(ShadowComparison::class)->compare(), static fn (ComparedCharge $charge): bool => $charge->payerKey === $missing->id))), 'A charge is not judged missing before a whole import has run after its day.');
        $this->onDay(MembershipTermDays::after($today, 4));
        $this->wholeImportRun();

        $this->assertSame([], $this->listed($agrees)[0]['differences']);
        $this->assertSame(['amount'], $this->listed($amount)[0]['differences']);
        $taxRow = $this->listed($taxed)[0];
        $this->assertSame([['tax'], 0, 188, 2688], [$taxRow['differences'], $taxRow['expected']['tax']['amount'], $taxRow['charged']['tax']['amount'], $taxRow['charged']['total']['amount']]);
        $lateRow = $this->listed($late)[0];
        $this->assertSame([['day'], $today, MembershipTermDays::after($today, 3)], [$lateRow['differences'], $lateRow['onDay'], $lateRow['charged']['raisedOn']]);
        $this->assertSame([['notCharged'], null], [$this->listed($missing)[0]['differences'], $this->listed($missing)[0]['charged']]);
        $notExpected = $this->listed($unexpected);
        $this->assertSame([[['notExpected'], null, null, null, $today]], array_map(static fn (array $item): array => [$item['differences'], $item['id'], $item['membershipId'], $item['expected'], $item['onDay']], $notExpected));

        [, $as] = $this->signedIn([Permission::MoneyBillerSwitchView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::MoneyAccountView]);
        $only = $this->callOperation('GET', '/api/v1/shadowCharges?differences=tax,day&from='.$today.'&until='.MembershipTermDays::after($today, 3), headers: $as)->assertStatus(200)->json('items');
        $this->assertIsArray($only);
        $ids = array_column(array_column($only, 'payer'), 'id');
        $this->assertContains($taxed->public_id, $ids);
        $this->assertContains($late->public_id, $ids);
        $this->assertNotContains($amount->public_id, $ids, 'A filter by difference keeps only the rows that show one.');
        $days = $this->app->make(OrganizationDays::class);
        $lastWeek = $this->callOperation('GET', '/api/v1/shadowCharges?differences=tax,day&datePreset=last7Days', headers: $as)->assertStatus(200)->json('items');
        $this->assertSame($this->callOperation('GET', '/api/v1/shadowCharges?differences=tax,day&from='.$days->day(-6).'&until='.$days->day(), headers: $as)->assertStatus(200)->json('items'), $lastWeek, 'A preset keeps what its two days keep.');
        $this->assertContains($taxed->public_id, array_column(array_column((array) $lastWeek, 'payer'), 'id'));

        $quarterStart = CarbonImmutable::parse($today)->firstOfQuarter();
        $this->onDay($quarterStart->addMonthsNoOverflow(3)->format('Y-m-d'));
        [, $as] = $this->signedIn([Permission::MoneyBillerSwitchView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::MoneyAccountView]);
        $lastQuarter = $this->callOperation('GET', '/api/v1/shadowCharges?differences=tax,day&datePreset=lastQuarter', headers: $as)->assertStatus(200)->json('items');
        $this->assertSame($this->callOperation('GET', '/api/v1/shadowCharges?differences=tax,day&from='.$quarterStart->format('Y-m-d').'&until='.$quarterStart->addMonthsNoOverflow(3)->subDay()->format('Y-m-d'), headers: $as)->assertStatus(200)->json('items'), $lastQuarter, 'The quarter before keeps what its two days keep.');
        $this->assertContains($taxed->public_id, array_column(array_column((array) $lastQuarter, 'payer'), 'id'));
    }

    public function test_a_membership_under_a_renewal_hold_and_a_service_holding_write_no_charge(): void
    {
        $today = $this->billingToday();
        [$held, $heldMembership] = $this->sourceMember();
        [$withTote, $membership] = $this->sourceMember();
        $items = $this->app->make(ItemFixture::class);
        $item = $items->item(monthly: 700);
        $holding = $this->app->make(RecurringItemFixture::class)->brought($withTote, $items->term($item, PlanTerm::Monthly), $items->unit($item), -1);
        $pluginKey = $this->plugin->recordId;
        $this->assertNotNull($pluginKey);
        $this->actors->actingAs(FakeActorContext::person(), fn (): mixed => DB::transaction(function () use ($pluginKey, $held, $heldMembership): LegacySubscription {
            $this->assertTrue($this->app->make(NamedLock::class)->takeForTransaction(LegacySubscriptions::personLock($held->id), 0));

            return $this->app->make(LegacySubscriptions::class)->recordFromImport($pluginKey, $held, $heldMembership, 'sub-'.$this->ids->next()->value, null);
        }));
        $this->assertSame([RenewalHoldReason::LegacySubscription], $this->app->make(RenewalHolds::class)->heldFor($heldMembership, $today), 'The subscription holds the membership.');
        $this->shadow->sourceRenewal($held, $today, 2500);

        $this->runJob();

        $this->assertSame([], $this->rowsOf($heldMembership), 'A membership a legacy subscription holds is compared by its own rows alone.');
        $this->assertSame([], $this->listed($held), 'Its renewal at the source is not a renewal nothing expected.');
        $this->assertSame(1, DB::table('shadow_charges')->where('payer_person_id', $withTote->id)->count(), 'Only the membership is written, never the holding.');
        $this->assertCount(1, $this->rowsOf($membership));
        $due = $this->app->make(BillingSchedule::class)->itemsDue($withTote->public_id, $today, MembershipBiller::ImportSource);
        $this->assertContains($holding->public_id, array_map(static fn (DueItem $item): string => $item->forId, $due), 'The holding was due, and asked about.');
    }

    public function test_shadow_billing_charges_nothing_invoices_nothing_and_writes_nothing_to_the_ledger(): void
    {
        $today = $this->billingToday();
        $payer = $this->payer();
        $membership = $this->shadow->sourceMembership($payer, $this->planOf(), MembershipTermDays::monthBefore($today), MembershipTermDays::after($today, -1));
        $before = $this->counts();

        $this->runJob();
        $this->runJob();

        $this->assertCount(1, $this->rowsOf($membership), 'It found the term due, with a saved card ready to be charged.');
        $this->assertSame($before, $this->counts(), 'No invoice, no line, no payment, no charge, no job, no hook and no billing run.');
    }

    public function test_the_list_gives_a_row_only_to_a_caller_who_may_see_its_payer_s_name_and_money_and_refuses_what_it_does_not_declare(): void
    {
        $today = $this->billingToday();
        [$payer] = $this->sourceMember();
        $this->runJob();
        [, $unnamed] = $this->signedIn([Permission::MoneyBillerSwitchView]);
        [, $none] = $this->signedIn([Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);

        $this->assertSame([], $this->callOperation('GET', '/api/v1/shadowCharges?personId='.$payer->public_id, headers: $unnamed)->assertStatus(200)->json('items'));
        $this->callOperation('GET', '/api/v1/shadowCharges', headers: $none)->assertStatus(403)->assertJsonPath('error.permission', 'money.billerSwitch.view');
        [, $as] = $this->signedIn([Permission::MoneyBillerSwitchView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::MoneyAccountView]);
        $this->callOperation('GET', '/api/v1/shadowCharges?personId='.$payer->public_id, headers: $as)->assertStatus(200)->assertHeader('Cache-Control', 'no-store')->assertJsonCount(1, 'items');
        $this->callOperation('GET', '/api/v1/shadowCharges?personId='.$this->unknownId()->value, headers: $as)->assertStatus(200)->assertJsonCount(0, 'items');
        $this->callOperation('GET', '/api/v1/shadowCharges?type=amount', headers: $as)->assertStatus(400)->assertJsonPath('error.code', 'malformed');
        $this->callOperation('GET', '/api/v1/shadowCharges?differences=amount,later', headers: $as)->assertStatus(400)->assertJsonPath('error.code', 'malformed');
        $this->callOperation('GET', '/api/v1/shadowCharges?from='.MembershipTermDays::after($today, 1).'&until='.$today.'', headers: $as)->assertStatus(400)->assertJsonPath('error.code', 'malformed');
        $this->callOperation('GET', '/api/v1/shadowCharges?cursor=notOurs', headers: $as)->assertStatus(400)->assertJsonPath('error.code', 'malformed');
    }

    public function test_the_list_is_paged_newest_first_by_a_cursor(): void
    {
        $today = $this->billingToday();
        [$payer, $membership] = $this->sourceMember();
        $billingDay = new BillingDay($today);
        $this->runJob();
        $this->shadow->renewedAtSource($membership, $today, MembershipTermDays::lastOf($billingDay, $today));
        $next = $billingDay->monthsAfter($today, 1);
        $this->onDay($next);
        $this->runJob();
        [, $as] = $this->signedIn([Permission::MoneyBillerSwitchView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::MoneyAccountView]);

        $first = $this->callOperation('GET', '/api/v1/shadowCharges?limit=1&personId='.$payer->public_id, headers: $as)->assertStatus(200);
        $this->assertSame($next, $first->json('items.0.onDay'));
        $cursor = $first->json('nextCursor');
        $this->assertIsString($cursor);
        $second = $this->callOperation('GET', '/api/v1/shadowCharges?limit=1&personId='.$payer->public_id.'&cursor='.$cursor, headers: $as)->assertStatus(200);
        $this->assertSame([$today, null], [$second->json('items.0.onDay'), $second->json('nextCursor')]);
    }

    public function test_the_list_for_a_caller_who_sees_some_payers_gives_theirs_alone_at_a_cost_that_does_not_grow_with_the_others(): void
    {
        $this->billingToday();
        [$own] = $this->sourceMember();
        $this->sourceMember();
        $this->runJob();
        [, $as] = $this->signedIn([Permission::MoneyBillerSwitchView], person: $own);
        $page = fn (): TestResponse => $this->callOperation('GET', '/api/v1/shadowCharges?limit=1', headers: $as)->assertStatus(200);
        $page();
        $few = $this->statementsOf($page);
        $this->sourceMember();
        $this->sourceMember();
        $this->runJob();

        $first = $page()->assertJsonCount(1, 'items');
        $this->assertSame([$own->public_id, null], [$first->json('items.0.payer.id'), $first->json('nextCursor')], 'The caller\'s own charge alone, on one page with no cursor past it.');
        $this->assertSame($few, $this->statementsOf($page), 'Two more payers hidden from the caller cost the page nothing more: whom it shows is asked once for every payer.');
        $this->assertSame([$own->public_id], array_map(static fn (array $row): mixed => $row['payer']['id'] ?? null, $this->walkedWithTotal('/api/v1/shadowCharges', $as)), 'The total counts the caller\'s own charge alone, not the hidden payers\'.');
    }

    public function test_the_two_reports_count_what_was_expected_and_charged_by_day_and_what_the_source_taxes(): void
    {
        $today = $this->billingToday();
        [$payer] = $this->sourceMember();
        $this->runJob();
        $this->shadow->sourceRenewal($payer, $today, 2500, [['County tax', 15000, 375]]);
        $query = new ReportQuery($today, $today, CarbonImmutable::now()->toDateTimeImmutable());

        // The report gives a row for each day and currency, and another test of the run may have left charges in another.
        $byDay = array_values(array_filter($this->app->make(ShadowBillingReport::class)->rows($query, 1000), static fn (ReportRowValues $row): bool => $row->cells['expectedTotal'] instanceof Money && $row->cells['expectedTotal']->currency === 'USD'));
        $this->assertCount(1, $byDay, 'Every charge of the day in the currency is in one row.');
        $cells = $byDay[0]->cells;
        $this->assertSame($today, $cells['day']);
        $this->assertGreaterThanOrEqual(1, $cells['expectedCount']);
        $this->assertGreaterThanOrEqual(1, $cells['chargedCount']);
        $taxes = array_values(array_filter($this->app->make(SourceTaxReport::class)->rows($query, 1000), static fn (ReportRowValues $row): bool => $row->cells['taxName'] === 'County tax'));
        $this->assertSame([['Membership', '1.5%']], array_map(static fn (ReportRowValues $row): array => [$row->cells['lineType'], $row->cells['rate']], $taxes));
        $this->assertGreaterThanOrEqual(375, $this->app->make(SourceTaxReport::class)->moneyTotals($query)['tax'][0]->amount);
    }

    /**
     * A payer with no saved method and a monthly membership the import source bills, whose term falls due
     * today.
     *
     * @param  int  $price  The plan's price, in minor units.
     * @return array{0: Person, 1: Membership}
     */
    private function sourceMember(int $price = 2500): array
    {
        $today = $this->app->make(MembershipDays::class)->today();
        $payer = $this->payer(null);
        $membership = $this->shadow->sourceMembership($payer, $this->planOf(PlanTerm::Monthly, $price), MembershipTermDays::monthBefore($today), MembershipTermDays::after($today, -1));

        return [$payer, $membership];
    }

    /**
     * Run the job as the scheduler does.
     */
    private function runJob(): void
    {
        $this->actors->actingAs(FakeActorContext::job('scheduledJob:'.WorkShadowBilling::key()), fn (): mixed => $this->app->call([new WorkShadowBilling, 'handle']));
    }

    /**
     * A membership's shadow charges, the oldest first.
     *
     * @param  Membership  $membership  The membership.
     * @return list<array<string, mixed>>
     */
    private function rowsOf(Membership $membership): array
    {
        return array_values(array_map(static fn (object $row): array => (array) $row, DB::table('shadow_charges')->where('membership_id', $membership->id)->orderBy('on_day')->get()->all()));
    }

    /**
     * One payer's rows of the list, as an admin who may see them is given them.
     *
     * @param  Person  $payer  The payer.
     * @return list<array<string, mixed>>
     */
    private function listed(Person $payer): array
    {
        [, $as] = $this->signedIn([Permission::MoneyBillerSwitchView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::MoneyAccountView]);
        $items = $this->callOperation('GET', '/api/v1/shadowCharges?personId='.$payer->public_id, headers: $as)->assertStatus(200)->json('items');
        $this->assertIsArray($items);

        return array_values($items);
    }

    /**
     * How many statements a call runs.
     *
     * @param  \Closure(): mixed  $call  The call.
     */
    private function statementsOf(\Closure $call): int
    {
        $count = 0;
        DB::listen(static function () use (&$count): void {
            $count++;
        });
        $call();

        return $count;
    }

    /**
     * How many rows each table that shadow billing must not touch holds.
     *
     * @return array<string, int>
     */
    private function counts(): array
    {
        $counts = [];
        foreach (self::UNTOUCHED as $table) {
            $counts[$table] = DB::table($table)->count();
        }

        return $counts;
    }

    /**
     * A whole import run of a source of this test's own that holds nothing, run now and ended.
     */
    private function wholeImportRun(): void
    {
        $name = $this->folders->place([
            'capability' => 'importSourceInterface',
            'contractVersion' => '1',
            'class' => HeldImportSource::class,
            'abilities' => ['readsPeople', 'readsMemberships'],
            'settings' => [],
            'leastAuthority' => null,
            'webhook' => null,
            'listensTo' => [],
        ]);
        $this->app->instance(PluginFolders::class, new PluginFolders([$this->folders->root, base_path('tests/Support/Integrations/Plugins')], $this->app->make(LoggerInterface::class)));
        $this->app->forgetInstance(PluginRegistry::class);
        $this->app->instance(HeldRecords::class, new HeldRecords);
        $this->app->instance(ReadPause::class, new RecordingReadPause);
        $source = $this->enable($name, PluginState::InUse);
        $run = $this->actors->actingAs(FakeActorContext::person(), fn (): mixed => $this->app->make(ImportEngine::class)->runNow($source, false, null, null));
        $this->assertInstanceOf(ImportRunRecord::class, $run);
        $this->assertSame(ImportRunState::Finished, $run->state, (string) $run->failure);
    }
}
