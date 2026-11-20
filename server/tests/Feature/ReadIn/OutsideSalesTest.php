<?php

declare(strict_types=1);

namespace Tests\Feature\ReadIn;

use App\Contracts\Capabilities\PaymentOutsidePayment;
use App\Contracts\Memberships\Memberships;
use App\Contracts\Memberships\MembershipStandings;
use App\Contracts\People\PersonMerger;
use App\Contracts\People\PersonRecords;
use App\Contracts\People\SignInAddresses;
use App\Enums\Imports\ImportLinkType;
use App\Enums\Integrations\PluginState;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Ledger\LedgerInvoiceType;
use App\Enums\Ledger\LedgerPaymentMethod;
use App\Models\Imports\ImportLink;
use App\Models\Integrations\PluginRecord;
use App\Models\Ledger\Credit;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\Payment;
use App\Models\Memberships\Membership;
use App\Models\People\Person;
use App\Models\ReadIn\OutsideSale;
use App\Models\ReadIn\OutsideSaleRefund;
use App\Services\Access\AccessDecision;
use App\Services\Audit\MigrationWindow;
use App\Services\Imports\ImportedPaymentDetails;
use App\Services\Ledger\Ledger;
use App\Services\Ledger\LedgerReader;
use App\Services\LegacySubscriptions\LegacySubscriptionPayments;
use App\Services\Memberships\MembershipDays;
use App\Services\ReadIn\OutsideSaleReading;
use App\Services\ReadIn\OutsideSales;
use App\Services\ReadIn\OutsideSalesReport;
use App\Services\ReadIn\OutsideSalesTable;
use App\Services\ReadIn\ReadInReferenceHolder;
use App\Support\Access\AccessQuestion;
use App\Support\ActedBy;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Ledger\DueItem;
use App\Support\Ledger\NewInvoice;
use App\Support\Ledger\NewPayment;
use App\Support\Ledger\PricedLine;
use App\Support\Memberships\Money;
use App\Support\People\NewPerson;
use App\Support\Refusal;
use App\Support\Reports\ReportQuery;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Psr\Log\LoggerInterface;
use Tests\Feature\PaymentReports\PaymentReportsTestCase;
use Tests\Support\FakeActorContext;
use Tests\Support\MemoryLogger;

/**
 * The sales taken at a payment company outside this system, read in (docs/design.md PAY-61 to PAY-63,
 * PAY-18, MEM-14, P7): each written once with every value it was read with, a sale read again written
 * nowhere but for what more was given back of it, which is one refund of the difference on the day it went
 * back; a payment this system started at the company written nowhere; the member it belongs to found once,
 * only where exactly one member is on file for the customer's address; a merge moving it to the person kept;
 * and nobody's standing, invoices, credit or access changed by it.
 */
