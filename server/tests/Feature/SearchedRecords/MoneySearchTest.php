<?php

declare(strict_types=1);

namespace Tests\Feature\SearchedRecords;

use App\Contracts\Capabilities\SearchDocument;
use App\Contracts\People\PersonMerger;
use App\Contracts\People\PersonRecords;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\SearchGroup;
use App\Enums\Ledger\InvoiceLineKind;
use App\Enums\Ledger\LedgerAdjustmentKind;
use App\Enums\Ledger\LedgerInvoiceKind;
use App\Enums\Ledger\LedgerPaymentMethod;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\InvoiceAdjustment;
use App\Models\Ledger\Payment;
use App\Models\Ledger\Refund;
use App\Models\People\Person;
use App\Services\Imports\ImportedPaymentDetails;
use App\Services\Ledger\Ledger;
use App\Services\Ledger\LedgerReader;
use App\Services\Memberships\MembershipDays;
use App\Support\Ledger\DueItem;
use App\Support\Ledger\LedgerAmounts;
use App\Support\Ledger\NewInvoice;
use App\Support\Ledger\NewPayment;
use App\Support\Ledger\NewRefund;
use App\Support\Ledger\PricedLine;
use App\Support\Ledger\RefundPart;
use App\Support\Memberships\Money;
use Database\Fixtures\LedgerFixture;
use Illuminate\Support\Facades\DB;
use Tests\Support\FakeActorContext;

/**
 * Searching invoices and payments (docs/design.md ADM-13, ADM-14, PAY-5, SEC-10), through the whole API
 * layer and the ledger's own readers: an invoice found by its id whole, by what its lines say and by its
 * payer, a payment by its references and its payer, each line showing what the ledger works out now and
 * past once voided or refunded whole; nothing for a caller who may not list them, and no line of a payer
 * the caller may not see, whatever the copy holds; the copy following the payer's name and a merge; and a
 * write through the API leaving the document a rebuild would.
 */
final class MoneySearchTest extends SearchedRecordsTestCase
{
    /** What an admin who may list and read the ledger's records holds. */
    private const array MONEY = [Permission::MoneyInvoiceList, Permission::MoneyPaymentList, Permission::MoneyAccountView, Permission::MembersPersonView];

    public function test_an_invoice_is_found_by_its_whole_id_its_lines_and_its_payer_and_its_line_says_what_is_owed_now(): void
    {
        [, $admin] = $this->signedIn(self::MONEY);
        $surname = $this->word('Quen');
        $payer = $this->people->person(name: 'Odette '.ucfirst($surname));
        $lineWord = $this->word('lathe');
        $invoice = $this->raise($payer, [$lineWord.' tune up' => 1500, 'A blade' => 500]);
        $this->rows()->pay($invoice, 500);
        $this->rebuilt(SearchGroup::Invoices);

        foreach (['its id whole' => $invoice->public_id, 'its lines' => $lineWord, 'its payer' => $surname] as $why => $words) {
            $this->assertSame([$invoice->public_id], array_column($this->linesOf(SearchGroup::Invoices, $words, $admin), 'id'), "Found by {$why}.");
        }
        $currency = $this->app->make(LedgerReader::class)->currency();
        $raisedOn = $this->app->make(MembershipDays::class)->dayOf($invoice->raised_at);
        $this->assertSame([
            'id' => $invoice->public_id,
            'title' => ['text' => 'Odette '.ucfirst($surname), 'marks' => [['start' => 7, 'length' => strlen($surname)]]],
            'detail' => ['text' => LedgerAmounts::words(new Money(2000, $currency)).', '.LedgerAmounts::words(new Money(1500, $currency)).' owed, raised on '.$raisedOn, 'marks' => []],
            'past' => false,
        ], $this->linesOf(SearchGroup::Invoices, $surname, $admin)[0]);

        foreach ($this->app->make(LedgerReader::class)->linesOf($invoice) as $line) {
            $this->assertInstanceOf(InvoiceAdjustment::class, $this->ledger()->adjust($invoice, $line, LedgerAdjustmentKind::Void, $line->amount, 'Raised by mistake.', null));
        }
        $this->drain();
        $this->assertSame(true, $this->linesOf(SearchGroup::Invoices, $surname, $admin)[0]['past'] ?? null, 'An invoice voided whole is past.');
    }

