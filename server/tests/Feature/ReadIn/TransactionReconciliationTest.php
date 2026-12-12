<?php

declare(strict_types=1);

namespace Tests\Feature\ReadIn;

use App\Contracts\ActorContext;
use App\Contracts\Capabilities\PaymentTransaction;
use App\Enums\Catalogue\Permission;
use App\Enums\Integrations\PaymentAbility;
use App\Enums\Integrations\PaymentTransactionType;
use App\Enums\Integrations\PluginState;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Ledger\LedgerInvoiceType;
use App\Enums\Ledger\LedgerPaymentMethod;
use App\Enums\PaymentReports\PaymentReportsRefundState;
use App\Enums\Payments\PaymentsChargeState;
use App\Enums\ReadIn\ReadInType;
use App\Jobs\ReadIn\ReadProviderTransactions;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\Payment;
use App\Models\Payments\Charge;
use App\Models\People\Person;
use App\Services\Imports\ImportedPaymentDetails;
use App\Services\Imports\MoneyImport;
use App\Services\Integrations\PluginFolders;
use App\Services\Integrations\PluginRegistry;
use App\Services\Ledger\Ledger;
use App\Services\LegacySubscriptions\LegacySubscriptionPayments;
use App\Services\Memberships\MembershipDays;
use App\Services\ReadIn\PayoutReconciliationReport;
use App\Services\ReadIn\ProviderTransactions;
use App\Services\ReadIn\ReadInMarks;
use App\Services\ReadIn\Reconciliation;
use App\Services\ReadIn\ReconciliationDifferencesReport;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Ledger\DueItem;
use App\Support\Ledger\NewInvoice;
use App\Support\Ledger\NewPayment;
use App\Support\Ledger\PricedLine;
use App\Support\Memberships\Money;
use App\Support\PaymentReports\PaymentReportsSettings;
use App\Support\Reports\ReportQuery;
use App\Support\Reports\ReportRowValues;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Psr\Log\LoggerInterface;
use Tests\ApiTestCase;
use Tests\Feature\PaymentReports\PaymentReportsTestCase;
use Tests\Support\FakeActorContext;
use Tests\Support\Imports\HeldImportSource;
use Tests\Support\Imports\HeldRecords;
use Tests\Support\Payments\GivenPaymentPluginUses;

/**
 * The reconciliation of a payment company that lists its own charges and refunds one by one, with the
 * ledger, payment by payment (docs/design.md PAY-14, PAY-10, P3, P4, P6): each listed charge is set beside
 * the payment here of its id (a charge taken here, an imported payment with the company's id, a payment of
 * a subscription the company runs), each listed refund beside the refund order of its id, and each payment
 * and refund at the plugin beside the list. What is on one side and not the other, and what differs in its
 * amount, is named. A payment the import brought with no company id is matched to a listed charge by its
 * amount and day only where exactly one of each could pair, and otherwise each is named with how many it
 * could be; no card digit is used, and how many it could be is told only to a reader who may see every
 * payment. A refund the import brought is matched to a listed refund the same way. A plugin that is on with a no in every column of the payment settings is compared, a list not read to the end of the period is named
 * once for each read behind and names no payment of a day it is not read to, a past period compares every
 * transaction listed in it, whenever it was read, beside the ledger recorded by its end, the period's days are
 * the organization's, a run's statements do not grow with its rows, and nothing is written.
 */
final class TransactionReconciliationTest extends PaymentReportsTestCase
{
    private InstalledPlugin $plugin;

