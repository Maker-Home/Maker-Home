<?php

declare(strict_types=1);

namespace Tests\Feature\Payments;

use App\Enums\Catalogue\Permission;
use App\Enums\Ledger\InvoiceLineType;
use App\Models\Ledger\Credit;
use App\Models\Ledger\Invoice;
use App\Models\Payments\Charge;
use App\Models\People\Person;
use App\Services\Ledger\Ledger;
use App\Services\Ledger\LedgerReader;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\IntegrationKeys\KeysAlone;

/**
 * Paying an older invoice with the saved method spends the payer's credit first (docs/design.md PAY-32,
 * PAY-16), the clock stopped: the charge is for what the credit leaves, whether the payer pays it, or an
 * integration key pays it for them; a repeat charges nothing more and spends nothing more; an invoice the
 * credit pays in full is paid with no charge, its lines' handlers run at once; a charge already under way
 * is answered as it is and spends nothing; the amount shown is held; a refusal of the charge leaves the
 * credit unspent; and the invoice's read says what comes off and what is charged. Payments, so each case has
 * its test.
 */
final class InvoiceCreditTest extends PaymentsTestCase
{
    /** What a key that charges an invoice of a general fee for its payer is given. */
    private const array PAYS = [Permission::MoneyInvoicePay, Permission::MoneyCheckoutCreate, Permission::MoneyAccountChargeDue, Permission::MoneyMembershipRenewalDelete, Permission::MoneyMembershipRenewalEdit, Permission::MoneyPaymentView, Permission::MoneyChargeView, Permission::MoneyRefundOrderView, Permission::MoneyAccountView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
    }

    public function test_the_payer_pays_an_older_invoice_spending_their_credit_first_once(): void
    {
        $plugin = $this->fakePlugin();
        $payer = $this->people->withSignIn();
        $this->savedFake($payer, $plugin);
        $invoice = $this->ledgerRows->invoice($payer, [2000]);
        $this->given($payer, 700);
        [, $as] = $this->signedIn(person: $payer);
        $headers = [...$as, 'Idempotency-Key' => 'pay-'.$this->unknownId()->value];

        $first = $this->pay($invoice, $headers)->assertStatus(202)->assertJsonPath('charge.amount.amount', 1300)->assertJsonPath('creditApplied.amount', 700);
        $this->pay($invoice, $headers)->assertStatus(202)->assertJsonPath('charge.id', $first->json('charge.id'))->assertJsonPath('creditApplied.amount', 700);

        $this->assertSame([1, 0], [$this->stored(Charge::class)->where('person_id', $payer->id)->count(), $this->reader()->spendableTotal($payer)], 'One charge, and the credit spent once.');
        $this->work();
        $this->assertSame(0, $this->reader()->view($invoice)->owed());
    }

    public function test_a_key_pays_an_invoice_for_its_payer_spending_the_payers_credit_first(): void
    {
        $plugin = $this->fakePlugin();
        $payer = $this->people->person();
        $this->savedFake($payer, $plugin);
        $invoice = $this->ledgerRows->invoice($payer, [1500]);
        $this->given($payer, 400);
        $made = KeysAlone::make($this->app, $this->people, self::PAYS);

        $this->pay($invoice, KeysAlone::headers($made), 1100)->assertStatus(202)->assertJsonPath('charge.amount.amount', 1100)->assertJsonPath('creditApplied.amount', 400);

        $this->assertSame(0, $this->reader()->spendableTotal($payer));
    }

    public function test_an_invoice_the_credit_pays_in_full_is_paid_with_no_charge_and_its_handler_runs_once(): void
    {
        $plugin = $this->fakePlugin();
        $handler = $this->handlerOf(InvoiceLineType::Fee);
        $payer = $this->people->withSignIn();
        $this->savedFake($payer, $plugin);
        $invoice = $this->ledgerRows->invoice($payer, [900]);
        $this->given($payer, 1000);
        [, $as] = $this->signedIn(person: $payer);
        $headers = [...$as, 'Idempotency-Key' => 'pay-'.$this->unknownId()->value];

        $this->pay($invoice, $headers)->assertStatus(202)->assertJsonPath('charge', null)->assertJsonPath('creditApplied.amount', 900)->assertHeader('Cache-Control', 'no-store');
        $this->pay($invoice, $headers)->assertStatus(202)->assertJsonPath('charge', null)->assertJsonPath('creditApplied.amount', 900);

        $this->assertSame([0, 100, 0, 1], [$this->stored(Charge::class)->where('person_id', $payer->id)->count(), $this->reader()->spendableTotal($payer), $this->reader()->view($invoice)->owed(), count($handler->lines())]);
    }

