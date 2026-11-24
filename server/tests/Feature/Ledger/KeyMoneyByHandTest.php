<?php

declare(strict_types=1);

namespace Tests\Feature\Ledger;

use App\Enums\Catalogue\Permission;
use App\Http\Requests\Refunds\RecordOutsideRefundRequest;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\Payment;
use App\Models\Ledger\Refund;
use App\Models\People\Person;
use App\Services\Audit\MigrationWindow;
use App\Services\IntegrationKeys\KeyColumns;
use App\Services\Ledger\Ledger;
use App\Services\Ledger\LedgerReader;
use App\Services\PaymentReports\PaymentAnswers;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\IntegrationKeys\KeyActorChecks;
use Tests\Support\IntegrationKeys\KeyColumnChecks;
use Tests\Support\IntegrationKeys\KeysAlone;

/**
 * An integration key records a payment made outside the system, records a refund made outside it, and
 * raises an invoice by hand (docs/design.md PAY-5, PAY-10, PAY-12, API-22, AUD-1): a key given the
 * permission does each once for one press, and the payment, the refund and the invoice each name the key
 * and no person, with the key as their audit entries' actor; the key is given in the answer only to a
 * reader who may see integration keys. A key without the permission is refused and nothing is written. A
 * person's acts name the person, and so do those by a personal token and by the frontend's key beside a
 * person's token. Until the migrations that keep the key have run, a key is refused and a person's act is
 * taken. Money moves, so each protection has its test.
 */
final class KeyMoneyByHandTest extends LedgerTestCase
{
    /** What a key, or an admin, who records a payment made outside is given. */
    private const array RECORDS = [Permission::MoneyInvoiceRecordOutsidePayment, Permission::MoneyPaymentView, Permission::MoneyChargeView, Permission::MoneyRefundOrderView, Permission::MoneyAccountView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView];

    /** What a key, or an admin, who records a refund made outside is given. */
    private const array REFUNDS = [Permission::MoneyPaymentRefund, Permission::MoneyPaymentEdit, Permission::MoneyPaymentRecordOutsideRefund, Permission::MoneyRefundOrderConfirm, Permission::MoneyRefundOrderSettle, Permission::MoneyPaymentView, Permission::MoneyChargeView, Permission::MoneyRefundOrderView, Permission::MoneyAccountView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView];

    /** What a key, or an admin, who raises an invoice is given. */
    private const array RAISES = [Permission::MoneyInvoiceCreate, Permission::MoneyInvoiceView, Permission::MoneyAccountView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
    }

    public function test_a_key_records_an_outside_payment_once_and_the_payment_names_the_key(): void
    {
        $made = KeysAlone::make($this->app, $this->people, [...self::RECORDS, Permission::SystemIntegrationKeyView]);
        $invoice = $this->ledgerRows->invoice(amounts: [1000]);
        $headers = KeysAlone::headers($made);

        $first = $this->recordPayment($invoice, $headers)->assertStatus(201)->assertHeader('Cache-Control', 'no-store')
            ->assertJsonPath('recordedByPersonId', null)->assertJsonPath('recordedByIntegrationKeyId', $made->key->public_id);
        $this->assertSame($first->json('id'), $this->recordPayment($invoice, $headers)->assertStatus(201)->json('id'), 'The repeat answers the first.');

        $payment = $this->stored(Payment::class)->where('payer_person_id', $invoice->payer_person_id)->sole();
        $this->assertSame([null, $made->key->id], [$payment->recorded_by_person_id, $payment->recorded_by_integration_key_id]);
        $this->assertSame(0, $this->app->make(LedgerReader::class)->view($invoice)->owed(), 'The invoice is paid once.');
        KeyActorChecks::assertActorIsTheKey($this, $payment->public_id, $made);
        KeyColumnChecks::assertHeld($this, $this->app, 'payments', $payment->id, 'recorded', $this->people->person()->id);
        [, $unseeing] = $this->signedIn(self::RECORDS);
        $this->callOperation('GET', '/api/v1/payments/'.$payment->public_id, headers: $unseeing)->assertStatus(200)
            ->assertJsonPath('recordedByPersonId', null)->assertJsonMissingPath('recordedByIntegrationKeyId');
    }

    public function test_a_key_records_an_outside_refund_once_and_the_refund_names_the_key(): void
    {
        $made = KeysAlone::make($this->app, $this->people, self::REFUNDS);
        $payment = $this->ledgerRows->pay($this->ledgerRows->invoice(amounts: [1000]));
        $headers = KeysAlone::headers($made);

        $first = $this->recordRefund($payment, $headers)->assertStatus(201)->assertHeader('Cache-Control', 'no-store')->assertJsonPath('amount.amount', 400);
        $this->assertSame($first->json('id'), $this->recordRefund($payment, $headers)->assertStatus(201)->json('id'), 'The repeat answers the first.');

        $refund = $this->stored(Refund::class)->where('payment_id', $payment->id)->sole();
        $this->assertSame([null, $made->key->id], [$refund->made_by_person_id, $refund->made_by_integration_key_id]);
        $this->assertSame(400, $this->app->make(LedgerReader::class)->paymentView($payment)->refunded(), 'The money goes back once.');
        KeyActorChecks::assertActorIsTheKey($this, $refund->public_id, $made);
        KeyColumnChecks::assertHeld($this, $this->app, 'refunds', $refund->id, 'made', $this->people->person()->id);
    }

