<?php

declare(strict_types=1);

namespace Tests\Feature\Ledger;

use App\Contracts\People\HouseholdRepository;
use App\Contracts\People\PersonRepository;
use App\Enums\Catalogue\Permission;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Ledger\LedgerAdjustmentType;
use App\Jobs\Reports\RunHeavyReport;
use App\Models\Ledger\Credit;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\InvoiceAdjustment;
use App\Models\Ledger\Refund;
use App\Models\Memberships\Membership;
use App\Models\People\Household;
use App\Models\People\Person;
use App\Services\Ledger\LedgerReader;
use App\Support\ActedBy;
use App\Support\Ledger\LedgerReferences;
use App\Support\Ledger\NewRefund;
use App\Support\Ledger\RefundPart;
use App\Support\People\UpdateDetailsRequest;
use Illuminate\Support\Facades\DB;

/**
 * Whose a household's invoice is after the household's payer changes (docs/design.md MEM-2, PAY-5, PRM-15,
 * SEC-10, MEM-13), read through the API with the clock stopped: an invoice with nothing owed that money or
 * credit paid stays with whoever paid it last, for good; any other, unpaid, paid in part, or voided with no
 * money, passes to the household's present payer. Nothing is written at the change. Each case is read as
 * the former payer, the new payer, another adult of the household, an admin who reads people and one who
 * reads money alone; the lists and their payer filter, the report of invoices, and what each payer owes
 * follow the same rule, and `reassigned` and the kept name `raisedFor` are given as SEC-10 says.
 */
