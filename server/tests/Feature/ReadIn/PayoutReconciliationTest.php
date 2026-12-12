<?php

declare(strict_types=1);

namespace Tests\Feature\ReadIn;

use App\Contracts\ActorContext;
use App\Contracts\Capabilities\ExternalPayment;
use App\Contracts\Capabilities\PaymentReport;
use App\Contracts\Capabilities\PaymentSettlement;
use App\Contracts\Capabilities\SubscriptionReport;
use App\Contracts\Reports\ReportDefinition;
use App\Enums\Catalogue\Permission;
use App\Enums\Integrations\PaymentAbility;
use App\Enums\Integrations\PaymentFailureReason;
use App\Enums\Integrations\PaymentReportType;
use App\Enums\Integrations\PaymentStatus;
use App\Enums\Integrations\SubscriptionReportType;
use App\Enums\Ledger\LedgerPaymentMethod;
use App\Enums\ReadIn\ReadInType;
use App\Models\Ledger\Payment;
use App\Models\LegacySubscriptions\HeldPayment;
use App\Models\Payments\Charge;
use App\Services\Ledger\Ledger;
use App\Services\LegacySubscriptions\LegacySubscriptionPayments;
use App\Services\Memberships\MembershipDays;
use App\Services\ReadIn\ExternalSales;
use App\Services\ReadIn\PayoutReconciliationReport;
use App\Services\ReadIn\Payouts;
use App\Services\ReadIn\ReadInMarks;
use App\Services\ReadIn\ReconciliationDifferencesReport;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Ledger\NewPayment;
use App\Support\Memberships\Money;
use App\Support\Reports\ReportQuery;
use App\Support\Reports\ReportRowValues;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\ApiTestCase;
use Tests\Feature\PaymentReports\PaymentReportsTestCase;
use Tests\Support\FakeActorContext;

/**
 * The reconciliation of payouts with the ledger (docs/design.md PAY-14, REP-1, REP-2, P6, P7): each payout
 * of a period is set beside the payments here for the charges it carried, and each difference is named by
 * its type: a charge that is no payment here, a payment in no payout, a payout whose gross is not the
 * ledger's, a kept report, a report that contradicts a settled charge, payouts not read to the period's
 * end, and a payment plugin that reports no payouts. A run is kept to one plugin when asked, reads only
 * the payouts read by a past period's end, needs the reconciliation's permission, and writes nothing. A
 * charge that is a sale the same plugin read in from the company's own register is a payment here, and a
 * sale read in is never named as not paid out (PAY-61).
 */