    public function test_a_payment_is_found_by_its_reference_the_payment_company_s_id_and_its_payer_and_is_past_once_refunded_whole(): void
    {
        [, $admin] = $this->signedIn(self::MONEY);
        $surname = $this->word('Brisk');
        $payer = $this->people->person(name: 'Hollis '.ucfirst($surname));
        $invoice = $this->raise($payer, ['A class' => 1500]);
        $reference = 'charge.'.$this->ids->next()->value;
        $paid = $this->rows()->pay($invoice, 1500, $reference);
        $brought = $this->brought($payer, 'ch_'.$this->word('co'));
        $this->rebuilt(SearchGroup::Payments);

        $this->assertSame([$paid->public_id], array_column($this->linesOf(SearchGroup::Payments, $reference, $admin), 'id'), 'Found by its reference.');
        $this->assertSame([$brought['payment']->public_id], array_column($this->linesOf(SearchGroup::Payments, $brought['company'], $admin), 'id'), 'Found by the company\'s id.');
        $this->assertEqualsCanonicalizing([$paid->public_id, $brought['payment']->public_id], array_column($this->linesOf(SearchGroup::Payments, $surname, $admin), 'id'), 'Found by the payer.');
        $line = $this->linesOf(SearchGroup::Payments, $reference, $admin)[0];
        $currency = $this->app->make(LedgerReader::class)->currency();
        $this->assertSame(['Hollis '.ucfirst($surname), LedgerAmounts::words(new Money(1500, $currency)).', received on '.$paid->received_on.', paid online', false], [$line['title']['text'] ?? null, $line['detail']['text'] ?? null, $line['past']]);

        $first = $this->app->make(LedgerReader::class)->linesOf($invoice)[0];
        $this->assertInstanceOf(Refund::class, $this->ledger()->refund(new NewRefund($paid, 'refund.'.$this->ids->next()->value, 'The class was canceled.', [new RefundPart($first, 1500)])));

        $this->assertSame(true, $this->linesOf(SearchGroup::Payments, $reference, $admin)[0]['past'] ?? null, 'A payment refunded whole is past, read from the ledger as the line is drawn.');
    }

    public function test_a_caller_who_may_not_list_invoices_or_payments_finds_none_whatever_the_copy_holds(): void
    {
        [$peopleAdminPerson, $peopleAdmin] = $this->signedIn([Permission::MembersPersonView, Permission::MembersPersonList]);
        [$memberPerson, $member] = $this->signedIn();
        [, $admin] = $this->signedIn(self::MONEY);
        $surname = $this->word('Thorne');
        $payer = $this->people->person(name: 'Ines '.ucfirst($surname));
        $invoice = $this->raise($payer, ['A fee' => 900]);
        $payment = $this->rows()->pay($invoice, 900);
        $this->rebuilt(SearchGroup::Invoices);
        $this->rebuilt(SearchGroup::Payments);
        $this->plant(SearchGroup::Invoices, new SearchDocument($invoice->public_id, ['invoiceId' => $invoice->public_id, 'lines' => 'A fee', 'payer' => 'Ines '.ucfirst($surname)]));
        $this->assertSame([$invoice->public_id], array_column($this->linesOf(SearchGroup::Invoices, $surname, $admin), 'id'), 'The copy holds the very words.');
        $this->assertSame([$payment->public_id], array_column($this->linesOf(SearchGroup::Payments, $surname, $admin), 'id'), 'The copy holds the very words.');

        foreach (['an admin who looks after people and not money' => $peopleAdmin, 'a member' => $member] as $who => $caller) {
            $this->assertFindsNothing(SearchGroup::Invoices, $surname, $caller, "No invoice for {$who}.");
            $this->assertFindsNothing(SearchGroup::Payments, $surname, $caller, "No payment for {$who}.");
        }
        foreach ([$peopleAdminPerson, $memberPerson] as $person) {
            $this->assertSourceRefuses(SearchGroup::Invoices, $person, $invoice->public_id, 'Invoices');
            $this->assertSourceRefuses(SearchGroup::Payments, $person, $payment->public_id, 'Payments');
        }
    }

