<?php

declare(strict_types=1);

namespace Tests\Feature\Ledger;

use App\Contracts\People\Households;
use App\Contracts\People\PersonMerger;
use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Ledger\LedgerPaymentMethod;
use App\Http\Requests\Activity\ListPersonActivityRequest;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\Payment;
use App\Models\Ledger\Refund;
use App\Models\People\Person;
use App\Services\Ledger\InvoiceActivitySource;
use App\Services\Ledger\LedgerReader;
use App\Services\Ledger\PaymentActivitySource;
use App\Support\Api\Caller;
use App\Support\Ledger\LedgerReferences;
use App\Support\Ledger\NewPayment;
use App\Support\Ledger\NewRefund;
use App\Support\Ledger\RefundPart;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\ApiTestCase;
use Tests\Support\Activity\ReadsUnderMirrors;
use Tests\Support\Ledger\WithholdingPermissionAnswer;

/**
 * The ledger's lines of a person's activity (docs/design.md ADM-2, R525, PAY-5, PAY-10, MEM-14, P6), read
 * through `listPersonActivity` with the clock stopped: an invoice raised that is the person's now, by the
 * rule of the person's list of invoices; a payment they made and each refund of one, with their facts and
 * never a note or a reason; each type behind its own permission and the payer's money; newest first, two
 * pages that neither repeat nor skip; a merged person's lines under the person kept; and the page read in
 * the same number of statements whatever its limit.
 */
final class LedgerActivityTest extends LedgerTestCase
{
    use ReadsUnderMirrors;