final class PayoutReconciliationTest extends PaymentReportsTestCase
{
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::now());
    }

    public function test_a_payout_whose_charges_are_payments_here_matches_the_ledger_with_no_difference(): void
    {
        $paid = $this->paid([1800], manifest: self::payoutsOnly());
        $plugin = $paid['plugin'];
        $this->payout($plugin, 'po-match', 1800, [$this->getProviderReference($paid['charge'])]);
        $this->readUpToDate($plugin);

        $rows = $this->rows(PayoutReconciliationReport::class, $plugin);

        $this->assertCount(1, $rows);
        $cells = $rows[0]->cells;
        $this->assertNull($rows[0]->personId, 'A payout names nobody.');
        $this->assertSame(['po-match', 1, $plugin->name()], [$cells['providerReference'], $cells['charges'], $cells['company']]);
        $this->assertEquals([new Money(1800, 'USD'), new Money(1800, 'USD'), new Money(0, 'USD'), new Money(1800 - 82, 'USD')], [$cells['gross'], $cells['onLedger'], $cells['difference'], $cells['net']]);
        $this->assertSame([], $this->types($this->rows(ReconciliationDifferencesReport::class, $plugin)), 'Nothing differs.');
    }

    public function test_a_charge_that_is_no_payment_here_and_a_gross_the_ledger_does_not_have_are_named(): void
    {
        $paid = $this->paid([1800], manifest: self::payoutsOnly());
        $plugin = $paid['plugin'];
        $this->payout($plugin, 'po-more', 2300, [$this->getProviderReference($paid['charge']), 'fake-ch-taken-elsewhere']);
        $this->readUpToDate($plugin);

        $row = $this->rows(PayoutReconciliationReport::class, $plugin)[0]->cells;
        $differences = $this->rows(ReconciliationDifferencesReport::class, $plugin);

        $this->assertEquals([new Money(2300, 'USD'), new Money(1800, 'USD'), new Money(500, 'USD')], [$row['gross'], $row['onLedger'], $row['difference']]);
        $this->assertSame(['amountDiffers', 'notOnLedger'], $this->types($differences));
        $this->assertSame('po-more', $differences[0]->cells['providerReference']);
        $this->assertEquals([new Money(1800, 'USD'), new Money(2300, 'USD')], [$differences[0]->cells['ledgerAmount'], $differences[0]->cells['reportedAmount']]);
        $this->assertSame('fake-ch-taken-elsewhere', $differences[1]->cells['providerReference']);
    }

    public function test_a_payment_in_no_payout_read_so_far_is_named_with_its_payer(): void
    {
        $paid = $this->paid([1800], manifest: self::payoutsOnly());
        $this->readUpToDate($paid['plugin']);

        $differences = $this->rows(ReconciliationDifferencesReport::class, $paid['plugin']);

        $this->assertSame(['notPaidOut'], $this->types($differences));
        $this->assertSame($paid['payer']->public_id, $differences[0]->personId?->value);
        $this->assertSame([$paid['payment']->public_id, $paid['payer']->display_name, $this->getProviderReference($paid['charge'])], [$differences[0]->cells['payment'], $differences[0]->cells['payer'], $differences[0]->cells['providerReference']]);
        $this->assertEquals(new Money(1800, 'USD'), $differences[0]->cells['ledgerAmount']);
    }

    public function test_a_kept_report_and_one_that_contradicts_a_settled_charge_are_named(): void
    {
        $paid = $this->paid([1800], manifest: self::payoutsOnly());
        $plugin = $paid['plugin'];
        $this->payout($plugin, 'po-reported', 1800, [$this->getProviderReference($paid['charge'])]);
        $this->readUpToDate($plugin);

        $this->report($plugin,
            new PaymentReport(PaymentReportType::Charge, 'fake-ch-never-seen', Carbon::now()->subMinute()->toDateTimeImmutable(), null, null, PaymentStatus::Succeeded, amount: new Money(700, 'USD')),
            new PaymentReport(PaymentReportType::Charge, $this->getProviderReference($paid['charge']), Carbon::now()->subMinute()->toDateTimeImmutable(), $paid['charge']->public_id, null, PaymentStatus::Failed, PaymentFailureReason::ProviderFault),
        );
        $differences = $this->rows(ReconciliationDifferencesReport::class, $plugin);

        $this->assertSame(['reportUnmatched', 'reportContradicts'], $this->types($differences));
        $this->assertSame('fake-ch-never-seen', $differences[0]->cells['providerReference']);
        $this->assertEquals(new Money(700, 'USD'), $differences[0]->cells['reportedAmount']);
        $this->assertSame([$this->getProviderReference($paid['charge']), $paid['payment']->public_id], [$differences[1]->cells['providerReference'], $differences[1]->cells['payment']]);
        $this->assertSame($paid['payer']->public_id, $differences[1]->personId?->value);
    }

    public function test_payouts_not_read_to_the_end_and_a_plugin_that_reports_none_are_named_and_a_run_keeps_to_one_plugin(): void
    {
        $reading = $this->fakePlugin(self::payoutsOnly());
        $silent = $this->fakePlugin(self::without(PaymentAbility::ReportsSettlements, PaymentAbility::ReportsTransactions));

        $this->assertSame(['readingBehind'], $this->types($this->rows(ReconciliationDifferencesReport::class, $reading)));
        $this->assertSame(['notReported'], $this->types($this->rows(ReconciliationDifferencesReport::class, $silent)));
        $every = $this->types($this->rows(ReconciliationDifferencesReport::class, null));
        $this->assertContains('readingBehind', $every);
        $this->assertContains('notReported', $every);

        $this->readUpToDate($reading);
        $this->assertSame([], $this->types($this->rows(ReconciliationDifferencesReport::class, $reading)), 'Read up to the end, it is behind no more.');
    }

    public function test_a_past_period_reads_only_the_payouts_read_by_its_end(): void
    {
        $paid = $this->paid([1800], manifest: self::payoutsOnly());
        $plugin = $paid['plugin'];
        $days = $this->app->make(MembershipDays::class);
        $paidOutDay = $days->today();
        $this->travel(3)->days();
        $this->payout($plugin, 'po-read-late', 1800, [$this->getProviderReference($paid['charge'])], Carbon::now()->subDays(3)->toDateTimeImmutable());
        $end = Carbon::parse($paidOutDay)->addDay()->format('Y-m-d');

        $past = new ReportQuery($paidOutDay, $end, $days->momentOf($end), ['pluginId' => $plugin->id->value]);
        $now = new ReportQuery($paidOutDay, $days->today(), $days->momentOf($days->today()), ['pluginId' => $plugin->id->value]);

        $this->assertSame([], $this->definition(PayoutReconciliationReport::class)->rows($past, 10), 'The payout was read after the period ended.');
        $this->assertSame(['notPaidOut'], array_values(array_diff($this->types($this->definition(ReconciliationDifferencesReport::class)->rows($past, 10)), ['readingBehind'])));
        $this->assertCount(1, $this->definition(PayoutReconciliationReport::class)->rows($now, 10));
    }

    public function test_the_totals_are_each_currencys_over_every_payout_and_a_run_writes_nothing(): void
    {
        $paid = $this->paid([1800], manifest: self::payoutsOnly());
        $plugin = $paid['plugin'];
        $this->payout($plugin, 'po-one', 1800, [$this->getProviderReference($paid['charge'])]);
        $this->payout($plugin, 'po-two', 400, ['fake-ch-other'], Carbon::now()->subHours(2)->toDateTimeImmutable());
        $counts = $this->counts();

        $totals = $this->definition(PayoutReconciliationReport::class)->moneyTotals($this->weekOf($plugin));
        $rows = $this->rows(PayoutReconciliationReport::class, $plugin);
        $this->rows(ReconciliationDifferencesReport::class, $plugin);

        $this->assertCount(2, $rows);
        $this->assertEquals([new Money(2200, 'USD')], $totals['gross']);
        $this->assertEquals([new Money(1800, 'USD')], $totals['onLedger']);
        $this->assertEquals([new Money(400, 'USD')], $totals['difference']);
        $this->assertSame($counts, $this->counts(), 'Nothing is stored and nothing is written to the ledger.');
    }

    public function test_a_run_needs_the_reconciliations_permission_and_answers_as_declared(): void
    {
        $paid = $this->paid([1800], manifest: self::payoutsOnly());
        $this->payout($paid['plugin'], 'po-api', 1800, [$this->getProviderReference($paid['charge'])]);
        [, $without] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView]);
        [, $with] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::MoneyReconciliationView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MoneyPaymentView, Permission::MoneyChargeView, Permission::MoneyRefundOrderView]);
        $days = $this->app->make(MembershipDays::class);
        $body = ['from' => Carbon::parse($days->today())->subDays(6)->format('Y-m-d'), 'to' => $days->today(), 'parameters' => ['pluginId' => $paid['plugin']->id->value]];

        $this->callOperation('POST', '/api/v1/reports/payoutReconciliation/runs', $body, $without)->assertStatus(403)->assertJsonPath('error.permission', 'money.reconciliation.view');
        $this->callOperation('POST', '/api/v1/reports/reconciliationDifferences/runs', $body, $without)->assertStatus(403);
        $keys = array_column((array) $this->callOperation('GET', '/api/v1/reports', null, $with)->assertStatus(200)->json('items'), 'key');
        $this->assertContains('payoutReconciliation', $keys);
        $this->assertContains('reconciliationDifferences', $keys);

        $run = $this->callOperation('POST', '/api/v1/reports/payoutReconciliation/runs', $body, $with)->assertStatus(202);
        $this->assertRespondsAsDeclared($run);
        $this->assertSame('done', $run->json('state'));
        $this->assertContains(['column' => 'providerReference', 'value' => 'po-api', 'currency' => null], ApiTestCase::withoutTags((array) $run->json('result.rows.0.cells')));
        $differences = $this->callOperation('POST', '/api/v1/reports/reconciliationDifferences/runs', $body, $with)->assertStatus(202);
        $this->assertRespondsAsDeclared($differences);
        $this->assertContains(['column' => 'type', 'value' => 'readingBehind', 'currency' => null], ApiTestCase::withoutTags((array) $differences->json('result.rows.0.cells')));
    }

    public function test_a_payment_of_a_subscription_the_company_runs_that_a_payout_carried_is_matched_and_one_in_no_payout_is_named(): void
    {
        $plugin = $this->fakePlugin(self::payoutsOnly());
        $carried = $this->subscriptionPayment($plugin, 'PAYSUBCARRIED01', 2500);
        $unpaid = $this->subscriptionPayment($plugin, 'PAYSUBUNPAID01', 1500);
        $this->payout($plugin, 'po-subscription', 2500, ['PAYSUBCARRIED01']);
        $this->readUpToDate($plugin);

        $row = $this->rows(PayoutReconciliationReport::class, $plugin)[0]->cells;
        $differences = $this->rows(ReconciliationDifferencesReport::class, $plugin);

        $this->assertEquals([new Money(2500, 'USD'), new Money(2500, 'USD'), new Money(0, 'USD')], [$row['gross'], $row['onLedger'], $row['difference']]);
        $this->assertSame(['notPaidOut'], $this->types($differences), 'The payment the payout carried is on the ledger, and is paid out.');
        $this->assertSame([$unpaid->public_id, 'PAYSUBUNPAID01'], [$differences[0]->cells['payment'], $differences[0]->cells['providerReference']], 'The payment in no payout is named by the company\'s id for it.');
        $this->assertNotSame($carried->public_id, $differences[0]->cells['payment']);
    }

    public function test_a_payment_of_a_subscription_held_for_no_member_is_not_on_the_ledger(): void
    {
        $plugin = $this->fakePlugin(self::payoutsOnly());
        $report = new SubscriptionReport(SubscriptionReportType::PaymentReceived, 'I-NOBODYKNOWN01', Carbon::now()->subHours(2)->toDateTimeImmutable(), 'PAYSUBHELD01', 'Completed', new Money(1500, 'USD'), 1, 'nobody-known@example.org');
        $this->app->make(ActorContext::class)->actingAs(FakeActorContext::job('queuedJob:workIncomingWebhooks'), fn (): mixed => DB::transaction(fn (): mixed => $this->app->make(LegacySubscriptionPayments::class)->received($plugin, $report, 'report-held-01')));
        $this->assertSame(1, $this->stored(HeldPayment::class)->where('plugin_id', $plugin->recordId)->where('payment_reference', 'PAYSUBHELD01')->count());
        $this->payout($plugin, 'po-held', 1500, ['PAYSUBHELD01']);
        $this->readUpToDate($plugin);

        $differences = $this->rows(ReconciliationDifferencesReport::class, $plugin);

        $this->assertSame(['amountDiffers', 'notOnLedger'], $this->types($differences));
        $this->assertSame('PAYSUBHELD01', $differences[1]->cells['providerReference']);
    }

    public function test_a_payout_of_a_ledger_payment_and_a_register_sale_matches_with_no_difference_and_a_cash_sale_is_in_no_payout(): void
    {
        $paid = $this->paid([1800], manifest: self::payoutsOnly());
        $plugin = $paid['plugin'];
        $card = $this->registerSale($plugin, 1250);
        $this->registerSale($plugin, 400);
        $this->payout($plugin, 'po-register', 1800 + 1250, [$this->getProviderReference($paid['charge']), $card]);
        $this->readUpToDate($plugin);

        $row = $this->rows(PayoutReconciliationReport::class, $plugin)[0]->cells;

        $this->assertEquals([new Money(3050, 'USD'), new Money(3050, 'USD'), new Money(0, 'USD')], [$row['gross'], $row['onLedger'], $row['difference']], 'The register sale counts with its amount.');
        $this->assertSame([], $this->types($this->rows(ReconciliationDifferencesReport::class, $plugin)), 'Nothing differs: the sale is no charge off the ledger, and the cash sale, in no payout, is no payment unpaid out.');
    }

    public function test_a_register_sale_another_plugin_read_in_is_still_not_on_the_ledger(): void
    {
        $paid = $this->paid([1800], manifest: self::payoutsOnly());
        $plugin = $paid['plugin'];
        $elsewhere = $this->registerSale($this->fakePlugin(self::payoutsOnly()), 600);
        $this->payout($plugin, 'po-other', 1800 + 600, [$this->getProviderReference($paid['charge']), $elsewhere]);
        $this->readUpToDate($plugin);

        $differences = $this->rows(ReconciliationDifferencesReport::class, $plugin);

        $this->assertSame(['amountDiffers', 'notOnLedger'], $this->types($differences));
        $this->assertSame($elsewhere, $differences[1]->cells['providerReference']);
        $this->assertEquals(new Money(1800, 'USD'), $differences[0]->cells['ledgerAmount']);
    }

    /**
     * The fake's manifest declaring every ability but some.
     *
     * @param  PaymentAbility  ...$left  The abilities it does not declare.
     * @return array{abilities: list<string>}
     */
    private static function without(PaymentAbility ...$left): array
    {
        return ['abilities' => array_values(array_map(static fn (PaymentAbility $ability): string => $ability->value, array_filter(PaymentAbility::cases(), static fn (PaymentAbility $ability): bool => ! in_array($ability, $left, true))))];
    }

    /**
     * The fake's manifest of a plugin that reports payouts and does not list its transactions, so it is
     * compared by its payouts alone.
     *
     * @return array{abilities: list<string>}
     */
    private static function payoutsOnly(): array
    {
        return self::without(PaymentAbility::ReportsTransactions);
    }

    /**
     * A sale taken at the register an hour ago and read in, as the reading writes one, belonging to nobody.
     *
     * @param  InstalledPlugin  $plugin  The plugin that reported it.
     * @param  int  $amount  How much, in cents.
     * @return string The company's id for it.
     */
    private function registerSale(InstalledPlugin $plugin, int $amount): string
    {
        $this->assertNotNull($plugin->recordId);
        $providerReference = 'REGISTER'.strtoupper(bin2hex(random_bytes(6)));
        $sale = new ExternalPayment($providerReference, null, new Money($amount, 'USD'), null, Carbon::now()->subHour()->toDateTimeImmutable(), 'Front desk', null, null, null, null);
        $this->assertNotSame([], $this->app->make(ExternalSales::class)->record($plugin->recordId, $sale));

        return $providerReference;
    }

    /**
     * A payment of a subscription the plugin's company runs itself, on the ledger as the legacy
     * subscriptions record one, received today and awaiting the treasurer's decision.
     *
     * @param  InstalledPlugin  $plugin  The plugin.
     * @param  string  $providerReference  The company's id for the payment.
     * @param  int  $amount  How much, in cents.
     */
    private function subscriptionPayment(InstalledPlugin $plugin, string $providerReference, int $amount): Payment
    {
        $payer = $this->people->person(name: 'Subscription Payer');
        $payment = new NewPayment($payer, new Money($amount, 'USD'), LedgerPaymentMethod::Plugin, LegacySubscriptionPayments::reference($plugin, $providerReference), $this->app->make(MembershipDays::class)->today(), [], pluginId: $plugin->id->value);
        $recorded = $this->app->make(ActorContext::class)->actingAs(FakeActorContext::job('queuedJob:workIncomingWebhooks'), fn (): mixed => DB::transaction(fn (): mixed => $this->app->make(Ledger::class)->recordAwaitingDecision($payment)));
        $this->assertInstanceOf(Payment::class, $recorded);

        return $recorded;
    }

    /**
     * Write a payout the plugin reported, as the reading job does.
     *
     * @param  InstalledPlugin  $plugin  The plugin.
     * @param  string  $reference  The company's id for it.
     * @param  int  $gross  What its charges came to, in cents.
     * @param  list<string>  $charges  The company's ids for its charges.
     * @param  \DateTimeImmutable  $paidOutAt  When it was paid out; an hour ago when not given.
     */
    private function payout(InstalledPlugin $plugin, string $reference, int $gross, array $charges, ?\DateTimeImmutable $paidOutAt = null): void
    {
        $this->assertNotNull($plugin->recordId);
        $fees = intdiv($gross * 29, 1_000) + 30;
        $settlement = new PaymentSettlement($reference, $paidOutAt ?? Carbon::now()->subHour()->toDateTimeImmutable(), new Money($gross, 'USD'), new Money($fees, 'USD'), new Money($gross - $fees, 'USD'), $charges);
        $this->assertNotNull(DB::transaction(fn (): mixed => $this->app->make(Payouts::class)->record($plugin->recordId, $settlement)));
    }

    /**
     * Mark the plugin's payouts read up to a moment after now.
     *
     * @param  InstalledPlugin  $plugin  The plugin.
     */
    private function readUpToDate(InstalledPlugin $plugin): void
    {
        $this->assertNotNull($plugin->recordId);
        $this->app->make(ReadInMarks::class)->moveTo($plugin->recordId, ReadInType::Payouts, Carbon::now()->addHour()->toDateTimeImmutable());
    }

    /**
     * A report's rows for the last week up to now, of one plugin or of every one.
     *
     * @param  class-string<ReportDefinition>  $report  The report's class.
     * @param  ?InstalledPlugin  $plugin  The plugin; null for every one.
     * @return list<ReportRowValues>
     */
    private function rows(string $report, ?InstalledPlugin $plugin): array
    {
        return $this->definition($report)->rows($this->weekOf($plugin), 100);
    }

    /**
     * The query of the last week up to now, of one plugin or of every one.
     *
     * @param  ?InstalledPlugin  $plugin  The plugin; null for every one.
     */
    private function weekOf(?InstalledPlugin $plugin): ReportQuery
    {
        $days = $this->app->make(MembershipDays::class);
        $today = $days->today();

        return new ReportQuery(Carbon::parse($today)->subDays(6)->format('Y-m-d'), $today, $days->momentOf($today), $plugin === null ? [] : ['pluginId' => $plugin->id->value]);
    }

    /**
     * A report's definition, made now, so it reads the plugins as they stand.
     *
     * @param  class-string<ReportDefinition>  $report  The report's class.
     */
    private function definition(string $report): ReportDefinition
    {
        $this->app->forgetInstance($report);

        return $this->app->make($report);
    }

    /**
     * The types of some rows of the differences, in order.
     *
     * @param  list<ReportRowValues>  $rows  The rows.
     * @return list<string>
     */
    private function types(array $rows): array
    {
        $types = [];
        foreach ($rows as $row) {
            $type = $row->cells['type'] ?? null;
            $this->assertIsString($type, 'Every difference has a type.');
            $types[] = $type;
        }

        return $types;
    }

    /**
     * The company's id for a charge, which the fake gives every charge it takes.
     *
     * @param  Charge  $charge  The charge.
     */
    private function getProviderReference(Charge $charge): string
    {
        $this->assertNotNull($charge->provider_reference);

        return $charge->provider_reference;
    }

    /**
     * How many rows the ledger, the payouts and the audit trail hold.
     *
     * @return list<int>
     */
    private function counts(): array
    {
        return array_map(static fn (string $table): int => DB::table($table)->count(), ['payments', 'refunds', 'credits', 'payouts', 'payout_items', 'read_in_marks', 'audit_entries']);
    }
}