final class InvoicePayerChangeTest extends LedgerTestCase
{
    /** What each invoice of these tests comes to, in minor units. */
    private const int AMOUNT = 2500;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
    }

    public function test_an_invoice_paid_before_the_change_stays_with_its_payer_for_every_caller(): void
    {
        $family = $this->family();
        $invoice = $this->invoiceOf($family);
        $this->ledgerRows->pay($invoice);
        $rows = DB::table('invoices')->where('id', $invoice->id)->first();

        $this->changePayer($family['household'], $family['new']);

        $this->assertEquals($rows, DB::table('invoices')->where('id', $invoice->id)->first(), 'Nothing of the invoice is written at the change.');
        $this->assertWhose($invoice, $family, $family['former'], reassigned: false);
        $this->assertListed($invoice, $family['former'], $family['new']);
    }

    public function test_an_unpaid_invoice_passes_to_the_new_payer_who_is_told_it_was_reassigned_and_not_by_whom(): void
    {
        $family = $this->family();
        $invoice = $this->invoiceOf($family);

        $this->changePayer($family['household'], $family['new']);

        $this->assertWhose($invoice, $family, $family['new'], reassigned: true);
        $this->assertListed($invoice, $family['new'], $family['former']);
        $reader = $this->app->make(LedgerReader::class);
        $this->assertSame([self::AMOUNT, 0], [$reader->balance($family['new'])->owed->amount, $reader->balance($family['former'])->owed->amount]);
    }

    public function test_a_former_payer_who_left_the_household_is_refused_the_invoice_that_passed(): void
    {
        $family = $this->family();
        $moved = $this->invoiceOf($family);
        $kept = $this->invoiceOf($family);
        $this->ledgerRows->pay($kept);
        $this->changePayer($family['household'], $family['new']);
        $this->assertTrue($this->app->make(HouseholdRepository::class)->remove($family['household'], $family['former']));
        [, $asFormer] = $this->signedIn(person: $family['former']);

        $this->callOperation('GET', '/api/v1/invoices/'.$moved->public_id, headers: $asFormer)->assertStatus(403);
        $this->callOperation('GET', '/api/v1/invoices/'.$kept->public_id, headers: $asFormer)->assertStatus(200)->assertJsonPath('payer.id', $family['former']->public_id);
    }

    public function test_a_part_paid_invoice_passes_and_is_the_new_payers_once_they_pay_the_rest_and_the_part_paid_stays_the_former_payers(): void
    {
        $family = $this->family();
        $invoice = $this->invoiceOf($family);
        $part = $this->ledgerRows->pay($invoice, 1000);

        $this->changePayer($family['household'], $family['new']);
        $this->assertWhose($invoice, $family, $family['new'], reassigned: true);
        $rest = $this->ledgerRows->pay($invoice);

        $this->assertSame([$family['new']->id, 1500], [$rest->payer_person_id, $rest->amount]);
        $this->assertWhose($invoice, $family, $family['new'], reassigned: true);
        [, $asFormer] = $this->signedIn(person: $family['former']);
        $this->callOperation('GET', '/api/v1/payments/'.$part->public_id, headers: $asFormer)->assertStatus(200)->assertJsonPath('payer.id', $family['former']->public_id);
        [, $asNew] = $this->signedIn(person: $family['new']);
        $this->callOperation('GET', '/api/v1/payments/'.$rest->public_id, headers: $asNew)->assertStatus(200)->assertJsonPath('payer.id', $family['new']->public_id);
    }

    public function test_an_invoice_paid_by_credit_or_refunded_after_it_was_paid_stays_and_one_voided_with_no_money_passes(): void
    {
        $family = $this->family();
        $byCredit = $this->invoiceOf($family);
        $this->assertInstanceOf(Credit::class, $this->ledger()->giveCredit($family['former'], $this->ledgerRows->money(self::AMOUNT), 'Goodwill.'));
        $this->assertSame(self::AMOUNT, $this->ledger()->spendCredit($byCredit));
        $refunded = $this->invoiceOf($family);
        $payment = $this->ledgerRows->pay($refunded);
        $this->assertInstanceOf(Refund::class, $this->ledger()->refund(new NewRefund($payment, 'refund.'.$this->unknownId()->value, 'Given back.', [new RefundPart($this->linesOf($refunded)[0], self::AMOUNT)])));
        $voidedUnpaid = $this->invoiceOf($family);
        $this->assertInstanceOf(Invoice::class, $this->ledger()->voidWhole($voidedUnpaid, 'Raised in error.'));
        $voidedPaid = $this->invoiceOf($family);
        $this->ledgerRows->pay($voidedPaid);
        [$line] = $this->linesOf($voidedPaid);
        $this->assertInstanceOf(InvoiceAdjustment::class, $this->ledger()->adjust($voidedPaid, $line, LedgerAdjustmentType::Void, self::AMOUNT, 'Taken back.', ActedBy::system()));

        $this->changePayer($family['household'], $family['new']);

        foreach (['paid by credit' => [$byCredit, $family['former']], 'refunded' => [$refunded, $family['former']], 'voided after it was paid' => [$voidedPaid, $family['former']], 'voided with no money' => [$voidedUnpaid, $family['new']]] as $case => [$invoice, $whose]) {
            $this->assertSame($whose->id, $invoice->personKey(), $case);
            $this->assertSame($whose->id, $this->app->make(LedgerReader::class)->view($invoice)->payer->id, $case);
        }
    }

    public function test_a_household_whose_payer_changes_twice_leaves_each_invoice_with_the_payer_the_rule_names(): void
    {
        $family = $this->family();
        [$first, $second, $third] = [$family['former'], $family['new'], $family['other']];
        $paidByFirst = $this->invoiceOf($family);
        $this->ledgerRows->pay($paidByFirst);
        $unpaid = $this->invoiceOf($family);
        $paidBySecond = $this->invoiceOf($family);
        $partPaid = $this->invoiceOf($family);
        $this->ledgerRows->pay($partPaid, 500);

        $this->changePayer($family['household'], $second);
        $this->assertSame($second->id, $this->ledgerRows->pay($paidBySecond)->payer_person_id);
        $this->changePayer($family['household'], $third);
        $this->assertSame($third->id, $this->ledgerRows->pay($partPaid)->payer_person_id);

        $reader = $this->app->make(LedgerReader::class);
        foreach (['paid by the first payer' => [$paidByFirst, $first, false], 'unpaid throughout' => [$unpaid, $third, true], 'paid by the second payer' => [$paidBySecond, $second, true], 'part paid by the first and finished by the third' => [$partPaid, $third, true]] as $case => [$invoice, $whose, $reassigned]) {
            $this->assertSame($whose->id, $reader->view($invoice)->payer->id, $case);
            [, $as] = $this->signedIn(person: $whose);
            $this->callOperation('GET', '/api/v1/invoices/'.$invoice->public_id, headers: $as)->assertStatus(200)
                ->assertJsonPath('payer.id', $whose->public_id)->assertJsonPath('reassigned', $reassigned);
        }
    }

    public function test_each_payers_list_and_balance_hold_every_invoice_of_theirs_by_each_way_it_comes_to_them_and_none_of_another(): void
    {
        $family = $this->family();
        [$former, $new, $other] = [$family['former'], $family['new'], $family['other']];
        $raisedForNew = $this->ledgerRows->invoice($new, [self::AMOUNT + 100]);
        $paidByNew = $this->invoiceOf($family);
        $spentByNew = $this->invoiceOf($family);
        $owedByOther = $this->invoiceOf($family);
        $paidByFormer = $this->invoiceOf($family);
        $this->ledgerRows->pay($paidByFormer);
        $this->changePayer($family['household'], $new);
        $this->ledgerRows->pay($paidByNew);
        $this->assertInstanceOf(Credit::class, $this->ledger()->giveCredit($new, $this->ledgerRows->money(self::AMOUNT), 'Goodwill.'));
        $this->assertSame(self::AMOUNT, $this->ledger()->spendCredit($spentByNew));
        $this->changePayer($family['household'], $other);

        $expected = [
            'raised for the former payer and paid by them' => [$former, [$paidByFormer], 0],
            'raised for the new payer, and paid by a payment and by a credit of theirs' => [$new, [$raisedForNew, $paidByNew, $spentByNew], self::AMOUNT + 100],
            'owed through the household they pay for now' => [$other, [$owedByOther], self::AMOUNT],
        ];
        [, $admin] = $this->signedIn([Permission::MoneyInvoiceView, Permission::MoneyAccountView, Permission::MembersPersonView]);
        $reader = $this->app->make(LedgerReader::class);
        foreach ($expected as $case => [$payer, $invoices, $owed]) {
            $ids = array_map(static fn (Invoice $invoice): string => $invoice->public_id, $invoices);
            sort($ids);
            $listed = array_column((array) $this->callOperation('GET', '/api/v1/invoices?personId='.$payer->public_id, headers: $admin)->assertStatus(200)->json('items'), 'id');
            sort($listed);
            $this->assertSame($ids, $listed, $case);
            $this->assertSame($owed, $reader->balance($payer)->owed->amount, $case);
        }
    }

    public function test_the_report_of_invoices_names_whose_each_is_and_the_kept_name_only_on_the_row_of_the_person_it_was_raised_for(): void
    {
        $family = $this->family();
        $formerName = $family['former']->refresh()->legal_name;
        $paid = $this->invoiceOf($family);
        $this->ledgerRows->pay($paid);
        $moved = $this->invoiceOf($family);
        $this->changePayer($family['household'], $family['new']);
        [, $admin] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::MoneyInvoiceView, Permission::MoneyAccountView, Permission::MembersPersonView]);

        $rows = $this->reportRows('invoiceList', $admin);

        $this->assertSame([$family['former']->public_id, $formerName], $this->rowOf($rows, $paid), 'The paid invoice is the former payer\'s, with the name it keeps.');
        $this->assertSame([$family['new']->public_id, null], $this->rowOf($rows, $moved), 'The invoice that passed is the new payer\'s, and its row gives no kept name.');
    }

    public function test_aged_receivables_list_the_invoice_that_passed_under_the_new_payer_and_nothing_of_the_paid_one(): void
    {
        $family = $this->family();
        $this->ledgerRows->pay($this->invoiceOf($family));
        $this->invoiceOf($family, dueInDays: -40);
        $this->changePayer($family['household'], $family['new']);
        [, $admin] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::MoneyAccountView, Permission::MoneyInvoiceView, Permission::MembersPersonView]);

        $rows = $this->reportRows('agedReceivables', $admin);

        $people = array_column($rows, 'personId');
        $this->assertContains($family['new']->public_id, $people);
        $this->assertNotContains($family['former']->public_id, $people, 'A paid invoice adds nothing, and the one that passed is not the former payer\'s.');
    }

    public function test_an_invoice_that_stays_with_its_former_payer_is_refused_as_owing_nothing_when_paid_again(): void
    {
        $family = $this->family();
        $invoice = $this->invoiceOf($family);
        $this->ledgerRows->pay($invoice);
        $this->changePayer($family['household'], $family['new']);
        [, $asFormer] = $this->signedIn(person: $family['former']);

        $this->payInvoiceFromRead($invoice->public_id, $asFormer)->assertJsonPath('error.code', 'nothingOwed');
    }

    public function test_aged_receivables_for_a_past_day_name_the_former_payer_whose_money_paid_the_invoice_since(): void
    {
        $family = $this->family();
        $invoice = $this->invoiceOf($family);
        $owedOn = $this->ledgerRows->day(0);
        $this->travel(1)->days();
        $this->ledgerRows->pay($invoice);
        $this->changePayer($family['household'], $family['new']);
        [, $admin] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::MoneyAccountView, Permission::MoneyInvoiceView, Permission::MembersPersonView]);

        $people = array_column($this->reportRows('agedReceivables', $admin, ['on' => $owedOn]), 'personId');

        $this->assertContains($family['former']->public_id, $people, 'What was owed that day is named to whoever the invoice belongs to now: the former payer, who paid it.');
        $this->assertNotContains($family['new']->public_id, $people);
    }

    /**
     * Assert whose an invoice is for each caller: its payer, `reassigned`, and the kept name given only to
     * a caller who may see the person it was raised for; and that an admin with the money alone, who is
     * not shown its payer, is answered as for one not there, whoever it belongs to.
     *
     * @param  Invoice  $invoice  The invoice.
     * @param  array{household: Household, membership: Membership, former: Person, new: Person, other: Person}  $family  The household.
     * @param  Person  $whose  Who it belongs to now.
     * @param  bool  $reassigned  Whether that is someone other than the former payer, whom it was raised for.
     */
    private function assertWhose(Invoice $invoice, array $family, Person $whose, bool $reassigned): void
    {
        $formerName = (string) DB::table('invoices')->where('id', $invoice->id)->value('payer_legal_name');
        $path = '/api/v1/invoices/'.$invoice->public_id;
        [, $asOwner] = $this->signedIn(person: $whose);
        $own = $this->callOperation('GET', $path, headers: $asOwner)->assertStatus(200)
            ->assertJsonPath('payer.id', $whose->public_id)->assertJsonPath('reassigned', $reassigned);
        if ($reassigned) {
            $own->assertJsonMissingPath('raisedFor');
            $this->assertStringNotContainsString($formerName, (string) $own->getContent());
        } else {
            $own->assertJsonPath('raisedFor.legalName', $formerName);
        }
        [, $people] = $this->signedIn([Permission::MoneyInvoiceView, Permission::MoneyAccountView, Permission::MembersPersonView]);
        $this->callOperation('GET', $path, headers: $people)->assertStatus(200)->assertJsonPath('payer.id', $whose->public_id)
            ->assertJsonPath('reassigned', $reassigned)->assertJsonPath('raisedFor.id', $family['former']->public_id)->assertJsonPath('raisedFor.legalName', $formerName);
        [, $money] = $this->signedIn([Permission::MoneyInvoiceView]);
        $this->callOperation('GET', $path, headers: $money)->assertStatus(403);
        foreach (array_filter([$family['former'], $family['new'], $family['other']], static fn (Person $person): bool => $person->id !== $whose->id) as $adult) {
            [, $asAdult] = $this->signedIn(person: $adult);
            $read = $this->callOperation('GET', $path, headers: $asAdult)->assertStatus(200)->assertJsonPath('payer.id', $whose->public_id);
            if ($adult->id !== $family['former']->id) {
                $read->assertJsonMissingPath('raisedFor');
                $this->assertStringNotContainsString($formerName, (string) $read->getContent(), 'An adult of the household is not given the kept name of another.');
            }
        }
    }

    /**
     * Assert an invoice is on the list of the person it belongs to and not on another's, as an admin who
     * reads people lists them by payer.
     *
     * @param  Invoice  $invoice  The invoice.
     * @param  Person  $whose  Who it belongs to.
     * @param  Person  $not  Who it does not.
     */
    private function assertListed(Invoice $invoice, Person $whose, Person $not): void
    {
        [, $admin] = $this->signedIn([Permission::MoneyInvoiceView, Permission::MoneyAccountView, Permission::MembersPersonView]);
        $listed = fn (Person $payer): array => array_column((array) $this->callOperation('GET', '/api/v1/invoices?personId='.$payer->public_id, headers: $admin)->assertStatus(200)->json('items'), 'id');
        $this->assertContains($invoice->public_id, $listed($whose));
        $this->assertNotContains($invoice->public_id, $listed($not));
        $own = $this->callOperation('GET', '/api/v1/people/'.$whose->public_id.'/invoices', headers: $admin)->assertStatus(200)->json('items');
        $this->assertContains($invoice->public_id, array_column((array) $own, 'id'));
    }

    /**
     * A household on a membership, its payer the former payer, whose legal name differs from the name shown,
     * with another adult and a third adult in it.
     *
     * @return array{household: Household, membership: Membership, former: Person, new: Person, other: Person}
     */
    private function family(): array
    {
        $family = $this->fixture->family();
        $other = $this->people->person(41);
        $this->assertTrue($this->app->make(HouseholdRepository::class)->add($family['household'], $other));
        $records = $this->app->make(PersonRepository::class);
        $this->assertInstanceOf(Person::class, $records->setLegalName($family['payer'], 'Former Payer Kept Legal Name'));
        $former = $records->updateDetails($family['payer']->refresh(), new UpdateDetailsRequest(displayName: 'Former Payer Shown'));
        $this->assertInstanceOf(Person::class, $former);

        return ['household' => $family['household'], 'membership' => $family['membership'], 'former' => $former->refresh(), 'new' => $family['adult'], 'other' => $other];
    }

    /**
     * An invoice of the household's membership, raised for its payer now.
     *
     * @param  array{household: Household, membership: Membership, former: Person, new: Person, other: Person}  $family  The household.
     * @param  int  $dueInDays  The days from today it is due on.
     */
    private function invoiceOf(array $family, int $dueInDays = 0): Invoice
    {
        $payer = $this->stored(Person::class)->whereKey($family['household']->refresh()->payer_person_id)->sole();

        return $this->ledgerRows->invoice($payer, [self::AMOUNT], InvoiceLineType::MembershipTerm, dueInDays: $dueInDays, forId: $family['membership']->public_id);
    }

    /**
     * Make another of the household's people its payer.
     *
     * @param  Household  $household  The household.
     * @param  Person  $payer  The new payer.
     */
    private function changePayer(Household $household, Person $payer): void
    {
        $this->assertTrue($this->app->make(HouseholdRepository::class)->changePayer($household, $payer));
    }

    /**
     * The rows of a report run for today, worked by its job where it is heavy.
     *
     * @param  string  $key  The report's key.
     * @param  array<string, string>  $headers  The runner's headers.
     * @param  array<string, mixed>  $body  What the run is given; today's run when empty.
     * @return list<array<string, mixed>>
     */
    private function reportRows(string $key, array $headers, array $body = []): array
    {
        $run = $this->callOperationFromRead('POST', '/api/v1/reports/'.$key.'/runs', $body, $headers)->assertStatus(202);
        if ($run->json('state') === 'waiting') {
            $this->app->call([new RunHeavyReport((string) $run->json('id'), 100), 'handle']);
            $run = $this->callOperation('GET', '/api/v1/reportRuns/'.$run->json('id'), null, $headers)->assertStatus(200);
        }
        $this->assertSame('done', $run->json('state'), $key);

        return array_values((array) $run->json('result.rows'));
    }

    /**
     * The person and the kept legal name of the one row of a report of invoices about an invoice.
     *
     * @param  list<array<string, mixed>>  $rows  The report's rows.
     * @param  Invoice  $invoice  The invoice.
     * @return array{0: mixed, 1: mixed}
     */
    private function rowOf(array $rows, Invoice $invoice): array
    {
        $found = array_values(array_filter($rows, static fn (array $row): bool => in_array(LedgerReferences::of($invoice->public_id), array_column((array) $row['cells'], 'value'), true)));
        $this->assertCount(1, $found);

        return [$found[0]['personId'] ?? null, array_column((array) $found[0]['cells'], 'value', 'column')['payerLegalName'] ?? null];
    }
}