    /** What an admin who reads both types holds: a person's activity, their name and money, their invoices and their payments. */
    private const array READER = [Permission::MembersActivityView, Permission::MoneyAccountView, Permission::MembersPersonView, Permission::MoneyInvoiceView, Permission::MoneyPaymentView];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
    }

    /**
     * Call an operation, as the base class does, forgetting the form request of the list after it.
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
        $this->app->forgetInstance(ListPersonActivityRequest::class);

        return $response;
    }

    public function test_an_invoice_and_a_payment_and_its_refund_are_lines_with_their_facts_and_no_note_or_reason(): void
    {
        [, $as] = $this->signedIn(self::READER);
        $payer = $this->people->person();
        $invoice = $this->ledgerRows->invoice($payer, [1500, 500]);
        $payment = $this->paidWithNote($invoice);
        $this->travel(1)->minutes();
        $refund = $this->refundOf($payment, $invoice, 700);

        $response = $this->callOperation('GET', $this->activityOf($payer), headers: $as);

        $response->assertStatus(200);
        $this->assertSame('no-store', $response->headers->get('Cache-Control'));
        $this->assertSame([['payment', 'refunded', $refund->public_id], ['invoice', 'raised', $invoice->public_id], ['payment', 'received', $payment->public_id]], $this->activityLines($response));
        $this->assertSame(['amount' => '700', 'currency' => self::CURRENCY, 'paymentId' => $payment->public_id, 'paymentReference' => LedgerReferences::of($payment->public_id)], ApiTestCase::withoutTags($response->json('items.0.facts')));
        $this->assertSame(['reference' => LedgerReferences::of($payment->public_id), 'amount' => '2000', 'currency' => self::CURRENCY, 'method' => LedgerPaymentMethod::Plugin->value, 'receivedOn' => $payment->received_on], ApiTestCase::withoutTags($response->json('items.2.facts')));
        $this->assertSame(['reference' => LedgerReferences::of($invoice->public_id), 'invoiceType' => $invoice->type->value, 'total' => '2000', 'currency' => self::CURRENCY], ApiTestCase::withoutTags($response->json('items.1.facts')));
        $facts = json_encode($response->json('items.*.facts'), JSON_THROW_ON_ERROR);
        foreach (['A sample invoice.', 'A note of the payment.', 'Given back.'] as $written) {
            $this->assertStringNotContainsString($written, $facts, 'A line never carries a note or a reason.');
        }
        $read = $this->callOperation('GET', '/api/v1/payments/'.$payment->public_id, headers: $as)->assertStatus(200);
        $this->assertSame(700, $read->json('refunded.amount'), 'A refund\'s amount is what the payment\'s answer counts as refunded.');
    }

    public function test_a_caller_without_the_money_area_is_offered_neither_type_and_given_no_line(): void
    {
        $payer = $this->people->person();
        $this->ledgerRows->pay($this->ledgerRows->invoice($payer));
        [, $as] = $this->signedIn([Permission::MembersActivityView, Permission::MembersPersonView]);

        $answer = $this->callOperation('GET', $this->activityOf($payer), headers: $as)->assertStatus(200);

        $this->assertSame([], $answer->json('items'));
        $this->assertSame([], array_values(array_intersect(['invoice', 'payment'], (array) $answer->json('offeredTypes'))));
    }

    public function test_a_caller_without_the_permission_to_view_invoices_is_given_the_payments_alone(): void
    {
        $answer = $this->activityWithheld(Permission::MoneyInvoiceView, null);

        $this->assertSame(['payment'], array_values(array_unique((array) $answer->json('items.*.type'))));
        $this->assertNotContains('invoice', (array) $answer->json('offeredTypes'));
        $this->assertContains('payment', (array) $answer->json('offeredTypes'));
    }

    public function test_a_caller_without_the_permission_to_view_payments_is_given_the_invoices_alone(): void
    {
        $answer = $this->activityWithheld(Permission::MoneyPaymentView, null);

        $this->assertSame(['invoice'], array_values(array_unique((array) $answer->json('items.*.type'))));
        $this->assertNotContains('payment', (array) $answer->json('offeredTypes'));
        $this->assertContains('invoice', (array) $answer->json('offeredTypes'));
    }

    public function test_a_caller_who_may_not_see_the_payers_money_is_given_no_line_of_their_ledger(): void
    {
        $answer = $this->activityWithheld(null, VisibilityClass::Money);

        $this->assertSame([], $answer->json('items'));
    }

    public function test_a_households_unpaid_invoice_is_its_present_payers_and_a_paid_one_stays_with_whoever_paid_it(): void
    {
        [, $as] = $this->signedIn(self::READER);
        $family = $this->fixture->family();
        $former = $family['payer'];
        $unpaid = $this->ledgerRows->invoice($former, [2500], InvoiceLineType::MembershipTerm, forId: $family['membership']->public_id);
        $paid = $this->ledgerRows->invoice($former, [2500], InvoiceLineType::MembershipTerm, forId: $family['membership']->public_id);
        $this->ledgerRows->pay($paid);

        $this->assertTrue($this->app->make(Households::class)->changePayer($family['household'], $family['adult']));

        $invoicesOf = fn (Person $person): array => array_column($this->activityLines($this->callOperation('GET', $this->activityOf($person).'?types=invoice', headers: $as)->assertStatus(200)), 2);
        $this->assertSame([$paid->public_id], $invoicesOf($former));
        $this->assertSame([$unpaid->public_id], $invoicesOf($family['adult']));
        $listed = fn (Person $person): array => array_column((array) $this->callOperation('GET', '/api/v1/people/'.$person->public_id.'/invoices', headers: $as)->assertStatus(200)->json('items'), 'id');
        $this->assertSame($listed($former), $invoicesOf($former), 'The activity holds the invoices the person\'s list holds.');
        $this->assertSame($listed($family['adult']), $invoicesOf($family['adult']));
    }

    public function test_lines_come_newest_first_and_two_pages_neither_repeat_nor_skip(): void
    {
        [$reader, $as] = $this->signedIn(self::READER);
        $payer = $this->people->person();
        $first = $this->ledgerRows->invoice($payer);
        $this->ledgerRows->pay($first);
        $this->travel(1)->minutes();
        // Lines at one moment: three invoices, two payments and a refund.
        $atOnce = [$this->ledgerRows->invoice($payer, [1000]), $this->ledgerRows->invoice($payer, [1000]), $this->ledgerRows->invoice($payer, [1000])];
        $payment = $this->ledgerRows->pay($atOnce[0]);
        $this->ledgerRows->pay($atOnce[1]);
        $this->refundOf($payment, $atOnce[0], 400);

        $whole = $this->activityLines($this->callOperation('GET', $this->activityOf($payer).'?limit=50', headers: $as)->assertStatus(200));
        $this->assertCount(8, $whole);
        $this->assertSame([['invoice', 'raised', $first->public_id], 'payment'], [$whole[6], $whole[7][0]], 'The oldest lines come last.');
        $paged = [];
        $cursor = null;
        do {
            $page = $this->callOperation('GET', $this->activityOf($payer).'?limit=2'.($cursor === null ? '' : '&cursor='.urlencode($cursor)), headers: $as)->assertStatus(200);
            $paged = [...$paged, ...$this->activityLines($page)];
            $cursor = $page->json('nextCursor');
        } while (is_string($cursor));
        $this->assertSame($whole, $paged);
        $atNow = array_slice($whole, 0, 6);
        $this->assertSame(['invoice', 'invoice', 'invoice', 'payment', 'payment', 'payment'], array_column($atNow, 0));
        $invoiceIds = array_column(array_slice($atNow, 0, 3), 2);
        $sorted = $invoiceIds;
        usort($sorted, static fn (string $one, string $other): int => strcmp($other, $one));
        $this->assertSame($sorted, $invoiceIds, 'Lines at one moment come by their record, the greater first.');

        $caller = $this->callers->caller($reader);
        $this->assertReadsUnderMirrors($this->app->make(InvoiceActivitySource::class, ['caller' => static fn (): Caller => $caller]), $payer);
        $this->assertReadsUnderMirrors($this->app->make(PaymentActivitySource::class, ['caller' => static fn (): Caller => $caller]), $payer);
    }

    public function test_a_merged_persons_lines_are_under_the_person_kept(): void
    {
        [, $as] = $this->signedIn(self::READER);
        $kept = $this->people->person();
        $merged = $this->people->person();
        $keptsInvoice = $this->ledgerRows->invoice($kept);
        $mergedsInvoice = $this->ledgerRows->invoice($merged);
        $mergedsPayment = $this->ledgerRows->pay($mergedsInvoice);

        $this->assertInstanceOf(Person::class, $this->app->make(PersonMerger::class)->merge($kept, $merged));

        $ids = array_column($this->activityLines($this->callOperation('GET', $this->activityOf($kept), headers: $as)->assertStatus(200)), 2);
        $this->assertEqualsCanonicalizing([$keptsInvoice->public_id, $mergedsInvoice->public_id, $mergedsPayment->public_id], $ids);
    }

    public function test_a_page_is_read_in_the_same_number_of_statements_whatever_its_limit(): void
    {
        [, $as] = $this->signedIn(self::READER);
        $payer = $this->people->person();
        for ($made = 0; $made < 4; $made++) {
            $invoice = $this->ledgerRows->invoice($payer, [1000, 500]);
            $this->refundOf($this->ledgerRows->pay($invoice), $invoice, 300);
            $this->travel(1)->seconds();
        }
        $path = $this->activityOf($payer).'?types=invoice,payment&limit=';

        $this->assertSame($this->statementsOf($path.'1', $as), $this->statementsOf($path.'20', $as));
    }

    /**
     * A payer's activity, with an invoice and its payment, read by an admin who holds every permission of
     * the money area but the one withheld, or sees the payer but for the class withheld.
     *
     * @param  ?Permission  $permission  The permission withheld; null for none.
     * @param  ?VisibilityClass  $class  The class withheld; null for none.
     * @return TestResponse<Response>
     */
    private function activityWithheld(?Permission $permission, ?VisibilityClass $class): TestResponse
    {
        $payer = $this->people->person();
        $this->ledgerRows->pay($this->ledgerRows->invoice($payer));
        [, $as] = $this->signedIn(self::READER);
        $this->app->instance(PermissionAnswer::class, new WithholdingPermissionAnswer($this->app->make(PermissionAnswer::class), $permission, $class));

        return $this->callOperation('GET', $this->activityOf($payer), headers: $as)->assertStatus(200);
    }

    /**
     * Each line of a page of activity as its type, what happened and its record.
     *
     * @param  TestResponse<Response>  $response  The page.
     * @return list<array{0: string, 1: string, 2: string}>
     */
    private function activityLines(TestResponse $response): array
    {
        return array_map(static fn (array $item): array => [(string) $item['type'], (string) $item['what'], (string) $item['recordId']], array_values((array) $response->json('items')));
    }

    /**
     * How many statements one call of a path makes, called once before so nothing made on first use counts.
     *
     * @param  string  $path  The path with its query.
     * @param  array<string, string>  $as  The caller's headers.
     */
    private function statementsOf(string $path, array $as): int
    {
        $this->callOperation('GET', $path, headers: $as)->assertStatus(200);
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $this->callOperation('GET', $path, headers: $as)->assertStatus(200);

            return count(DB::getQueryLog());
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
    }

    /**
     * A payment of the whole of an invoice, with a note written on it.
     *
     * @param  Invoice  $invoice  The invoice.
     */
    private function paidWithNote(Invoice $invoice): Payment
    {
        $reader = $this->app->make(LedgerReader::class);
        $payment = $this->ledger()->recordPayment(new NewPayment(
            $reader->view($invoice)->payer,
            $this->ledgerRows->money($reader->view($invoice)->owed()),
            LedgerPaymentMethod::Plugin,
            'charge.'.$this->unknownId()->value,
            $this->ledgerRows->day(0),
            $this->linesOf($invoice),
            pluginId: $this->unknownId()->value,
            note: 'A note of the payment.',
        ));
        $this->assertInstanceOf(Payment::class, $payment);

        return $payment;
    }

    /**
     * A refund of part of a payment, given back of the invoice's first line.
     *
     * @param  Payment  $payment  The payment.
     * @param  Invoice  $invoice  The invoice it paid.
     * @param  int  $amount  How much, in minor units.
     */
    private function refundOf(Payment $payment, Invoice $invoice, int $amount): Refund
    {
        $refund = $this->ledger()->refund(new NewRefund($payment, 'refund.'.$this->unknownId()->value, 'Given back.', [new RefundPart($this->linesOf($invoice)[0], $amount)]));
        $this->assertInstanceOf(Refund::class, $refund);

        return $refund;
    }

    /**
     * The path of a person's activity.
     *
     * @param  Person  $person  The person.
     */
    private function activityOf(Person $person): string
    {
        return '/api/v1/people/'.$person->public_id.'/activity';
    }
}
