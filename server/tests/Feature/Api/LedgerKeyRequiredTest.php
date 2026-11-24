<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Enums\Catalogue\Permission;
use App\Models\Ledger\CreditPayoutOrder;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\InvoiceAdjustment;
use App\Models\Ledger\Payment;
use App\Services\Ledger\LedgerReader;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Ledger\LedgerTestCase;

/**
 * The four operations by which an admin writes money by hand are refused without an `Idempotency-Key`
 * (docs/design.md API-4, PAY-16): raising an invoice, adjusting one, recording a payment made outside
 * and ordering a payout of credit. Each has nothing else to tell a repeat from a second act, so the same
 * call sent twice without the header would move the money twice; it is refused both times, before
 * anything is written, and sent with one key it moves the money once.
 */
final class LedgerKeyRequiredTest extends LedgerTestCase
{
    /** The body of a payment made outside. */
    private const array CHECK = ['method' => 'check', 'note' => 'Check 2207.'];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->freshKeyForEachWrite = false;
    }

    public function test_an_invoice_raised_twice_without_a_key_is_refused_both_times_and_with_one_raises_one(): void
    {
        [, $as] = $this->signedIn([Permission::MoneyInvoiceCreate, Permission::MoneyInvoiceView, Permission::MembersPersonView, Permission::MoneyAccountView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $payer = $this->people->person();
        $body = ['personId' => $payer->public_id, 'lines' => [['type' => 'fee', 'words' => 'A fee', 'amount' => ['amount' => 900, 'currency' => self::CURRENCY]]], 'reason' => 'A fee.'];

        $this->refusedTwice(fn (): TestResponse => $this->callOperation('POST', '/api/v1/invoices', $body, $as));
        $this->assertSame(0, $this->stored(Invoice::class)->where('payer_person_id', $payer->id)->count());

        $key = ['Idempotency-Key' => 'raise-'.$this->unknownId()->value];
        $this->callOperation('POST', '/api/v1/invoices', $body, [...$as, ...$key])->assertStatus(201);
        $this->callOperation('POST', '/api/v1/invoices', $body, [...$as, ...$key])->assertStatus(201);
        $this->assertSame(1, $this->stored(Invoice::class)->where('payer_person_id', $payer->id)->count());
    }

    public function test_an_adjustment_sent_twice_without_a_key_is_refused_both_times_and_adjusts_nothing(): void
    {
        [, $as] = $this->signedIn([Permission::MoneyInvoiceAdjustmentCreate, Permission::MoneyInvoiceView, Permission::MembersPersonView, Permission::MoneyAccountView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $invoice = $this->ledgerRows->invoice(amounts: [1000]);
        $line = $this->app->make(LedgerReader::class)->linesOf($invoice)[0];
        $body = ['type' => 'waive', 'lineId' => $line->public_id, 'amount' => ['amount' => 250, 'currency' => self::CURRENCY], 'reason' => 'Goodwill.'];

        $this->refusedTwice(fn (): TestResponse => $this->callOperation('POST', '/api/v1/invoices/'.$invoice->public_id.'/adjustments', $body, $as));

        $this->assertSame(0, $this->stored(InvoiceAdjustment::class)->where('invoice_line_id', $line->id)->count());
        $this->assertSame(1000, $this->app->make(LedgerReader::class)->view($invoice)->owed());
    }

    public function test_a_payment_made_outside_sent_twice_without_a_key_is_refused_both_times_and_records_nothing(): void
    {
        [, $as] = $this->signedIn([Permission::MoneyPaymentCreate, Permission::MoneyPaymentView, Permission::MoneyChargeView, Permission::MoneyRefundOrderView, Permission::MembersPersonView, Permission::MoneyAccountView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $invoice = $this->ledgerRows->invoice(amounts: [5000]);
        $body = [...self::CHECK, 'amount' => ['amount' => 2000, 'currency' => self::CURRENCY], 'receivedOn' => $this->ledgerRows->day(-1)];

        $this->refusedTwice(fn (): TestResponse => $this->callOperation('POST', '/api/v1/invoices/'.$invoice->public_id.'/payments', $body, $as));

        $this->assertSame(0, $this->stored(Payment::class)->where('payer_person_id', $invoice->payer_person_id)->count());
        $this->assertSame(5000, $this->app->make(LedgerReader::class)->view($invoice)->owed(), 'Nothing of the invoice is paid.');
    }

    public function test_a_payout_ordered_twice_without_a_key_is_refused_both_times_and_orders_nothing(): void
    {
        [, $as] = $this->signedIn([Permission::MoneyCreditPayoutOrderCreate, Permission::MoneyCreditPayoutOrderConfirm, Permission::MoneyCreditPayoutOrderView, Permission::MoneyPaymentReleaseCredit, Permission::MoneyInvoiceView, Permission::MembersPersonView, Permission::MoneyAccountView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $payer = $this->people->person();
        $this->ledgerRows->pay($this->ledgerRows->invoice($payer, [1000]), 1400);
        $orders = static fn (): int => DB::table('credits')->count();
        $before = $orders();

        $this->refusedTwice(fn (): TestResponse => $this->callOperation('POST', '/api/v1/people/'.$payer->public_id.'/creditPayoutOrders', ['amount' => ['amount' => 300, 'currency' => self::CURRENCY], 'method' => 'transfer', 'note' => 'To the account on file.'], $as));

        $this->assertSame($before, $orders());
        $this->assertSame(0, $this->stored(CreditPayoutOrder::class)->where('payer_person_id', $payer->id)->count());
    }

    /**
     * Send one call twice, and hold each answer to the refusal of a call with no key.
     *
     * @param  \Closure(): TestResponse<Response>  $call  The call.
     */
    private function refusedTwice(\Closure $call): void
    {
        for ($sent = 0; $sent < 2; $sent++) {
            $call()->assertStatus(400)->assertJsonPath('error.code', 'idempotencyKeyNeeded')
                ->assertJsonPath('error.fields.Idempotency-Key', 'The operation takes an idempotency key.');
        }
    }
}
