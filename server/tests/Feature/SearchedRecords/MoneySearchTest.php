<?php

declare(strict_types=1);

namespace Tests\Feature\SearchedRecords;

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\SearchGroup;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Ledger\LedgerAdjustmentType;
use App\Enums\Ledger\LedgerInvoiceType;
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
use App\Support\ActedBy;
use App\Support\Ledger\DueItem;
use App\Support\Ledger\LedgerAmounts;
use App\Support\Ledger\NewInvoice;
use App\Support\Ledger\NewPayment;
use App\Support\Ledger\NewRefund;
use App\Support\Ledger\PricedLine;
use App\Support\Ledger\RefundPart;
use App\Support\Memberships\Money;
use App\Support\Search\SearchDocument;
use Database\Fixtures\LedgerFixture;
use Illuminate\Support\Facades\DB;
use Tests\ApiTestCase;
use Tests\Support\FakeActorContext;

/**
 * Searching invoices and payments (docs/design.md ADM-13, ADM-14, PAY-5, SEC-10), through the whole API
 * layer and the ledger's own readers (D264): an invoice found by its id whole and a payment by its
 * references, and neither by a payer's name or a word of a line, even where a document planted holds them;
 * each line showing what the ledger works out now, past once voided or refunded whole; nothing for a
 * caller who may not list them, and no line of a payer the caller may not see; and a write through the API
 * leaving the document a rebuild would.
 */
final class MoneySearchTest extends SearchedRecordsTestCase
{
    /** What an admin who may list and read the ledger's records holds. */
    private const array MONEY = [Permission::MoneyInvoiceView, Permission::MoneyChargeView, Permission::MoneyPaymentView, Permission::MoneyRefundOrderView, Permission::MoneyAccountView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView];

    public function test_an_invoice_is_found_by_its_whole_id_alone_and_its_line_says_what_is_owed_now(): void
    {
        [, $admin] = $this->signedIn(self::MONEY);
        $surname = $this->word('Quen');
        $payer = $this->people->person(name: 'Odette '.ucfirst($surname));
        $lineWord = $this->word('lathe');
        $invoice = $this->raise($payer, [$lineWord.' tune up' => 1500, 'A blade' => 500]);
        $this->rows()->pay($invoice, 500);
        $this->rebuilt(SearchGroup::Invoices);

        $this->assertSame([$invoice->public_id], array_column($this->linesOf(SearchGroup::Invoices, $invoice->public_id, $admin), 'id'), 'Found by its id whole.');
        $this->assertFindsNothing(SearchGroup::Invoices, $lineWord, $admin, 'A word of a line finds no invoice.');
        $this->assertFindsNothing(SearchGroup::Invoices, $surname, $admin, 'The payer\'s name finds no invoice.');
        $currency = $this->app->make(LedgerReader::class)->currency();
        $raisedOn = (new \DateTimeImmutable($this->app->make(MembershipDays::class)->dayOf($invoice->raised_at)))->format('D j M Y');
        $this->assertSame([
            'id' => $invoice->public_id,
            'title' => ['text' => 'Odette '.ucfirst($surname), 'marks' => []],
            'detail' => ['text' => LedgerAmounts::words(new Money(2000, $currency)).', '.LedgerAmounts::words(new Money(1500, $currency)).' owed, created on '.$raisedOn, 'marks' => []],
            'past' => false,
        ], ApiTestCase::withoutTags($this->linesOf(SearchGroup::Invoices, $invoice->public_id, $admin)[0]));

        foreach ($this->app->make(LedgerReader::class)->linesOf($invoice) as $line) {
            $this->assertInstanceOf(InvoiceAdjustment::class, $this->ledger()->adjust($invoice, $line, LedgerAdjustmentType::Void, $line->amount, 'Raised by mistake.', ActedBy::system()));
        }
        $this->drain();
        $this->assertSame(true, $this->linesOf(SearchGroup::Invoices, $invoice->public_id, $admin)[0]['past'] ?? null, 'An invoice voided whole is past.');
    }