    public function test_a_key_pays_an_invoice_its_payers_credit_covers_with_no_charge(): void
    {
        $this->fakePlugin();
        $payer = $this->people->person();
        $invoice = $this->ledgerRows->invoice($payer, [800]);
        $this->given($payer, 800);
        $made = KeysAlone::make($this->app, $this->people, self::PAYS);

        // No saved method is needed where nothing is charged.
        $this->pay($invoice, KeysAlone::headers($made))->assertStatus(202)->assertJsonPath('charge', null)->assertJsonPath('creditApplied.amount', 800);

        $this->assertSame([0, 0], [$this->reader()->view($invoice)->owed(), $this->reader()->spendableTotal($payer)]);
    }

    public function test_a_charge_already_under_way_is_answered_as_it_is_and_spends_no_credit(): void
    {
        $plugin = $this->fakePlugin();
        $payer = $this->people->withSignIn();
        $this->savedFake($payer, $plugin);
        $invoice = $this->ledgerRows->invoice($payer, [1200]);
        [, $as] = $this->signedIn(person: $payer);
        $first = $this->pay($invoice, [...$as, 'Idempotency-Key' => 'pay-first-'.bin2hex(random_bytes(6))])->assertStatus(202)->assertJsonPath('creditApplied.amount', 0);
        $this->given($payer, 500);

        $this->pay($invoice, [...$as, 'Idempotency-Key' => 'pay-second-'.bin2hex(random_bytes(6))])->assertStatus(202)
            ->assertJsonPath('charge.id', $first->json('charge.id'))->assertJsonPath('charge.amount.amount', 1200)->assertJsonPath('creditApplied.amount', 0);

        $this->assertSame([1, 500], [$this->stored(Charge::class)->where('person_id', $payer->id)->count(), $this->reader()->spendableTotal($payer)]);
    }

    public function test_the_amount_shown_is_what_the_card_is_charged_or_the_call_is_refused_and_nothing_is_spent(): void
    {
        $plugin = $this->fakePlugin();
        $payer = $this->people->withSignIn();
        $this->savedFake($payer, $plugin);
        $invoice = $this->ledgerRows->invoice($payer, [2000]);
        $this->given($payer, 600);
        [, $as] = $this->signedIn(person: $payer);

        $this->pay($invoice, [...$as, 'Idempotency-Key' => 'pay-'.$this->unknownId()->value], 2000)->assertStatus(409)
            ->assertJsonPath('error.code', 'priceChanged')->assertJsonPath('error.total.amount', 1400);
        $this->assertSame([0, 600, 2000], [$this->stored(Charge::class)->where('person_id', $payer->id)->count(), $this->reader()->spendableTotal($payer), $this->reader()->view($invoice)->owed()]);

        $this->pay($invoice, [...$as, 'Idempotency-Key' => 'pay-'.$this->unknownId()->value], 1400)->assertStatus(202)->assertJsonPath('charge.amount.amount', 1400);
    }