    public function test_a_key_raises_an_invoice_once_and_the_invoice_names_the_key(): void
    {
        $made = KeysAlone::make($this->app, $this->people, [...self::RAISES, Permission::SystemIntegrationKeyView]);
        $payer = $this->people->person();
        $headers = KeysAlone::headers($made);

        $first = $this->raise($payer, $headers)->assertStatus(201)->assertHeader('Cache-Control', 'no-store')
            ->assertJsonPath('raisedByPersonId', null)->assertJsonPath('raisedByIntegrationKeyId', $made->key->public_id);
        $this->assertSame($first->json('id'), $this->raise($payer, $headers)->assertStatus(201)->json('id'), 'The repeat answers the first.');

        $invoice = $this->stored(Invoice::class)->where('payer_person_id', $payer->id)->sole();
        $this->assertSame([null, $made->key->id], [$invoice->raised_by_person_id, $invoice->raised_by_integration_key_id]);
        KeyActorChecks::assertActorIsTheKey($this, $invoice->public_id, $made);
        KeyColumnChecks::assertHeld($this, $this->app, 'invoices', $invoice->id, 'raised', $this->people->person()->id);
        [, $unseeing] = $this->signedIn(self::RAISES);
        $this->callOperation('GET', '/api/v1/invoices/'.$invoice->public_id, headers: $unseeing)->assertStatus(200)
            ->assertJsonPath('raisedByPersonId', null)->assertJsonMissingPath('raisedByIntegrationKeyId');
    }