final class OutsideSalesTest extends PaymentReportsTestCase
{
    private MemoryLogger $log;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::now()->startOfSecond());
        $this->log = new MemoryLogger;
        $this->app->instance(LoggerInterface::class, $this->log);
        $this->app->forgetInstance(OutsideSales::class);
    }

    public function test_a_sale_is_written_once_with_each_value_however_often_it_is_read_and_nothing_reaches_the_ledger(): void
    {
        $plugin = $this->fakePlugin();
        $at = $this->hoursAgo(5);
        $payment = $this->payment('sq-sale-whole', 2_500, $at, tax: 175, donation: 1_000, place: 'Front desk');
        $ledger = $this->ledgerCounts();

        $first = $this->record($plugin, $payment);
        $second = $this->record($plugin, $payment);

        $this->assertCount(1, $first);
        $this->assertSame([], $second, 'A sale read twice is one row.');
        $sale = $this->sales()->find($this->keyOf($plugin), 'sq-sale-whole');
        $this->assertNotNull($sale);
        $this->assertSame(
            ['USD', 2_500, 175, 1_000, 'Front desk', null, $at->getTimestamp(), $this->app->make(MembershipDays::class)->dayOf($at)],
            [$sale->currency, $sale->amount, $sale->tax, $sale->donation, $sale->place, $sale->person_id, $sale->sold_at->getTimestamp(), $sale->sold_on],
        );
        $this->assertSame([], $this->sales()->refundsOf($sale));
        $this->assertSame($ledger, $this->ledgerCounts(), 'Nothing is written to the ledger.');
        $this->assertSame(1, DB::table('audit_entries')->where('record_public_id', $sale->public_id)->where('action', 'created')->count(), 'A sale is written through the audit path, once.');
        $this->assertSame(1, $this->stored(OutsideSale::class)->where('plugin_id', $this->keyOf($plugin))->count());
    }

    public function test_more_given_back_is_one_refund_of_the_difference_on_the_day_it_changed_and_the_same_again_writes_nothing(): void
    {
        $plugin = $this->fakePlugin();
        $at = $this->hoursAgo(72);
        $this->record($plugin, $this->payment('sq-sale-back', 2_500, $at, tax: 175, donation: 1_000));
        $changed = $this->hoursAgo(30);

        $written = $this->record($plugin, $this->payment('sq-sale-back', 2_500, $at, tax: 175, donation: 1_000, givenBack: 1_200, givenBackTax: 70, givenBackDonation: 1_000, changedAt: $changed));
        $again = $this->record($plugin, $this->payment('sq-sale-back', 2_500, $at, tax: 175, donation: 1_000, givenBack: 1_200, givenBackTax: 70, givenBackDonation: 1_000, changedAt: $changed));
        $more = $this->record($plugin, $this->payment('sq-sale-back', 2_500, $at, tax: 175, donation: 1_000, givenBack: 2_000, givenBackTax: 140, givenBackDonation: 1_000, changedAt: $this->hoursAgo(2)));

        $this->assertCount(1, $written);
        $this->assertInstanceOf(OutsideSaleRefund::class, $written[0]);
        $this->assertSame([], $again, 'Read again unchanged, nothing is written.');
        $this->assertCount(1, $more);
        $sale = $this->sales()->find($this->keyOf($plugin), 'sq-sale-back');
        $this->assertNotNull($sale);
        $days = $this->app->make(MembershipDays::class);
        $this->assertSame(
            [[1_200, 70, 1_000, $changed->getTimestamp(), $days->dayOf($changed)], [800, 70, null, $this->hoursAgo(2)->getTimestamp(), $days->dayOf($this->hoursAgo(2))]],
            array_map(static fn (OutsideSaleRefund $refund): array => [$refund->amount, $refund->tax, $refund->donation, $refund->refunded_at->getTimestamp(), $refund->refunded_on], $this->sales()->refundsOf($sale)),
            'Each refund is the difference, its tax and its donation too, none below nothing, at the time the company last changed the sale.',
        );
        $this->assertSame([2_500, 175, 1_000], [$sale->amount, $sale->tax, $sale->donation], 'The sale itself is never changed.');
    }

    public function test_less_given_back_than_the_refunds_hold_writes_nothing_and_warns(): void
    {
        $plugin = $this->fakePlugin();
        $at = $this->hoursAgo(48);
        $this->record($plugin, $this->payment('sq-sale-less', 2_000, $at, givenBack: 1_500));

        $written = $this->record($plugin, $this->payment('sq-sale-less', 2_000, $at, givenBack: 500));

        $this->assertSame([], $written);
        $sale = $this->sales()->find($this->keyOf($plugin), 'sq-sale-less');
        $this->assertNotNull($sale);
        $this->assertSame([1_500], array_map(static fn (OutsideSaleRefund $refund): int => $refund->amount, $this->sales()->refundsOf($sale)));
        $warnings = array_values(array_filter($this->log->entries(), static fn (array $entry): bool => $entry['level'] === 'warning'));
        $this->assertCount(1, $warnings);
        $this->assertSame(['sale' => $sale->public_id, 'values' => ['amount']], $warnings[0]['context'], 'The warning names the sale by its public id and the sum that shrank, never an amount.');
    }

    public function test_more_tax_given_back_with_the_same_amount_is_one_refund_of_the_tax_alone(): void
    {
        $plugin = $this->fakePlugin();
        $at = $this->hoursAgo(48);
        $this->record($plugin, $this->payment('sq-sale-tax-later', 2_140, $at, tax: 140, givenBack: 2_140));

        $written = $this->record($plugin, $this->payment('sq-sale-tax-later', 2_140, $at, tax: 140, givenBack: 2_140, givenBackTax: 140, changedAt: $this->hoursAgo(2)));
        $again = $this->record($plugin, $this->payment('sq-sale-tax-later', 2_140, $at, tax: 140, givenBack: 2_140, givenBackTax: 140, changedAt: $this->hoursAgo(2)));

        $this->assertCount(1, $written);
        $this->assertSame([], $again, 'Read again, nothing more is written.');
        $sale = $this->sales()->find($this->keyOf($plugin), 'sq-sale-tax-later');
        $this->assertNotNull($sale);
        $this->assertSame(
            [[2_140, null, null], [0, 140, null]],
            array_map(static fn (OutsideSaleRefund $refund): array => [$refund->amount, $refund->tax, $refund->donation], $this->sales()->refundsOf($sale)),
            'The tax given back a read later is written for itself, with nothing of the amount.',
        );
    }

    public function test_a_sale_changed_at_the_company_is_kept_as_written_and_warns_once(): void
    {
        $plugin = $this->fakePlugin();
        $at = $this->hoursAgo(10);
        $this->record($plugin, $this->payment('sq-sale-edited', 1_500, $at, tax: 105, place: 'Front desk'));

        $written = $this->record($plugin, $this->payment('sq-sale-edited', 1_800, $at, tax: 105, place: 'Front desk'));

        $this->assertSame([], $written);
        $sale = $this->sales()->find($this->keyOf($plugin), 'sq-sale-edited');
        $this->assertNotNull($sale);
        $this->assertSame([1_500, 105, 'Front desk'], [$sale->amount, $sale->tax, $sale->place], 'The row stays as it was written.');
        $warnings = array_values(array_filter($this->log->entries(), static fn (array $entry): bool => $entry['level'] === 'warning'));
        $this->assertCount(1, $warnings);
        $this->assertSame(['sale' => $sale->public_id, 'values' => ['amount']], $warnings[0]['context'], 'The warning names the sale and what differs, never an amount.');
    }

    public function test_a_sale_first_read_with_money_given_back_is_written_with_its_refund_at_the_read_where_the_company_gives_no_change_time(): void
    {
        $plugin = $this->fakePlugin();
        $at = $this->hoursAgo(26);

        $written = $this->record($plugin, $this->payment('sq-sale-already', 3_000, $at, tax: 210, givenBack: 3_000, givenBackTax: 210));

        $this->assertCount(2, $written);
        [$sale, $refund] = $written;
        $this->assertInstanceOf(OutsideSale::class, $sale);
        $this->assertInstanceOf(OutsideSaleRefund::class, $refund);
        $this->assertSame([3_000, 210, null], [$refund->amount, $refund->tax, $refund->donation]);
        $this->assertSame([Carbon::now()->getTimestamp(), $this->app->make(MembershipDays::class)->today()], [$refund->refunded_at->getTimestamp(), $refund->refunded_on], 'With no change time, the refund is at the moment of the read.');
        $this->assertSame($sale->id, $refund->outside_sale_id);
    }

    public function test_a_payment_this_system_started_is_written_nowhere_and_another_plugins_charge_does_not_stop_one(): void
    {
        $paid = $this->paid([1800]);
        $plugin = $paid['plugin'];
        $charge = $paid['charge'];
        $companyId = (string) $charge->company_reference;
        $other = $this->fakePlugin();

        $carryingReference = $this->record($plugin, new PaymentOutsidePayment('sq-own-marked', 'mh-own-'.bin2hex(random_bytes(8)), new Money(1_800, 'USD'), null, $this->hoursAgo(3)));
        $aCharge = $this->record($plugin, $this->payment($companyId, 1_800, $this->hoursAgo(3)));
        $chargesId = $this->record($plugin, new PaymentOutsidePayment('sq-own-public', $charge->public_id, new Money(1_800, 'USD'), null, $this->hoursAgo(3)));
        $elsewhere = $this->record($other, $this->payment($companyId, 1_800, $this->hoursAgo(3)));

        $this->assertSame([[], [], []], [$carryingReference, $aCharge, $chargesId], 'Each is on the ledger already, through its charge.');
        $this->assertSame(0, $this->stored(OutsideSale::class)->where('plugin_id', $this->keyOf($plugin))->count());
        $this->assertCount(1, $elsewhere, 'A charge of another plugin with the same company id does not stop it.');
        $this->assertSame(
            [['companyReference' => 'sq-own-marked'], ['companyReference' => $companyId], ['companyReference' => 'sq-own-public']],
            array_values(array_map(static fn (array $entry): array => $entry['context'], array_filter($this->log->entries(), static fn (array $entry): bool => $entry['level'] === 'debug' && str_contains($entry['message'], 'started')))),
            'Each one skipped is logged with the company\'s id alone.',
        );
    }

    public function test_a_payment_the_ledger_holds_as_a_subscriptions_or_an_imports_is_written_nowhere_and_a_true_sale_is_written(): void
    {
        $plugin = $this->fakePlugin();
        $subscribed = 'PAYSUBLEDGER'.strtoupper(bin2hex(random_bytes(4)));
        $imported = 'PAYIMPORTED'.strtoupper(bin2hex(random_bytes(4)));
        $true = 'PAYREGISTER'.strtoupper(bin2hex(random_bytes(4)));
        $this->subscriptionPayment($plugin, $subscribed, 2_500);
        $this->importedPayment($imported, 1_800);

        $written = $this->sales()->recordAll($this->keyOf($plugin), [
            $this->payment($subscribed, 2_500, $this->hoursAgo(3)),
            $this->payment($imported, 1_800, $this->hoursAgo(3)),
            $this->payment($true, 900, $this->hoursAgo(3)),
        ]);

        $this->assertSame([$true], array_map(static fn (OutsideSale|OutsideSaleRefund $row): string => $row instanceof OutsideSale ? $row->company_reference : 'refund', $written), 'Only the sale the ledger does not hold is written.');
        $this->assertSame(0, $this->stored(OutsideSale::class)->whereIn('company_reference', [$subscribed, $imported])->count(), 'A legacy subscription\'s payment and an imported payment are on the ledger already.');
    }

    public function test_the_one_member_on_file_for_the_customers_address_is_the_sales_person(): void
    {
        $plugin = $this->fakePlugin();
        $member = $this->people->withSignIn();
        $this->fixture->inGoodStanding(holder: $member);

        $this->record($plugin, $this->payment('sq-member', 1_000, $this->hoursAgo(1), address: strtoupper($this->addressOf($member)), customer: 'CUST-MEMBER-1'));

        $sale = $this->sales()->find($this->keyOf($plugin), 'sq-member');
        $this->assertSame($member->id, $sale?->person_id);
        $this->assertNothingOfTheCustomerKept('sq-member', $this->addressOf($member), 'CUST-MEMBER-1');
    }

    public function test_a_sale_belongs_to_nobody_without_exactly_one_member_on_file(): void
    {
        $plugin = $this->fakePlugin();
        $shared = 'shared-'.bin2hex(random_bytes(5)).'@example.org';
        foreach ([$this->brought($shared), $this->brought(strtoupper($shared))] as $holder) {
            $this->fixture->inGoodStanding(holder: $holder);
        }
        $nonmember = $this->people->withSignIn();
        $at = $this->hoursAgo(1);

        $this->record($plugin, $this->payment('sq-two-members', 1_000, $at, address: $shared));
        $this->record($plugin, $this->payment('sq-nonmember', 1_000, $at, address: $this->addressOf($nonmember)));
        $this->record($plugin, $this->payment('sq-no-address', 1_000, $at));
        $this->record($plugin, $this->payment('sq-nobody', 1_000, $at, address: 'nobody-'.bin2hex(random_bytes(5)).'@example.org'));

        foreach (['sq-two-members' => 'Two members on file', 'sq-nonmember' => 'A person on file who holds no membership', 'sq-no-address' => 'No address', 'sq-nobody' => 'An address of nobody'] as $id => $case) {
            $sale = $this->sales()->find($this->keyOf($plugin), $id);
            $this->assertNotNull($sale, $case);
            $this->assertNull($sale->person_id, $case.': the sale belongs to nobody.');
        }
    }

    public function test_a_person_whose_membership_has_ended_at_the_sales_moment_is_not_matched(): void
    {
        $plugin = $this->fakePlugin();
        $person = $this->people->withSignIn();
        $membership = $this->fixture->inGoodStanding(holder: $person);
        $this->assertInstanceOf(Membership::class, $this->app->make(Memberships::class)->end($membership, null, 'Ended early.', ActedBy::system()));

        $this->record($plugin, $this->payment('sq-ended-member', 1_000, $this->hoursAgo(0), address: $this->addressOf($person)));

        $sale = $this->sales()->find($this->keyOf($plugin), 'sq-ended-member');
        $this->assertNotNull($sale);
        $this->assertNull($sale->person_id, 'A membership ended at the sale\'s moment makes nobody a member.');
    }

    public function test_the_person_is_not_looked_up_again_for_a_sale_already_written(): void
    {
        $plugin = $this->fakePlugin();
        $person = $this->people->withSignIn();
        $at = $this->hoursAgo(3);
        $this->record($plugin, $this->payment('sq-later-member', 1_000, $at, address: $this->addressOf($person)));
        $this->fixture->inGoodStanding(holder: $person);

        $this->record($plugin, $this->payment('sq-later-member', 1_000, $at, address: $this->addressOf($person), givenBack: 400, changedAt: $this->hoursAgo(1)));

        $sale = $this->sales()->find($this->keyOf($plugin), 'sq-later-member');
        $this->assertNotNull($sale);
        $this->assertNull($sale->person_id, 'The person is found on the first write alone.');
        $this->assertCount(1, $this->sales()->refundsOf($sale));
    }

    public function test_a_merge_moves_a_sale_to_the_person_kept(): void
    {
        $plugin = $this->fakePlugin();
        $merged = $this->people->withSignIn();
        $this->fixture->inGoodStanding(holder: $merged);
        $kept = $this->people->person();
        $this->record($plugin, $this->payment('sq-merged', 1_000, $this->hoursAgo(1), address: $this->addressOf($merged)));
        $sale = $this->sales()->find($this->keyOf($plugin), 'sq-merged');
        $this->assertSame($merged->id, $sale?->person_id);
        $sequence = (int) DB::table('audit_entries')->max('sequence');

        $this->assertInstanceOf(Person::class, $this->app->make(PersonMerger::class)->merge($kept, $merged, $merged));

        $moved = $this->stored(OutsideSale::class)->whereKey($sale->id)->sole();
        $this->assertSame($kept->id, $moved->person_id);
        $this->assertSame([1_000, $sale->sold_on], [$moved->amount, $moved->sold_on], 'Nothing else of it moves.');
        $this->assertSame(1, DB::table('audit_entries')->where('sequence', '>', $sequence)->where('record_public_id', $sale->public_id)->where('action', 'updated')->count(), 'The move is written through the audit path.');
    }

    public function test_a_members_sale_leaves_their_standing_invoices_credit_and_access_as_they_were(): void
    {
        $plugin = $this->fakePlugin();
        $member = $this->people->withSignIn();
        $this->fixture->inGoodStanding(holder: $member);
        $this->ledgerRows->invoice($member, [4_000]);
        $this->assertInstanceOf(Credit::class, DB::transaction(fn (): mixed => $this->ledger()->giveCredit($member, $this->ledgerRows->money(700), 'Goodwill.')));
        $before = $this->stateOf($member);
        $this->hooks->announced = [];

        $this->record($plugin, $this->payment('sq-member-state', 4_000, $this->hoursAgo(1), address: $this->addressOf($member), donation: 500));
        $this->record($plugin, $this->payment('sq-member-state', 4_000, $this->hoursAgo(1), address: $this->addressOf($member), donation: 500, givenBack: 4_000, givenBackDonation: 500, changedAt: $this->hoursAgo(0)));

        $this->assertSame($member->id, $this->sales()->find($this->keyOf($plugin), 'sq-member-state')?->person_id);
        $this->assertEquals($before, $this->stateOf($member), 'The standing, the invoices, the credit and the access decision are as they were.');
        $this->assertSame([], $this->hooks->announced, 'Nothing of a sale is announced.');
    }

    public function test_while_the_migration_is_pending_a_merge_still_runs_and_the_report_and_the_reading_find_nothing(): void
    {
        $merged = $this->people->person();
        $kept = $this->people->person();
        $window = $this->app->make(MigrationWindow::class);

        DB::beginTransaction();
        try {
            $window->during(static function (): void {
                DB::statement('DROP TABLE outside_sale_refunds');
                DB::statement('DROP TABLE outside_sales');
            });
            $this->tableAsked();

            $this->assertInstanceOf(Person::class, $this->app->make(PersonMerger::class)->merge($kept, $merged));
            $this->assertNull($this->app->make(OutsideSaleReading::class)->readAll());
            $days = $this->app->make(MembershipDays::class);
            $this->assertSame([], $this->app->make(OutsideSalesReport::class)->rows(new ReportQuery($days->today(), $days->today(), $days->momentOf($days->today())), 10));
            $this->assertFalse(DB::getSchemaBuilder()->hasTable('outside_sales'), 'Nothing asked of a table that is not there.');
        } finally {
            DB::rollBack();
            $this->tableAsked();
        }
    }

    /**
     * Write a payment as the reading does.
     *
     * @param  InstalledPlugin  $plugin  The plugin that reported it.
     * @param  PaymentOutsidePayment  $payment  The payment.
     * @return list<OutsideSale|OutsideSaleRefund>
     */
    private function record(InstalledPlugin $plugin, PaymentOutsidePayment $payment): array
    {
        return $this->sales()->record($this->keyOf($plugin), $payment);
    }

    /**
     * A payment of a subscription the plugin's company runs itself, on the ledger as the legacy
     * subscriptions record one.
     *
     * @param  InstalledPlugin  $plugin  The plugin.
     * @param  string  $companyId  The company's id for the payment.
     * @param  int  $amount  How much, in cents.
     */
    private function subscriptionPayment(InstalledPlugin $plugin, string $companyId, int $amount): void
    {
        $payment = new NewPayment($this->people->person(), new Money($amount, 'USD'), LedgerPaymentMethod::Plugin, LegacySubscriptionPayments::reference($plugin, $companyId), $this->app->make(MembershipDays::class)->today(), [], pluginId: $plugin->id->value);
        $recorded = $this->actors->actingAs(FakeActorContext::job('queuedJob:workIncomingWebhooks'), fn (): mixed => DB::transaction(fn (): Payment|Refusal => $this->app->make(Ledger::class)->recordAwaitingDecision($payment)));
        $this->assertInstanceOf(Payment::class, $recorded);
    }

    /**
     * A payment the import brought, with the payment company's id the source gave for it.
     *
     * @param  string  $companyId  The company's id for the payment.
     * @param  int  $amount  How much, in cents.
     */
    private function importedPayment(string $companyId, int $amount): void
    {
        $payer = $this->people->person();
        $line = new PricedLine(new DueItem(InvoiceLineType::Fee, $payer->public_id, 'A fee brought from before', new Money($amount, 'USD')));
        $payment = $this->actors->actingAs(self::importActor(), fn (): mixed => DB::transaction(function () use ($payer, $line, $amount, $companyId): Payment {
            $invoice = $this->ledger()->bringInvoice(new NewInvoice($payer, LedgerInvoiceType::ByHand, [$line], $this->ledgerRows->day(0), originKey: 'import.invoice.'.$payer->public_id));
            $this->assertInstanceOf(Invoice::class, $invoice);
            $payment = $this->ledger()->bringPayment(new NewPayment($payer, new Money($amount, 'USD'), LedgerPaymentMethod::Plugin, 'import.payment.'.$payer->public_id, $this->ledgerRows->day(0), $this->linesOf($invoice)));
            $this->assertInstanceOf(Payment::class, $payment);
            $this->app->make(ImportedPaymentDetails::class)->keep($payment, $companyId, null, []);

            return $payment;
        }));
        $this->assertInstanceOf(Payment::class, $payment);
    }

    /**
     * A payment taken at the register, in cents of dollars.
     *
     * @param  string  $id  The company's id for it.
     * @param  int  $amount  What was taken.
     * @param  \DateTimeImmutable  $at  When.
     * @param  ?int  $tax  The tax collected.
     * @param  ?int  $donation  What of it was a donation.
     * @param  ?string  $place  Where.
     * @param  ?string  $address  The customer's email address.
     * @param  ?string  $customer  The company's id for the customer.
     * @param  ?int  $givenBack  What was given back so far.
     * @param  ?int  $givenBackTax  The tax given back.
     * @param  ?int  $givenBackDonation  What of the donation was given back.
     * @param  ?\DateTimeImmutable  $changedAt  When the company last changed it.
     */
    private function payment(string $id, int $amount, \DateTimeImmutable $at, ?int $tax = null, ?int $donation = null, ?string $place = null, ?string $address = null, ?string $customer = null, ?int $givenBack = null, ?int $givenBackTax = null, ?int $givenBackDonation = null, ?\DateTimeImmutable $changedAt = null): PaymentOutsidePayment
    {
        $money = static fn (?int $cents): ?Money => $cents === null ? null : new Money($cents, 'USD');

        return new PaymentOutsidePayment($id, null, new Money($amount, 'USD'), $money($tax), $at, $place, $address, $customer, $money($givenBack), $money($givenBackTax), $money($donation), $money($givenBackDonation), $changedAt);
    }

    /**
     * A moment some hours before now, to the second.
     *
     * @param  int  $hours  How many.
     */
    private function hoursAgo(int $hours): \DateTimeImmutable
    {
        return Carbon::now()->subHours($hours)->toDateTimeImmutable();
    }

    /**
     * The writer, as the container gives it.
     */
    private function sales(): OutsideSales
    {
        return $this->app->make(OutsideSales::class);
    }

    /**
     * A plugin's row key.
     *
     * @param  InstalledPlugin  $plugin  The plugin.
     */
    private function keyOf(InstalledPlugin $plugin): int
    {
        $this->assertNotNull($plugin->recordId);

        return $plugin->recordId;
    }

    /**
     * The address a person signs in with.
     *
     * @param  Person  $person  The person.
     */
    private function addressOf(Person $person): string
    {
        $address = $this->app->make(SignInAddresses::class)->of($person)?->value;
        $this->assertIsString($address);

        return $address;
    }

    /**
     * A new person the move from the old system brought, who signs in with no address and holds this one
     * confirmed, so the address is on file for them.
     *
     * @param  string  $address  The address.
     */
    private function brought(string $address): Person
    {
        $records = $this->app->make(PersonRecords::class);

        return DB::transaction(static function () use ($records, $address): Person {
            $person = $records->create(new NewPerson('Sample Holder', email: $address, emailConfirmed: true));
            $source = new PluginRecord(['name' => 'Source'.bin2hex(random_bytes(4)), 'state' => PluginState::InUse, 'manifest_version' => '1.0.0', 'manifest_hash' => str_repeat('a', 64)]);
            $source->save();
            (new ImportLink(['plugin_id' => $source->id, 'type' => ImportLinkType::Person, 'source_reference' => 'p-'.bin2hex(random_bytes(5)), 'person_id' => $person->id]))->save();

            return $person;
        });
    }

    /**
     * That neither table, nor the audit trail of a sale, holds the customer's address or id at the company.
     *
     * @param  string  $id  The company's id for the sale.
     * @param  string  $address  The customer's address.
     * @param  string  $customer  The company's id for the customer.
     */
    private function assertNothingOfTheCustomerKept(string $id, string $address, string $customer): void
    {
        $sale = $this->stored(OutsideSale::class)->where('company_reference', $id)->sole();
        foreach ([$address, strtoupper($address), $customer] as $secret) {
            $this->assertSame(0, DB::table('outside_sales')->where('id', $sale->id)->whereRaw('row_to_json(outside_sales)::text ILIKE ?', ['%'.$secret.'%'])->count(), 'The sale keeps nothing of the customer.');
            $this->assertSame(0, DB::table('audit_entries')->where('record_public_id', $sale->public_id)->whereRaw('row_to_json(audit_entries)::text ILIKE ?', ['%'.$secret.'%'])->count(), 'Its audit entry keeps nothing of the customer.');
        }
        foreach ($this->log->entries() as $entry) {
            $this->assertFalse(str_contains(strtolower((string) json_encode($entry)), strtolower($customer)) || str_contains(strtolower((string) json_encode($entry)), strtolower($address)), 'No log line names the customer.');
        }
    }

    /**
     * Where a person stands, what they owe and have to spend, and what the access decision answers them.
     *
     * @param  Person  $person  The person.
     * @return array<string, mixed>
     */
    private function stateOf(Person $person): array
    {
        $fresh = $this->stored(Person::class)->whereKey($person->id)->sole();
        $answer = $this->app->make(AccessDecision::class)->decide(new AccessQuestion($fresh, Carbon::now()->toDateTimeImmutable(), true));

        return [
            'standing' => $this->app->make(MembershipStandings::class)->personNow($fresh)->standing,
            'invoices' => $this->stored(Invoice::class)->where('payer_person_id', $person->id)->orderBy('id')->get()->map(static fn (Invoice $invoice): array => $invoice->getAttributes())->all(),
            'credit' => array_map(static fn (array $entry): array => array_map(static fn (Credit|int $value): mixed => $value instanceof Credit ? $value->getAttributes() : $value, $entry), $this->app->make(LedgerReader::class)->creditsToSpend($fresh)),
            'access' => [$answer->allowed, $answer->reasons],
        ];
    }

    /**
     * How many rows the ledger holds.
     *
     * @return list<int>
     */
    private function ledgerCounts(): array
    {
        return array_map(static fn (string $table): int => DB::table($table)->count(), ['payments', 'refunds', 'credits', 'invoices', 'payment_allocations']);
    }

    /**
     * Ask anew whether the tables are there: a new guard, and the services that hold one made again.
     */
    private function tableAsked(): void
    {
        $this->app->instance(OutsideSalesTable::class, new OutsideSalesTable($this->app->make(ConnectionResolverInterface::class)));
        foreach ([ReadInReferenceHolder::class, OutsideSaleReading::class, OutsideSalesReport::class] as $holding) {
            $this->app->forgetInstance($holding);
        }
    }
}