    private InstalledPlugin $source;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::now());
        $this->source = $this->importSource();
        $this->plugin = $this->fakePlugin(self::listingOnly());
        $this->settings->set(PaymentReportsSettings::IMPORTED_PAYMENTS_PLUGIN, [$this->source->name() => $this->plugin->id->value]);
        $this->readUpToDate($this->plugin);
    }

    public function test_a_listed_charge_matched_by_a_charge_here_an_imported_payments_id_or_a_subscriptions_payment_is_no_difference(): void
    {
        $taken = $this->takenHere(1800);
        $this->imported(2500, 'IMPORTEDCHARGE01');
        $this->subscriptionPayment('PAYSUBLISTED01', 1500);
        $this->list($this->plugin, PaymentTransactionType::Charge, $this->getProviderReference($taken['charge']), 1800);
        $this->list($this->plugin, PaymentTransactionType::Charge, 'IMPORTEDCHARGE01', 2500);
        $this->list($this->plugin, PaymentTransactionType::Charge, 'PAYSUBLISTED01', 1500);

        $this->assertSame([], $this->types($this->rows()), 'Each listed charge is a payment here, and each payment here is listed.');
    }

    public function test_a_listed_charge_and_a_listed_refund_on_no_ledger_row_are_not_on_the_ledger(): void
    {
        $this->list($this->plugin, PaymentTransactionType::Charge, 'CHARGEELSEWHERE01', 700);
        $this->list($this->plugin, PaymentTransactionType::Refund, 'REFUNDELSEWHERE01', 300, charge: 'CHARGEELSEWHERE01');

        $rows = $this->rows();

        $this->assertSame(['notOnLedger', 'notOnLedger'], $this->types($rows));
        $this->assertSame(['CHARGEELSEWHERE01', 'REFUNDELSEWHERE01'], [$rows[0]->cells['providerReference'], $rows[1]->cells['providerReference']]);
        $this->assertEquals([new Money(700, 'USD'), new Money(300, 'USD')], [$rows[0]->cells['reportedAmount'], $rows[1]->cells['reportedAmount']]);
        $this->assertSame([null, null, null], [$rows[0]->personId, $rows[0]->cells['payment'], $rows[0]->cells['possibleMatches']], 'It names nobody, and no imported payment could be it.');
        $this->assertSame($this->plugin->name(), $rows[0]->cells['company']);
    }

    public function test_a_listed_charge_or_refund_of_another_amount_differs_with_both_amounts_and_the_payer(): void
    {
        $taken = $this->takenHere(1800);
        $order = $this->confirmed($taken['payment'], 1000);
        $this->work();
        $order = $this->fresh($order);
        $this->assertSame(PaymentReportsRefundState::Succeeded, $order->state);
        $this->assertNotNull($order->provider_reference);
        $this->list($this->plugin, PaymentTransactionType::Charge, $this->getProviderReference($taken['charge']), 1900);
        $this->list($this->plugin, PaymentTransactionType::Refund, $order->provider_reference, 900, charge: $this->getProviderReference($taken['charge']));

        $rows = $this->rows();

        $this->assertSame(['amountDiffers', 'amountDiffers'], $this->types($rows));
        $byReference = [];
        foreach ($rows as $row) {
            $byReference[$this->text($row, 'providerReference')] = $row;
        }
        $charge = $byReference[$this->getProviderReference($taken['charge'])];
        $refund = $byReference[$order->provider_reference];
        $this->assertEquals([new Money(1800, 'USD'), new Money(1900, 'USD')], [$charge->cells['ledgerAmount'], $charge->cells['reportedAmount']]);
        $this->assertEquals([new Money(1000, 'USD'), new Money(900, 'USD')], [$refund->cells['ledgerAmount'], $refund->cells['reportedAmount']]);
        foreach ([$charge, $refund] as $row) {
            $this->assertSame([$taken['payment']->public_id, $taken['payer']->display_name], [$row->cells['payment'], $row->cells['payer']]);
            $this->assertSame($taken['payer']->public_id, $row->personId?->value);
        }
    }

    public function test_a_payment_through_the_plugin_or_imported_for_it_that_is_not_listed_is_named_and_one_imported_for_another_is_not(): void
    {
        $taken = $this->takenHere(1800);
        $imported = $this->imported(2500, 'IMPORTEDUNLISTED01');
        $noId = $this->imported(3300, null);
        $other = $this->fakePlugin(self::listingOnly());
        $otherSource = $this->importSource();
        $this->settings->set(PaymentReportsSettings::IMPORTED_PAYMENTS_PLUGIN, [$this->source->name() => $this->plugin->id->value, $otherSource->name() => $other->id->value]);
        $this->imported(4100, 'IMPORTEDOTHER01', $otherSource);
        $this->imported(4200, null, $otherSource);

        $rows = $this->rows();

        $this->assertSame(['notListed', 'notListed', 'notListed'], $this->types($rows));
        $named = [];
        foreach ($rows as $row) {
            $named[$this->text($row, 'payment')] = [$row->cells['providerReference'], $row->cells['ledgerAmount'], $row->cells['reportedAmount'], $row->cells['possibleMatches']];
        }
        $this->assertEquals([
            $taken['payment']->public_id => [$this->getProviderReference($taken['charge']), new Money(1800, 'USD'), null, null],
            $imported['payment']->public_id => ['IMPORTEDUNLISTED01', new Money(2500, 'USD'), null, null],
            $noId['payment']->public_id => [null, new Money(3300, 'USD'), null, null],
        ], $named, 'The payments imported for the other plugin are not this one\'s.');
    }

    public function test_a_refund_order_that_succeeded_and_is_not_listed_is_named_and_one_not_succeeded_is_not(): void
    {
        $taken = $this->takenHere(1800);
        $this->list($this->plugin, PaymentTransactionType::Charge, $this->getProviderReference($taken['charge']), 1800);
        $succeeded = $this->confirmed($taken['payment'], 500);
        $this->work();
        $this->ordered($taken['payment'], 400);
        $succeeded = $this->fresh($succeeded);
        $this->assertSame(PaymentReportsRefundState::Succeeded, $succeeded->state);

        $rows = $this->rows();

        $this->assertSame(['notListed'], $this->types($rows), 'The order awaiting confirmation gave nothing back.');
        $this->assertSame([$succeeded->provider_reference, $taken['payment']->public_id, $taken['payer']->display_name], [$rows[0]->cells['providerReference'], $rows[0]->cells['payment'], $rows[0]->cells['payer']]);
        $this->assertEquals(new Money(500, 'USD'), $rows[0]->cells['ledgerAmount']);
        $this->assertSame($succeeded->given_back_on, $rows[0]->cells['day']);

        $this->assertNotNull($succeeded->provider_reference);
        $this->list($this->plugin, PaymentTransactionType::Refund, $succeeded->provider_reference, 500, charge: $this->getProviderReference($taken['charge']));
        $this->assertSame([], $this->types($this->rows()), 'Listed, the refund is no difference.');
    }

    public function test_one_imported_payment_with_no_id_and_one_listed_charge_of_its_amount_and_day_are_matched_by_amount(): void
    {
        $imported = $this->imported(2700, null, digits: '0001');
        $this->list($this->plugin, PaymentTransactionType::Charge, 'CHARGEBYAMOUNT01', 2700);

        $rows = $this->rows();

        $this->assertSame(['matchedByAmount'], $this->types($rows));
        $this->assertSame(['CHARGEBYAMOUNT01', $imported['payment']->public_id, null], [$rows[0]->cells['providerReference'], $rows[0]->cells['payment'], $rows[0]->cells['possibleMatches']]);
        $this->assertEquals([new Money(2700, 'USD'), new Money(2700, 'USD')], [$rows[0]->cells['ledgerAmount'], $rows[0]->cells['reportedAmount']]);
    }

    public function test_a_refund_the_import_brought_and_one_listed_refund_of_its_amount_and_day_are_matched_by_amount(): void
    {
        $imported = $this->imported(4000, 'IMPORTEDREFUNDED1');
        $this->actors->actingAs(self::importActor(), fn (): mixed => DB::transaction(fn (): mixed => $this->ledger()->bringRefund($imported['payment'], 'import:'.$this->source->id->value.':refund:7:payment:1', 1500, $this->today())));
        $this->list($this->plugin, PaymentTransactionType::Charge, 'IMPORTEDREFUNDED1', 4000);
        $this->list($this->plugin, PaymentTransactionType::Refund, 'REFUNDBYAMOUNT01', 1500, charge: 'IMPORTEDREFUNDED1');

        $rows = $this->rows();

        $this->assertSame(['matchedByAmount'], $this->types($rows), 'The listed refund is the refund the import brought, and neither is named as missing.');
        $this->assertSame(['REFUNDBYAMOUNT01', $imported['payment']->public_id], [$rows[0]->cells['providerReference'], $rows[0]->cells['payment']]);
        $this->assertEquals([new Money(1500, 'USD'), new Money(1500, 'USD')], [$rows[0]->cells['ledgerAmount'], $rows[0]->cells['reportedAmount']]);
    }

    public function test_where_more_than_one_could_pair_by_amount_and_day_none_is_paired_and_each_says_how_many_it_could_be(): void
    {
        $first = $this->imported(2700, null, digits: '0001');
        $second = $this->imported(2700, null, digits: '0002');
        $this->list($this->plugin, PaymentTransactionType::Charge, 'CHARGEBYAMOUNT02', 2700);
        $this->imported(2700, null, receivedOn: Carbon::parse($this->today())->subDay()->format('Y-m-d'));
        $this->list($this->plugin, PaymentTransactionType::Charge, 'CHARGEOTHERAMOUNT', 2701);

        $rows = $this->rows();

        $found = [];
        foreach ($rows as $row) {
            $found[] = [$row->cells['type'], $row->cells['providerReference'], $row->cells['payment'], $row->cells['possibleMatches']];
            foreach ($row->cells as $cell) {
                $this->assertNotContains($cell, ['0001', '0002'], 'No card digit is shown.');
            }
        }
        $this->assertContains(['notOnLedger', 'CHARGEBYAMOUNT02', null, 2], $found, 'The charge could be either payment, whatever their card digits.');
        $this->assertContains(['notListed', null, $first['payment']->public_id, 1], $found);
        $this->assertContains(['notListed', null, $second['payment']->public_id, 1], $found);
        $this->assertContains(['notOnLedger', 'CHARGEOTHERAMOUNT', null, null], $found, 'A charge of another amount could be none of them.');
        $this->assertCount(5, $found, 'The payment of the day before could be no charge listed.');
        $this->assertNotContains('matchedByAmount', $this->types($rows));
    }

    public function test_a_plugin_that_is_on_with_a_no_in_every_column_of_the_payment_settings_is_compared(): void
    {
        $kept = $this->fakePlugin(self::listingOnly(), PluginState::InUse);
        GivenPaymentPluginUses::remove($this->settings, $kept);
        $this->list($kept, PaymentTransactionType::Charge, 'CHARGEREFUNDSONLY', 900);

        $this->assertSame(['readingBehind', 'notOnLedger'], $this->types($this->rows($kept)));
        $this->readUpToDate($kept);
        $this->assertSame(['notOnLedger'], $this->types($this->rows($kept)));
    }

    public function test_a_list_not_read_to_the_end_is_reading_behind_and_a_plugin_that_lists_and_reports_no_payouts_is_not_unreported(): void
    {
        $behind = $this->fakePlugin(self::listingOnly());
        $this->assertSame(['readingBehind'], $this->types($this->rows($behind)));
        $this->assertNull($this->rows($behind)[0]->cells['day'], 'Never read, it names no day.');

        $until = Carbon::now()->subDays(2)->toDateTimeImmutable();
        $this->app->make(ReadInMarks::class)->moveTo($this->recordId($behind), ReadInType::Transactions, $until);
        $rows = $this->rows($behind);
        $this->assertSame(['readingBehind'], $this->types($rows));
        $this->assertSame($this->app->make(MembershipDays::class)->dayOf($until), $rows[0]->cells['day']);

        $this->readUpToDate($behind);
        $this->assertSame([], $this->types($this->rows($behind)));
    }

    public function test_the_period_starts_and_ends_on_the_organizations_days(): void
    {
        $days = $this->app->make(MembershipDays::class);
        $from = Carbon::parse($days->today())->subDays(6)->format('Y-m-d');
        $dayBefore = Carbon::parse($from)->subDay()->format('Y-m-d');
        $lastMoment = $days->momentOf($dayBefore);
        $this->list($this->plugin, PaymentTransactionType::Charge, 'CHARGEDAYBEFORE', 600, $lastMoment);
        $this->list($this->plugin, PaymentTransactionType::Charge, 'CHARGEFIRSTDAY', 601, $lastMoment->modify('+1 microsecond'));
        $this->subscriptionPayment('PAYSUBDAYBEFORE', 602, $dayBefore);
        $this->subscriptionPayment('PAYSUBFIRSTDAY', 603, $from);

        $rows = $this->rows();

        $found = [];
        foreach ($rows as $row) {
            $found[] = [$row->cells['type'], $row->cells['providerReference'], $row->cells['day']];
        }
        $this->assertSame([['notOnLedger', 'CHARGEFIRSTDAY', $from], ['notListed', 'PAYSUBFIRSTDAY', $from]], $found, 'The last moment of the day before is not in the period, and the next is.');
    }

    public function test_a_past_period_compares_what_was_listed_in_it_whenever_it_was_read_and_the_ledger_as_it_stood_at_its_end(): void
    {
        $days = $this->app->make(MembershipDays::class);
        $listedDay = $days->today();
        $this->list($this->plugin, PaymentTransactionType::Charge, 'CHARGELISTEDINTIME', 800);
        $this->readUpToDate($this->plugin);
        $this->travel(3)->days();
        $this->list($this->plugin, PaymentTransactionType::Charge, 'CHARGELISTEDLATE', 801, Carbon::now()->subDays(3)->toDateTimeImmutable());
        $this->subscriptionPayment('PAYSUBRECORDEDLATE', 802, $listedDay);
        $this->readUpToDate($this->plugin);
        $end = Carbon::parse($listedDay)->addDay()->format('Y-m-d');

        $past = $this->definition()->rows(new ReportQuery($listedDay, $end, $days->momentOf($end), ['pluginId' => $this->plugin->id->value]), 100);
        $now = $this->definition()->rows(new ReportQuery($listedDay, $end, $days->now(), ['pluginId' => $this->plugin->id->value]), 100);

        $this->assertSame([['notOnLedger', 'CHARGELISTEDINTIME'], ['notOnLedger', 'CHARGELISTEDLATE']], array_map(static fn (ReportRowValues $row): array => [$row->cells['type'], $row->cells['providerReference']], $past),
            'A charge listed in the period is compared though it was read after the period ended; a payment recorded after it is not.');
        $this->assertCount(3, $now);
    }

    public function test_a_past_month_read_after_it_ended_sets_each_listed_charge_beside_its_payment_and_before_it_was_read_shows_the_plugin_behind_and_nothing_false(): void
    {
        $this->plugin = $this->fakePlugin(self::listingOnly());
        $this->settings->set(PaymentReportsSettings::IMPORTED_PAYMENTS_PLUGIN, [$this->source->name() => $this->plugin->id->value]);
        $days = $this->app->make(MembershipDays::class);
        $from = Carbon::parse($days->today())->startOfMonth()->subMonthNoOverflow()->format('Y-m-d');
        $to = Carbon::parse($from)->endOfMonth()->format('Y-m-d');
        $early = Carbon::parse($from)->addDays(2)->format('Y-m-d');
        $late = Carbon::parse($from)->addDays(20)->format('Y-m-d');
        $now = Carbon::now();
        $this->travelTo($days->momentOf($late)->modify('-1 hour'));
        $this->subscriptionPayment('PAYSUBMONTHEARLY', 1100, $early);
        $this->subscriptionPayment('PAYSUBMONTHLATE', 1200, $late);
        $this->imported(1300, 'IMPORTEDMONTH01', receivedOn: $late);
        $this->imported(1400, null, receivedOn: $late);
        $this->travelTo($now);
        $month = new ReportQuery($from, $to, $days->momentOf($to), ['pluginId' => $this->plugin->id->value]);

        $this->assertSame([['readingBehind', null, 'transactions']], $this->found($this->definition()->rows($month, 100)), 'Never read, nothing of the month is named as not listed.');

        $this->app->make(ReadInMarks::class)->moveTo($this->recordId($this->plugin), ReadInType::Transactions, $days->momentOf(Carbon::parse($early)->addDay()->format('Y-m-d')));
        $this->assertSame([['notListed', $early, 'PAYSUBMONTHEARLY'], ['readingBehind', Carbon::parse($early)->addDay()->format('Y-m-d'), 'transactions']], $this->found($this->definition()->rows($month, 100)),
            'Read past the early payment alone, only it is named.');

        $this->list($this->plugin, PaymentTransactionType::Charge, 'PAYSUBMONTHEARLY', 1100, $days->momentOf($early)->modify('-1 hour'));
        $this->list($this->plugin, PaymentTransactionType::Charge, 'PAYSUBMONTHLATE', 1200, $days->momentOf($late)->modify('-1 hour'));
        $this->list($this->plugin, PaymentTransactionType::Charge, 'IMPORTEDMONTH01', 1300, $days->momentOf($late)->modify('-1 hour'));
        $this->list($this->plugin, PaymentTransactionType::Charge, 'CHARGEMONTHNOID', 1400, $days->momentOf($late)->modify('-1 hour'));
        $this->readUpToDate($this->plugin);
        $rows = $this->definition()->rows($month, 100);

        $this->assertSame([['matchedByAmount', $late, 'CHARGEMONTHNOID']], $this->found($rows), 'Each listed charge is set beside its payment, and no payment is named as not listed.');
    }

    public function test_a_month_long_past_imported_now_sets_each_listed_charge_beside_its_imported_payment(): void
    {
        $days = $this->app->make(MembershipDays::class);
        $from = Carbon::parse($days->today())->startOfMonth()->subMonthsNoOverflow(3)->format('Y-m-d');
        $to = Carbon::parse($from)->endOfMonth()->format('Y-m-d');
        $day = Carbon::parse($from)->addDays(9)->format('Y-m-d');
        $this->imported(1500, 'IMPORTEDLONGAGO01', receivedOn: $day);
        $this->imported(1600, null, receivedOn: $day);
        $this->list($this->plugin, PaymentTransactionType::Charge, 'IMPORTEDLONGAGO01', 1500, $days->momentOf($day)->modify('-1 hour'));
        $this->list($this->plugin, PaymentTransactionType::Charge, 'CHARGELONGAGONOID', 1600, $days->momentOf($day)->modify('-1 hour'));

        $rows = $this->definition()->rows(new ReportQuery($from, $to, $days->momentOf($to), ['pluginId' => $this->plugin->id->value]), 100);

        $this->assertSame([['matchedByAmount', $day, 'CHARGELONGAGONOID']], $this->found($rows), 'The payments the import brought now are on the ledger for the month they were received in.');
    }

    public function test_a_plugin_behind_in_both_its_reads_gives_a_row_for_each_that_says_which(): void
    {
        $both = $this->fakePlugin();

        $this->assertSame([['readingBehind', null, 'payouts'], ['readingBehind', null, 'transactions']], $this->found($this->rows($both)));
    }

    public function test_a_plugin_that_reports_payouts_and_lists_its_transactions_is_compared_both_ways_and_its_payouts_report_is_unchanged(): void
    {
        $both = $this->fakePlugin();
        $this->list($both, PaymentTransactionType::Charge, 'CHARGEBOTHWAYS01', 500);
        $this->readUpToDate($both);
        $this->app->make(ReadInMarks::class)->moveTo($this->recordId($both), ReadInType::Payouts, Carbon::now()->addHour()->toDateTimeImmutable());

        $this->assertSame(['notOnLedger'], $this->types($this->rows($both)));
        $this->assertSame([], $this->definition(PayoutReconciliationReport::class)->rows($this->weekOf($both), 100), 'No payout is made up for the listed charges.');
        $this->assertSame([], $this->definition(PayoutReconciliationReport::class)->rows($this->weekOf($this->plugin), 100), 'A plugin that reports no payouts has no row of payouts.');
    }

    public function test_a_runs_statements_do_not_grow_with_its_rows_and_it_writes_nothing(): void
    {
        $this->some(2, 0);
        $few = $this->statements();
        $this->some(5, 2);
        $tables = ['payments', 'refunds', 'credits', 'refund_orders', 'provider_transactions', 'read_in_marks', 'audit_entries'];
        $counts = array_map(static fn (string $table): int => DB::table($table)->count(), $tables);

        $many = $this->statements();

        $this->assertGreaterThan(8, count($this->rows()), 'The run has rows of each type.');
        $this->assertSame($few, $many);
        $this->assertSame($counts, array_map(static fn (string $table): int => DB::table($table)->count(), $tables), 'Nothing is stored and nothing is written to the ledger.');
    }

    public function test_a_run_through_the_api_needs_the_reconciliations_permission_and_answers_as_declared(): void
    {
        $this->imported(2700, null);
        $this->imported(2700, null);
        $this->list($this->plugin, PaymentTransactionType::Charge, 'CHARGEAPI01', 2700);
        [, $without] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView]);
        [, $with] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::MoneyReconciliationView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MoneyPaymentView, Permission::MoneyChargeView, Permission::MoneyRefundOrderView, Permission::MoneyAccountView]);
        $body = ['from' => Carbon::parse($this->today())->subDays(6)->format('Y-m-d'), 'to' => $this->today(), 'parameters' => ['pluginId' => $this->plugin->id->value]];

        $this->callOperation('POST', '/api/v1/reports/reconciliationDifferences/runs', $body, $without)->assertStatus(403);
        $run = $this->callOperation('POST', '/api/v1/reports/reconciliationDifferences/runs', $body, $with)->assertStatus(202);

        $this->assertRespondsAsDeclared($run);
        $cells = array_map(static fn (mixed $row): array => ApiTestCase::withoutTags((array) ((array) $row)['cells']), (array) $run->json('result.rows'));
        $this->assertCount(3, $cells);
        $this->assertContains(['column' => 'possibleMatches', 'value' => 2, 'currency' => null], ApiTestCase::withoutTags($cells[0]));
        $this->assertContains(['column' => 'possibleMatch', 'value' => true, 'currency' => null], ApiTestCase::withoutTags($cells[0]));
        $this->assertContains(['column' => 'type', 'value' => 'notOnLedger', 'currency' => null], ApiTestCase::withoutTags($cells[0]));
    }

    public function test_how_many_payments_could_match_is_given_only_to_a_reader_who_may_see_every_payment(): void
    {
        $this->imported(2700, null);
        $this->imported(2700, null);
        $this->list($this->plugin, PaymentTransactionType::Charge, 'CHARGEAPI02', 2700);
        $reader = $this->keyGiven([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::ReportsReportRunExportPersonalData, Permission::MoneyReconciliationView, Permission::MembersPersonView, Permission::MembersPersonPhotoView]);
        $body = ['from' => Carbon::parse($this->today())->subDays(6)->format('Y-m-d'), 'to' => $this->today(), 'parameters' => ['pluginId' => $this->plugin->id->value]];

        $run = $this->callOperation('POST', '/api/v1/reports/reconciliationDifferences/runs', $body, $reader)->assertStatus(202);

        $charge = null;
        foreach ((array) $run->json('result.rows') as $row) {
            $cells = ApiTestCase::withoutTags((array) ((array) $row)['cells']);
            if (in_array(['column' => 'providerReference', 'value' => 'CHARGEAPI02', 'currency' => null], $cells, true)) {
                $charge = $cells;
            }
        }
        $this->assertNotNull($charge, 'The charge names no payer, so it is given.');
        $this->assertContains(['column' => 'possibleMatch', 'value' => true, 'currency' => null], $charge, 'It still says a payment could be it.');
        $this->assertContains(['column' => 'possibleMatches', 'value' => null, 'currency' => null], $charge, 'How many is not told to a reader who may not see the payments.');
    }

    /**
     * A key made through the operation by an admin who holds what it is given and may give it.
     *
     * @param  list<Permission>  $permissions  What it is given.
     * @return array<string, string> The header that names it.
     */
    private function keyGiven(array $permissions): array
    {
        $held = [];
        foreach ([Permission::SystemIntegrationKeyCreate, Permission::SystemIntegrationKeyDelete, Permission::SystemIntegrationKeyEdit, Permission::SystemIntegrationKeyReplace, ...$permissions] as $permission) {
            $held[$permission->value] = $permission;
        }
        [, $admin] = $this->signedIn(array_values($held));
        $key = $this->callOperation('POST', '/api/v1/integrationKeys', [
            'name' => 'Key '.$this->ids->next()->value,
            'expiresAt' => now()->addDays(30)->utc()->format('Y-m-d\TH:i:s\Z'),
            'permissions' => array_map(static fn (Permission $permission): string => $permission->value, $permissions),
        ], $admin)->assertStatus(201)->json('key');

        return ['MH-Integration-Key' => (string) $key];
    }

    /**
     * The type, the day and the reference of each row, in order.
     *
     * @param  list<ReportRowValues>  $rows  The rows.
     * @return list<array{0: mixed, 1: mixed, 2: mixed}>
     */
    private function found(array $rows): array
    {
        return array_map(static fn (ReportRowValues $row): array => [$row->cells['type'], $row->cells['day'], $row->cells['providerReference']], $rows);
    }

    /**
     * Some rows of each type, added to what is there: listed charges and refunds on no ledger row, payments
     * of a subscription not listed, imported payments with no company id that could pair with nothing, and
     * charges matched to a payment of another amount.
     *
     * @param  int  $count  How many of each.
     * @param  int  $offset  Where their amounts start, so no two runs of it give the same.
     */
    private function some(int $count, int $offset): void
    {
        for ($i = $offset; $i < $offset + $count; $i++) {
            $this->list($this->plugin, PaymentTransactionType::Charge, 'CHARGEMANY'.$i, 100 + $i);
            $this->list($this->plugin, PaymentTransactionType::Refund, 'REFUNDMANY'.$i, 200 + $i);
            $this->subscriptionPayment('PAYSUBMANY'.$i, 300 + $i);
            $this->subscriptionPayment('PAYSUBLISTED'.$i, 400 + $i);
            $this->list($this->plugin, PaymentTransactionType::Charge, 'PAYSUBLISTED'.$i, 450 + $i);
            $this->imported(500 + $i, null);
            $this->imported(600 + $i, 'IMPORTEDMANY'.$i);
        }
    }

    /**
     * How many statements a run of the differences takes, read once warmed so a setting or a plugin read
     * the first time is not counted.
     */
    private function statements(): int
    {
        $reconciliation = $this->app->make(Reconciliation::class);
        $reconciliation->differences($this->weekOf($this->plugin));
        DB::flushQueryLog();
        DB::enableQueryLog();
        $reconciliation->differences($this->weekOf($this->plugin));
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();
        DB::flushQueryLog();

        return $count;
    }

    /**
     * A payment taken here through the plugin of the test by a charge of an invoice that succeeded.
     *
     * @param  int  $amount  The line's price, in minor units.
     * @return array{payment: Payment, charge: Charge, payer: Person}
     */
    private function takenHere(int $amount): array
    {
        $payer = $this->people->person(name: 'Listed Payer');
        $method = $this->fakeMethod();
        $this->provider->methodRefundsEnd[$method->token] = 'succeeded';
        $this->payments->savedMethod($payer, $this->plugin, $method);
        $charge = $this->payments->charge($this->ledgerRows->invoice($payer, [$amount]));
        $this->work();
        $settled = $this->stored(Charge::class)->whereKey($charge->id)->sole();
        $this->assertSame(PaymentsChargeState::Succeeded, $settled->state);

        return ['payment' => $this->stored(Payment::class)->where('reference', $charge->public_id)->sole(), 'charge' => $settled, 'payer' => $payer];
    }

    /**
     * A payment the import brought from a source, of a line it brought, for a new payer, with the company's
     * id for its charge where the source gave one, and the card's last digits where given.
     *
     * @param  int  $amount  What was paid, in minor units.
     * @param  ?string  $providerReference  The company's id for its charge; null for none.
     * @param  ?InstalledPlugin  $source  The import source; the test's when null.
     * @param  ?string  $digits  The card's last digits the source gave; null for none.
     * @param  ?string  $receivedOn  The day it was received; today when null.
     * @return array{payment: Payment}
     */
    private function imported(int $amount, ?string $providerReference, ?InstalledPlugin $source = null, ?string $digits = null, ?string $receivedOn = null): array
    {
        $source ??= $this->source;
        $payer = $this->people->person(name: 'Imported Payer');
        $line = new PricedLine(new DueItem(InvoiceLineType::Fee, $payer->public_id, 'A fee brought from before', new Money($amount, self::CURRENCY)));
        $sourceId = $this->unknownId()->value;
        $day = $receivedOn ?? $this->today();
        $payment = $this->actors->actingAs(self::importActor(), function () use ($payer, $line, $sourceId, $amount, $providerReference, $source, $digits, $day): Payment {
            return DB::transaction(function () use ($payer, $line, $sourceId, $amount, $providerReference, $source, $digits, $day): Payment {
                $invoice = $this->ledger()->bringInvoice(new NewInvoice($payer, LedgerInvoiceType::ByHand, [$line], $day, originKey: 'import:'.$source->id->value.':invoice:'.$sourceId));
                $this->assertInstanceOf(Invoice::class, $invoice);
                $payment = $this->ledger()->bringPayment(new NewPayment($payer, new Money($amount, self::CURRENCY), LedgerPaymentMethod::Plugin, MoneyImport::paymentKey($source->id->value, $sourceId), $day, $this->linesOf($invoice)));
                $this->assertInstanceOf(Payment::class, $payment);
                $this->app->make(ImportedPaymentDetails::class)->keep($payment, $providerReference, $digits, []);

                return $payment;
            });
        });

        return ['payment' => $payment];
    }

    /**
     * A payment of a subscription the plugin's company runs itself, on the ledger as the legacy
     * subscriptions record one.
     *
     * @param  string  $providerReference  The company's id for the payment.
     * @param  int  $amount  How much, in cents.
     * @param  ?string  $receivedOn  The day it was received; today when null.
     */
    private function subscriptionPayment(string $providerReference, int $amount, ?string $receivedOn = null): Payment
    {
        $payer = $this->people->person(name: 'Subscription Payer');
        $payment = new NewPayment($payer, new Money($amount, 'USD'), LedgerPaymentMethod::Plugin, LegacySubscriptionPayments::reference($this->plugin, $providerReference), $receivedOn ?? $this->today(), [], pluginId: $this->plugin->id->value);
        $recorded = $this->app->make(ActorContext::class)->actingAs(FakeActorContext::job('queuedJob:workIncomingWebhooks'), fn (): mixed => DB::transaction(fn (): mixed => $this->app->make(Ledger::class)->recordAwaitingDecision($payment)));
        $this->assertInstanceOf(Payment::class, $recorded);

        return $recorded;
    }

    /**
     * Write a transaction a plugin listed, as the reading job does.
     *
     * @param  InstalledPlugin  $plugin  The plugin.
     * @param  PaymentTransactionType  $type  A charge or a refund.
     * @param  string  $reference  The company's id for it.
     * @param  int  $amount  What moved, in cents.
     * @param  ?\DateTimeImmutable  $at  When the company made it; now when null, so its day is today's.
     * @param  ?string  $charge  The charge a refund gives back from.
     */
    private function list(InstalledPlugin $plugin, PaymentTransactionType $type, string $reference, int $amount, ?\DateTimeImmutable $at = null, ?string $charge = null): void
    {
        $transaction = new PaymentTransaction($reference, $type, $charge, new Money($amount, 'USD'), $at ?? Carbon::now()->toDateTimeImmutable());
        $written = $this->app->make(ActorContext::class)->actingAs(FakeActorContext::job('queuedJob:'.ReadProviderTransactions::key()),
            fn (): int => $this->app->make(ProviderTransactions::class)->recordAll($this->recordId($plugin), [$transaction]));
        $this->assertSame(1, $written);
    }

    /**
     * Mark the plugin's transactions read up to a moment after now.
     *
     * @param  InstalledPlugin  $plugin  The plugin.
     */
    private function readUpToDate(InstalledPlugin $plugin): void
    {
        $this->app->make(ReadInMarks::class)->moveTo($this->recordId($plugin), ReadInType::Transactions, Carbon::now()->addHour()->toDateTimeImmutable());
    }

    /**
     * The differences of the last week up to now, of one plugin.
     *
     * @param  ?InstalledPlugin  $plugin  The plugin; the test's when null.
     * @return list<ReportRowValues>
     */
    private function rows(?InstalledPlugin $plugin = null): array
    {
        return $this->definition()->rows($this->weekOf($plugin ?? $this->plugin), 100);
    }

    /**
     * The query of the last week up to now, of one plugin.
     *
     * @param  InstalledPlugin  $plugin  The plugin.
     */
    private function weekOf(InstalledPlugin $plugin): ReportQuery
    {
        $days = $this->app->make(MembershipDays::class);

        return new ReportQuery(Carbon::parse($days->today())->subDays(6)->format('Y-m-d'), $days->today(), $days->momentOf($days->today()), ['pluginId' => $plugin->id->value]);
    }

    /**
     * A report's definition, made now, so it reads the plugins and the settings as they stand.
     *
     * @param  class-string<ReconciliationDifferencesReport|PayoutReconciliationReport>  $report  The report's class.
     */
    private function definition(string $report = ReconciliationDifferencesReport::class): ReconciliationDifferencesReport|PayoutReconciliationReport
    {
        $this->app->forgetInstance(Reconciliation::class);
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
        return array_map(fn (ReportRowValues $row): string => $this->text($row, 'type'), $rows);
    }

    /**
     * A cell of a row that holds text.
     *
     * @param  ReportRowValues  $row  The row.
     * @param  string  $column  The column's key.
     */
    private function text(ReportRowValues $row, string $column): string
    {
        $value = $row->cells[$column] ?? null;
        $this->assertIsString($value, "The row's {$column} is text.");

        return $value;
    }

    /**
     * Today, in the organization's time zone.
     */
    private function today(): string
    {
        return $this->app->make(MembershipDays::class)->today();
    }

    /**
     * The row key of a plugin's record.
     *
     * @param  InstalledPlugin  $plugin  The plugin.
     */
    private function recordId(InstalledPlugin $plugin): int
    {
        $this->assertNotNull($plugin->recordId);

        return $plugin->recordId;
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
     * The fake's manifest of a plugin that lists its transactions and reports no payouts.
     *
     * @return array{abilities: list<string>}
     */
    private static function listingOnly(): array
    {
        return ['abilities' => array_values(array_map(static fn (PaymentAbility $ability): string => $ability->value, array_filter(PaymentAbility::cases(), static fn (PaymentAbility $ability): bool => $ability !== PaymentAbility::ReportsSettlements)))];
    }

    /**
     * Place an import source and install it, so a payment it brought names it.
     */
    private function importSource(): InstalledPlugin
    {
        $this->swap(HeldRecords::class, new HeldRecords);
        $name = $this->folders->place([
            'capability' => 'importSourceInterface',
            'contractVersion' => '3',
            'class' => HeldImportSource::class,
            'abilities' => ['readsPeople', 'readsMemberships', 'readsInvoices', 'readsPayments'],
            'settings' => [],
            'leastAuthority' => null,
            'webhook' => null,
            'listensTo' => [],
        ]);
        $this->swap(PluginFolders::class, new PluginFolders([$this->folders->root, base_path('tests/Support/Integrations/Plugins')], $this->app->make(LoggerInterface::class)));
        $this->app->forgetInstance(PluginRegistry::class);

        return $this->enable($name);
    }
}