    public function test_a_key_without_the_permission_is_refused_and_nothing_is_written(): void
    {
        $unable = KeysAlone::make($this->app, $this->people, [Permission::MoneyPaymentView, Permission::MoneyChargeView, Permission::MoneyRefundOrderView, Permission::MoneyInvoiceView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $invoice = $this->ledgerRows->invoice(amounts: [1000]);
        $payment = $this->ledgerRows->pay($this->ledgerRows->invoice(amounts: [1000]));
        $payer = $this->people->person();

        $this->recordPayment($invoice, KeysAlone::headers($unable))->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->recordRefund($payment, KeysAlone::headers($unable))->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->raise($payer, KeysAlone::headers($unable))->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');

        $this->assertSame(0, $this->stored(Payment::class)->where('payer_person_id', $invoice->payer_person_id)->count());
        $this->assertSame(0, $this->stored(Refund::class)->where('payment_id', $payment->id)->count());
        $this->assertSame(0, $this->stored(Invoice::class)->where('payer_person_id', $payer->id)->count());
    }

    public function test_a_person_a_personal_token_and_the_frontends_key_beside_a_persons_token_each_record_the_person(): void
    {
        $permissions = [...self::RECORDS, ...self::REFUNDS, ...self::RAISES];
        [$admin, $as] = $this->signedIn($permissions);
        [$owner, $token] = $this->signedInWithPersonalToken($permissions, KeyActorChecks::withFactor($this->app, $this->people));
        [$beside, $besideAs] = $this->signedIn($permissions);
        $frontend = [...$besideAs, ...KeyActorChecks::frontendKey($this->app)];

        foreach ([[$as, $admin], [$token, $owner], [$frontend, $beside]] as [$headers, $person]) {
            $invoice = $this->ledgerRows->invoice(amounts: [1000]);
            $paymentId = (string) $this->recordPayment($invoice, $headers)->assertStatus(201)->assertJsonPath('recordedByPersonId', $person->public_id)->json('id');
            $payment = $this->stored(Payment::class)->where('public_id', $paymentId)->sole();
            $this->recordRefund($payment, $headers)->assertStatus(201);
            $payer = $this->people->person();
            $this->raise($payer, $headers)->assertStatus(201)->assertJsonPath('raisedByPersonId', $person->public_id);

            $refund = $this->stored(Refund::class)->where('payment_id', $payment->id)->sole();
            $raised = $this->stored(Invoice::class)->where('payer_person_id', $payer->id)->sole();
            $this->assertSame(
                [$person->id, null, $person->id, null, $person->id, null],
                [$payment->recorded_by_person_id, $payment->recorded_by_integration_key_id, $refund->made_by_person_id, $refund->made_by_integration_key_id, $raised->raised_by_person_id, $raised->raised_by_integration_key_id],
            );
        }
    }

    public function test_while_the_columns_are_pending_a_key_is_refused_and_a_persons_acts_are_taken(): void
    {
        $made = KeysAlone::make($this->app, $this->people, [...self::RECORDS, ...self::REFUNDS, ...self::RAISES]);
        [$admin, $as] = $this->signedIn([...self::RECORDS, ...self::REFUNDS, ...self::RAISES]);
        $invoice = $this->ledgerRows->invoice(amounts: [1000]);
        $payment = $this->ledgerRows->pay($this->ledgerRows->invoice(amounts: [1000]));
        $payer = $this->people->person();
        DB::beginTransaction();
        try {
            $this->app->make(MigrationWindow::class)->during(static function (): void {
                DB::statement('ALTER TABLE payments DROP COLUMN recorded_by_integration_key_id');
                DB::statement('ALTER TABLE refunds DROP COLUMN made_by_integration_key_id');
                DB::statement('ALTER TABLE invoices DROP COLUMN raised_by_integration_key_id');
            });
            $this->app->instance(KeyColumns::class, new KeyColumns($this->app->make(ConnectionResolverInterface::class)));
            // The ledger, made before, keeps the columns it found; a new one asks again, as after a deploy.
            $this->app->forgetInstance(Ledger::class);
            $this->app->forgetInstance(PaymentAnswers::class);

            $this->recordPayment($invoice, KeysAlone::headers($made))->assertStatus(503)->assertJsonPath('error.code', 'unavailable')
                ->assertJsonPath('error.message', "You can't record payments made outside the system with an integration key until the update finishes.");
            $this->recordRefund($payment, KeysAlone::headers($made))->assertStatus(503)->assertJsonPath('error.code', 'unavailable');
            $this->raise($payer, KeysAlone::headers($made))->assertStatus(503)->assertJsonPath('error.code', 'unavailable');
            $this->assertSame(0, $this->stored(Payment::class)->where('payer_person_id', $invoice->payer_person_id)->count());
            $this->assertSame(0, $this->stored(Refund::class)->where('payment_id', $payment->id)->count());
            $this->assertSame(0, $this->stored(Invoice::class)->where('payer_person_id', $payer->id)->count());

            $this->recordPayment($invoice, $as)->assertStatus(201)->assertJsonPath('recordedByPersonId', $admin->public_id);
            $this->recordRefund($payment, $as)->assertStatus(201);
            $this->raise($payer, $as)->assertStatus(201)->assertJsonPath('raisedByPersonId', $admin->public_id);
            $this->assertSame($admin->id, $this->stored(Refund::class)->where('payment_id', $payment->id)->sole()->made_by_person_id);
        } finally {
            DB::rollBack();
            $this->app->forgetInstance(KeyColumns::class);
            $this->app->forgetInstance(Ledger::class);
            $this->app->forgetInstance(PaymentAnswers::class);
        }
    }

    /**
     * Call an operation, as the base class does, and then forget the refund's form request, which the
     * base class does not.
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
        $this->app->forgetInstance(RecordOutsideRefundRequest::class);

        return $response;
    }

    /**
     * Record 1000 paid in cash against an invoice, through the API.
     *
     * @param  Invoice  $invoice  The invoice.
     * @param  array<string, string>  $headers  The headers.
     * @return TestResponse<Response>
     */
    private function recordPayment(Invoice $invoice, array $headers): TestResponse
    {
        return $this->callOperationFromRead('POST', '/api/v1/invoices/'.$invoice->public_id.'/recordOutsidePayment', ['method' => 'cash', 'amount' => ['amount' => 1000, 'currency' => self::CURRENCY], 'receivedOn' => $this->ledgerRows->day(0)], $headers);
    }

    /**
     * Record 400 of a payment given back in cash, through the API.
     *
     * @param  Payment  $payment  The payment.
     * @param  array<string, string>  $headers  The headers.
     * @return TestResponse<Response>
     */
    private function recordRefund(Payment $payment, array $headers): TestResponse
    {
        return $this->callOperationFromRead('POST', '/api/v1/payments/'.$payment->public_id.'/recordOutsideRefund', ['amount' => ['amount' => 400, 'currency' => self::CURRENCY], 'givenBackOn' => $this->ledgerRows->day(0), 'reason' => 'Given back in cash.'], $headers);
    }

    /**
     * Raise a fee of 900 on a person, through the API.
     *
     * @param  Person  $payer  The payer.
     * @param  array<string, string>  $headers  The headers.
     * @return TestResponse<Response>
     */
    private function raise(Person $payer, array $headers): TestResponse
    {
        return $this->callOperationFromRead('POST', '/api/v1/invoices', ['personId' => $payer->public_id, 'lines' => [['type' => 'fee', 'words' => 'A replaced blade', 'amount' => ['amount' => 900, 'currency' => self::CURRENCY]]], 'reason' => 'The blade broken in the shop.'], $headers);
    }
}