    public function test_an_admin_who_may_not_see_a_payer_gets_no_line_of_theirs_and_does_of_one_they_see(): void
    {
        [$self, $admin] = $this->signedIn([Permission::MoneyInvoiceList, Permission::MoneyPaymentList, Permission::MoneyAccountView]);
        $surname = $this->word('Vale');
        $hidden = $this->people->person(name: 'Perrin '.ucfirst($surname));
        $other = $this->raise($hidden, ['A fee' => 700]);
        $otherPaid = $this->rows()->pay($other, 700);
        $this->app->make(PersonRecords::class)->correctName($self, 'Ottoline '.ucfirst($surname));
        $own = $this->raise($self, ['A fee' => 700]);
        $ownPaid = $this->rows()->pay($own, 700);
        $this->rebuilt(SearchGroup::Invoices);
        $this->rebuilt(SearchGroup::Payments);
        $this->plant(SearchGroup::Invoices, new SearchDocument($other->public_id, ['invoiceId' => $other->public_id, 'lines' => 'A fee', 'payer' => 'Perrin '.ucfirst($surname)]));

        $this->assertSame([$own->public_id], array_column($this->linesOf(SearchGroup::Invoices, $surname, $admin), 'id'), 'The admin\'s own invoice, and not the other payer\'s.');
        $this->assertSame([$ownPaid->public_id], array_column($this->linesOf(SearchGroup::Payments, $surname, $admin), 'id'), 'The admin\'s own payment, and not the other payer\'s.');
        $this->assertFindsNothing(SearchGroup::Invoices, $other->public_id, $admin, 'No line of a payer the admin may not see, even by the id whole.');
        $this->assertFindsNothing(SearchGroup::Payments, $otherPaid->reference, $admin, 'No line of a payer the admin may not see, even by the reference.');
    }

    public function test_a_payer_s_new_name_and_a_merge_each_leave_no_document_with_the_old_name_once_the_queue_is_drained(): void
    {
        [, $admin] = $this->signedIn(self::MONEY);
        $before = $this->word('Ashby');
        $payer = $this->people->person(name: 'Rook '.ucfirst($before));
        $invoice = $this->raise($payer, ['A fee' => 400]);
        $payment = $this->rows()->pay($invoice, 400);
        $merged = $this->word('Quenby');
        $mergedPayer = $this->people->person(name: 'Sable '.ucfirst($merged));
        $mergedInvoice = $this->raise($mergedPayer, ['A fee' => 400]);
        $mergedPayment = $this->rows()->pay($mergedInvoice, 400);
        $this->rebuilt(SearchGroup::Invoices);
        $this->rebuilt(SearchGroup::Payments);
        $this->assertTrue($this->anyDocumentHolds(SearchGroup::Invoices, $before), 'The copy held the old name first.');
        $this->assertTrue($this->anyDocumentHolds(SearchGroup::Payments, $merged), 'The copy held the merged name first.');
        $this->drain();
        $this->assertSame(0, $this->waiting(), 'What the writes before pushed is done, so only the change of name can write again.');

        $after = $this->word('Corwen');
        $this->app->make(PersonRecords::class)->correctName($payer, 'Rook '.ucfirst($after));
        $this->drain();
        foreach ([[SearchGroup::Invoices, $invoice->public_id], [SearchGroup::Payments, $payment->public_id]] as [$group, $id]) {
            $this->assertSame('Rook '.ucfirst($after), $this->held($group, $id)?->fields['payer'] ?? null, "The {$group->value} document follows the new name.");
        }
        $this->assertInstanceOf(Person::class, $this->app->make(PersonMerger::class)->merge($payer, $mergedPayer, $mergedPayer));
        $this->drain();

        foreach ([SearchGroup::Invoices, SearchGroup::Payments] as $group) {
            $this->assertFalse($this->anyDocumentHolds($group, $before), "No {$group->value} document holds the old name.");
            $this->assertFalse($this->anyDocumentHolds($group, $merged), "No {$group->value} document holds the merged person's name.");
        }
        foreach ([[SearchGroup::Invoices, $invoice->public_id], [SearchGroup::Invoices, $mergedInvoice->public_id], [SearchGroup::Payments, $payment->public_id], [SearchGroup::Payments, $mergedPayment->public_id]] as [$group, $id]) {
            $this->assertSame('Rook '.ucfirst($after), $this->held($group, $id)?->fields['payer'] ?? null, 'Each document names the person kept, by the new name.');
            $this->assertHeldAsRebuilt($group, $id, 'What a rebuild would write.');
        }
        $this->assertFindsNothing(SearchGroup::Invoices, $merged, $admin, 'The merged person\'s name finds nothing.');
        $this->assertEqualsCanonicalizing([$invoice->public_id, $mergedInvoice->public_id], array_column($this->linesOf(SearchGroup::Invoices, $after, $admin), 'id'));
    }