    public function test_credit_spent_elsewhere_after_the_read_refuses_the_amount_shown_and_the_new_amount_goes_through(): void
    {
        $plugin = $this->fakePlugin();
        $payer = $this->people->withSignIn();
        $this->savedFake($payer, $plugin);
        $invoice = $this->ledgerRows->invoice($payer, [2000]);
        $other = $this->ledgerRows->invoice($payer, [600]);
        $this->given($payer, 600);
        [, $as] = $this->signedIn(person: $payer);
        $read = '/api/v1/invoices/'.$invoice->public_id;
        $shown = $this->callOperation('GET', $read, null, $as)->assertOk()->assertJsonPath('amountDue.amount', 1400);
        $tagged = [...$as, ...$this->withTagOf($read, $as)];
        $body = static fn (int $amount): array => ['expectedTotal' => ['amount' => $amount, 'currency' => (string) $shown->json('amountDue.currency')]];

        // The credit is spent on another invoice meanwhile, which leaves the invoice's own tag as it was.
        $this->pay($other, [...$as, 'Idempotency-Key' => 'pay-'.$this->unknownId()->value])->assertStatus(202)->assertJsonPath('charge', null);
        $this->assertSame($tagged['If-Match'], $this->withTagOf($read, $as)['If-Match']);

        $this->callOperation('POST', $read.'/pay', $body(1400), [...$tagged, 'Idempotency-Key' => 'pay-'.$this->unknownId()->value])->assertStatus(409)
            ->assertJsonPath('error.code', 'priceChanged')->assertJsonPath('error.total.amount', 2000);
        $this->assertSame(0, $this->stored(Charge::class)->where('person_id', $payer->id)->count(), 'Nothing is charged.');
        $this->callOperation('POST', $read.'/pay', null, [...$tagged, 'Idempotency-Key' => 'pay-'.$this->unknownId()->value])->assertStatus(400)->assertJsonPath('error.code', 'malformed');

        $this->callOperation('POST', $read.'/pay', $body(2000), [...$tagged, 'Idempotency-Key' => 'pay-'.$this->unknownId()->value])->assertStatus(202)
            ->assertJsonPath('charge.amount.amount', 2000)->assertJsonPath('creditApplied.amount', 0);
    }

    public function test_a_charge_refused_after_the_credit_comes_off_leaves_the_credit_unspent(): void
    {
        $this->fakePlugin();
        $payer = $this->people->withSignIn();
        $invoice = $this->ledgerRows->invoice($payer, [2000]);
        $this->given($payer, 600);
        [, $as] = $this->signedIn(person: $payer);

        $this->pay($invoice, [...$as, 'Idempotency-Key' => 'pay-'.$this->unknownId()->value])->assertStatus(422)->assertJsonPath('error.code', 'noSavedMethod');

        $this->assertSame([600, 2000], [$this->reader()->spendableTotal($payer), $this->reader()->view($invoice)->owed()]);
    }

    public function test_the_invoices_read_says_what_comes_off_and_what_the_card_is_charged(): void
    {
        $plugin = $this->fakePlugin();
        $payer = $this->people->withSignIn();
        $this->savedFake($payer, $plugin);
        $invoice = $this->ledgerRows->invoice($payer, [2000]);
        $this->given($payer, 450);
        [, $as] = $this->signedIn(person: $payer);

        $read = $this->callOperation('GET', '/api/v1/invoices/'.$invoice->public_id, null, $as)->assertOk()
            ->assertJsonPath('creditApplied.amount', 450)->assertJsonPath('amountDue.amount', 1550);

        $this->pay($invoice, [...$as, 'Idempotency-Key' => 'pay-'.$this->unknownId()->value], (int) $read->json('amountDue.amount'))->assertStatus(202)->assertJsonPath('charge.amount.amount', 1550);
        $this->callOperation('GET', '/api/v1/people/'.$payer->public_id.'/invoices', null, $as)->assertOk()->assertJsonMissingPath('items.0.amountDue');
    }

    /**
     * Pay an invoice through the operation.
     *
     * @param  Invoice  $invoice  The invoice.
     * @param  array<string, string>  $headers  Who calls.
     * @param  ?int  $shown  The amount shown, sent as expectedTotal; null for the amount due the caller's read gives.
     * @return TestResponse<Response>
     */
    private function pay(Invoice $invoice, array $headers, ?int $shown = null): TestResponse
    {
        $body = $shown === null ? $this->shownToPay($invoice->public_id, $headers) : ['expectedTotal' => ['amount' => $shown, 'currency' => $this->reader()->currency()]];

        return $this->callOperationFromRead('POST', '/api/v1/invoices/'.$invoice->public_id.'/pay', $body, $headers);
    }

    /**
     * Give a person credit to spend.
     *
     * @param  Person  $person  The person.
     * @param  int  $amount  How much, in minor units.
     */
    private function given(Person $person, int $amount): void
    {
        $this->assertInstanceOf(Credit::class, DB::transaction(fn (): mixed => $this->app->make(Ledger::class)->giveCredit($person, $this->ledgerRows->money($amount), 'A sample credit.')));
    }

    /**
     * The ledger's reader.
     */
    private function reader(): LedgerReader
    {
        return $this->app->make(LedgerReader::class);
    }
}