    public function test_a_payment_is_found_by_its_reference_and_the_payment_company_s_id_alone_and_is_past_once_refunded_whole(): void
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
        $this->assertFindsNothing(SearchGroup::Payments, $surname, $admin, 'The payer\'s name finds no payment.');
        $line = $this->linesOf(SearchGroup::Payments, $reference, $admin)[0];
        $currency = $this->app->make(LedgerReader::class)->currency();
        $receivedOn = (new \DateTimeImmutable($paid->received_on))->format('D j M Y');
        $this->assertSame(['Hollis '.ucfirst($surname), LedgerAmounts::words(new Money(1500, $currency)).', received on '.$receivedOn.', paid online', false], [$line['title']['text'] ?? null, $line['detail']['text'] ?? null, $line['past']]);

        $first = $this->app->make(LedgerReader::class)->linesOf($invoice)[0];
        $this->assertInstanceOf(Refund::class, $this->ledger()->refund(new NewRefund($paid, 'refund.'.$this->ids->next()->value, 'The class was canceled.', [new RefundPart($first, 1500)])));

        $this->assertSame(true, $this->linesOf(SearchGroup::Payments, $reference, $admin)[0]['past'] ?? null, 'A payment refunded whole is past, read from the ledger as the line is drawn.');
    }

    public function test_a_payer_s_name_or_a_word_of_a_line_finds_no_invoice_and_no_payment_even_with_a_document_planted_that_holds_them(): void
    {
        [, $admin] = $this->signedIn(self::MONEY);
        $surname = $this->word('Ashby');
        $lineWord = $this->word('bandsaw');
        $payer = $this->people->person(name: 'Rook '.ucfirst($surname));
        $invoice = $this->raise($payer, [$lineWord.' blade' => 400]);
        $payment = $this->rows()->pay($invoice, 400);
        $this->rebuilt(SearchGroup::Invoices);
        $this->rebuilt(SearchGroup::Payments);
        $this->plant(SearchGroup::Invoices, new SearchDocument($invoice->public_id, ['invoiceId' => $invoice->public_id, 'lines' => $lineWord.' blade', 'payer' => 'Rook '.ucfirst($surname)]));
        $this->plant(SearchGroup::Payments, new SearchDocument($payment->public_id, ['reference' => $payment->reference, 'payer' => 'Rook '.ucfirst($surname)]));
        $this->assertSame([$invoice->public_id], array_column($this->linesOf(SearchGroup::Invoices, $invoice->public_id, $admin), 'id'), 'The planted document is found by its id.');
        $this->assertSame([$payment->public_id], array_column($this->linesOf(SearchGroup::Payments, $payment->reference, $admin), 'id'), 'The planted document is found by its reference.');

        foreach ([SearchGroup::Invoices, SearchGroup::Payments] as $group) {
            $this->assertFindsNothing($group, $surname, $admin, "The payer's name finds no {$group->value}.");
            $this->assertFindsNothing($group, $lineWord, $admin, "A word of a line finds no {$group->value}.");
        }
    }

    public function test_a_caller_who_may_not_list_invoices_or_payments_finds_none_whatever_the_copy_holds(): void
    {
        [$peopleAdminPerson, $peopleAdmin] = $this->signedIn([Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::MembersPersonIdentify, Permission::MembersPersonListView]);
        [$memberPerson, $member] = $this->signedIn();
        [, $admin] = $this->signedIn(self::MONEY);
        $payer = $this->people->person();
        $invoice = $this->raise($payer, ['A fee' => 900]);
        $payment = $this->rows()->pay($invoice, 900);
        $this->rebuilt(SearchGroup::Invoices);
        $this->rebuilt(SearchGroup::Payments);
        $this->assertSame([$invoice->public_id], array_column($this->linesOf(SearchGroup::Invoices, $invoice->public_id, $admin), 'id'), 'The copy holds the very words.');
        $this->assertSame([$payment->public_id], array_column($this->linesOf(SearchGroup::Payments, $payment->reference, $admin), 'id'), 'The copy holds the very words.');

        foreach (['an admin who looks after people and not money' => $peopleAdmin, 'a member' => $member] as $who => $caller) {
            $this->assertFindsNothing(SearchGroup::Invoices, $invoice->public_id, $caller, "No invoice for {$who}.");
            $this->assertFindsNothing(SearchGroup::Payments, $payment->reference, $caller, "No payment for {$who}.");
        }
        foreach ([$peopleAdminPerson, $memberPerson] as $person) {
            $this->assertSourceRefuses(SearchGroup::Invoices, $person, $invoice->public_id, 'Invoices');
            $this->assertSourceRefuses(SearchGroup::Payments, $person, $payment->public_id, 'Payments');
        }
    }

    public function test_an_admin_whom_the_lists_refuse_for_want_of_every_payers_name_finds_no_invoice_or_payment_and_the_engine_is_not_asked(): void
    {
        [$self, $admin] = $this->signedIn([Permission::MoneyInvoiceView, Permission::MoneyChargeView, Permission::MoneyPaymentView, Permission::MoneyRefundOrderView, Permission::MoneyAccountView]);
        $hidden = $this->people->person();
        $other = $this->raise($hidden, ['A fee' => 700]);
        $otherPaid = $this->rows()->pay($other, 700);
        $own = $this->raise($self, ['A fee' => 700]);
        $ownPaid = $this->rows()->pay($own, 700);
        $this->rebuilt(SearchGroup::Invoices);
        $this->rebuilt(SearchGroup::Payments);

        $this->callOperation('GET', '/api/v1/invoices', null, $admin)->assertStatus(403);
        $this->callOperation('GET', '/api/v1/payments', null, $admin)->assertStatus(403);
        $this->assertFindsNothing(SearchGroup::Invoices, $own->public_id, $admin, 'Not even the admin\'s own invoice: the list refuses them, so search asks nothing.');
        $this->assertFindsNothing(SearchGroup::Payments, $ownPaid->reference, $admin, 'Nor their own payment.');
        $this->assertFindsNothing(SearchGroup::Invoices, $other->public_id, $admin, 'No line of a payer the admin may not see, by the id whole.');
        $this->assertFindsNothing(SearchGroup::Payments, $otherPaid->reference, $admin, 'No line of a payer the admin may not see, by the reference.');
        $this->assertSourceRefuses(SearchGroup::Invoices, $self, $own->public_id, 'The engine is asked nothing for a caller the invoices\' list refuses, so no count of the dropped can be read');
        $this->assertSourceRefuses(SearchGroup::Payments, $self, $ownPaid->public_id, 'Nor for one the payments\' list refuses');
    }

    public function test_a_write_through_the_api_then_a_drained_queue_leaves_the_document_a_rebuild_would(): void
    {
        [, $admin] = $this->signedIn([...self::MONEY, Permission::MoneyInvoiceRecordOutsidePayment]);
        $payer = $this->people->person();
        $invoice = $this->raise($payer, ['A fee' => 1200]);
        $before = $this->waiting();

        $response = $this->callOperation('POST', '/api/v1/invoices/'.$invoice->public_id.'/recordOutsidePayment', [
            'method' => 'check', 'amount' => ['amount' => 1200, 'currency' => $this->app->make(LedgerReader::class)->currency()], 'receivedOn' => $this->rows()->day(0), 'note' => 'Check number 1042.',
        ], [...$admin, 'Idempotency-Key' => 'check-'.$this->ids->next()->value])->assertStatus(201);

        $this->assertGreaterThan($before, $this->waiting(), 'The write pushed its job.');
        $paymentId = (string) $response->json('id');
        $this->assertNull($this->held(SearchGroup::Payments, $paymentId), 'Nothing reaches the engine inside the write.');
        $this->drain();
        $this->assertHeldAsRebuilt(SearchGroup::Payments, $paymentId);
        $reference = $this->app->make(LedgerReader::class)->payment($paymentId)?->reference;
        $this->assertIsString($reference);
        $this->assertSame([$paymentId], array_column($this->linesOf(SearchGroup::Payments, $reference, $admin), 'id'));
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
            $priced[] = new PricedLine(new DueItem(InvoiceLineType::Fee, $payer->public_id, (string) $words, $this->rows()->money($amount)));
        }
        $invoice = $this->ledger()->raise(new NewInvoice($payer, LedgerInvoiceType::ByHand, $priced, $this->rows()->day(7), reason: 'A reason only admins read.'));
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