    public function test_a_write_through_the_api_then_a_drained_queue_leaves_the_document_a_rebuild_would(): void
    {
        [, $admin] = $this->signedIn([...self::MONEY, Permission::MoneyPaymentRecordOutside]);
        $surname = $this->word('Fenwick');
        $payer = $this->people->person(name: 'Tamsin '.ucfirst($surname));
        $invoice = $this->raise($payer, ['A fee' => 1200]);
        $before = $this->waiting();

        $response = $this->callOperation('POST', '/api/v1/invoices/'.$invoice->public_id.'/outsidePayments', [
            'method' => 'check', 'amount' => ['amount' => 1200, 'currency' => $this->app->make(LedgerReader::class)->currency()], 'receivedOn' => $this->rows()->day(0), 'note' => 'Check number 1042.',
        ], [...$admin, 'Idempotency-Key' => 'check-'.$this->ids->next()->value])->assertStatus(201);

        $this->assertGreaterThan($before, $this->waiting(), 'The write pushed its job.');
        $paymentId = (string) $response->json('id');
        $this->assertNull($this->held(SearchGroup::Payments, $paymentId), 'Nothing reaches the engine inside the write.');
        $this->drain();
        $this->assertNotNull($this->held(SearchGroup::Payments, $paymentId));
        $this->assertHeldAsRebuilt(SearchGroup::Payments, $paymentId);
        $this->assertSame([$paymentId], array_column($this->linesOf(SearchGroup::Payments, $surname, $admin), 'id'));
        $this->assertFalse($this->anyDocumentHolds(SearchGroup::Payments, '1042'), 'An admin\'s note is never in the copy.');
    }

    /**
     * Raise an invoice by hand, through the ledger, with lines that say what is given.
     *
     * @param  Person  $payer  Who pays it.
     * @param  array<string, int>  $lines  What each line says, and its price in minor units.
     */
    private function raise(Person $payer, array $lines): Invoice
    {
        $priced = [];
        foreach ($lines as $words => $amount) {
            $priced[] = new PricedLine(new DueItem(InvoiceLineKind::Fee, $payer->public_id, (string) $words, $this->rows()->money($amount)));
        }
        $invoice = $this->ledger()->raise(new NewInvoice($payer, LedgerInvoiceKind::ByHand, $priced, $this->rows()->day(7), reason: 'A reason only admins read.'));
        $this->assertInstanceOf(Invoice::class, $invoice);

        return $invoice;
    }

    /**
     * A payment an import brought, with the payment company's own id for it and a card's last digits.
     *
     * @param  Person  $payer  Who paid it.
     * @param  string  $companyReference  The payment company's own id for it.
     * @return array{payment: Payment, company: string}
     */
    private function brought(Person $payer, string $companyReference): array
    {
        $payment = $this->actors->actingAs(self::importActor(), fn (): Payment => DB::transaction(function () use ($payer, $companyReference): Payment {
            $payment = $this->ledger()->bringPayment(new NewPayment($payer, $this->rows()->money(800), LedgerPaymentMethod::Plugin, 'import.payment.'.$this->ids->next()->value, $this->rows()->day(-3), []));
            $this->assertInstanceOf(Payment::class, $payment);
            $this->app->make(ImportedPaymentDetails::class)->keep($payment, $companyReference, '4242', []);

            return $payment;
        }));
        $this->actors->actAs(FakeActorContext::person());

        return ['payment' => $payment, 'company' => $companyReference];
    }

    /**
     * The ledger.
     */
    private function ledger(): Ledger
    {
        return $this->app->make(Ledger::class);
    }

    /**
     * The ledger's fixture.
     */
    private function rows(): LedgerFixture
    {
        return $this->app->make(LedgerFixture::class);
    }
}
