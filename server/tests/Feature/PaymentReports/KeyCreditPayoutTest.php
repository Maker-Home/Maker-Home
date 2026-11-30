<?php

declare(strict_types=1);

namespace Tests\Feature\PaymentReports;

use App\Enums\Catalogue\Permission;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Ledger\LedgerOutsideMethod;
use App\Enums\Payments\PaymentsChargeState;
use App\Models\Ledger\Credit;
use App\Models\Ledger\CreditPayout;
use App\Models\Ledger\CreditPayoutOrder;
use App\Models\Ledger\CreditRelease;
use App\Models\Ledger\Payment;
use App\Models\Payments\Charge;
use App\Models\People\Person;
use App\Services\Audit\MigrationWindow;
use App\Services\IntegrationKeys\KeyColumns;
use App\Services\Ledger\Ledger;
use App\Services\Ledger\LedgerReader;
use App\Support\ActedBy;
use App\Support\Memberships\Money;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\IntegrationKeys\KeyActorChecks;
use Tests\Support\IntegrationKeys\KeyColumnChecks;
use Tests\Support\IntegrationKeys\KeysAlone;
use Tests\Support\Ledger\RecordingPaidLineHandler;

/**
 * An integration key orders a payout of a person's credit, confirms it, and releases a payment's credit
 * awaiting a decision (docs/design.md PAY-41, SEC-59, API-22, AUD-1): a key given the permission to pay
 * credit out does each once for one press, and each moves the credit exactly once, as a person's act does.
 * The order, the confirmation and the release each name the key and no person, with the key as their audit
 * entries' actor, and the order's key and its confirmation's are given only to a reader who may see
 * integration keys. A key without the permission is refused with no credit moved. A person's acts name the
 * person, and so do those by a personal token and by the frontend's key beside a person's token. Until the
 * migrations that keep the key have run, a key is refused and a person's act is taken. Money moves, so each
 * protection has its test.
 */
final class KeyCreditPayoutTest extends PaymentReportsTestCase
{
    /** What a key, or an admin, who pays credit out is given. */
    private const array PAYS_OUT = [Permission::MoneyCreditPayoutOrderCreate, Permission::MoneyCreditPayoutOrderConfirm, Permission::MoneyCreditPayoutOrderView, Permission::MoneyPaymentReleaseCredit, Permission::MoneyInvoiceView, Permission::MoneyPaymentView, Permission::MoneyChargeView, Permission::MoneyRefundOrderView, Permission::MoneyAccountView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView];

    /** The handler of a class's seat, made to throw so a payment is kept as credit awaiting a decision. */
    private ?RecordingPaidLineHandler $seats = null;

    public function test_a_key_orders_and_confirms_a_payout_once_and_the_credit_is_spent_once_in_the_name_of_the_key(): void
    {
        $this->freezeTime();
        $payer = $this->inCredit(400);
        $made = KeysAlone::make($this->app, $this->people, [...self::PAYS_OUT, Permission::SystemIntegrationKeyView]);
        $headers = KeysAlone::headers($made);

        $ordered = $this->order($payer, $headers)->assertStatus(201)->assertHeader('Cache-Control', 'no-store')
            ->assertJsonPath('orderedByPersonId', null)->assertJsonPath('orderedByIntegrationKey.id', $made->key->public_id);
        $this->assertSame($ordered->json(), $this->order($payer, $headers)->assertStatus(201)->json(), 'The repeat answers the first.');
        $orderId = (string) $ordered->json('id');
        $confirming = KeysAlone::headers($made);
        $confirmed = $this->confirm($orderId, $confirming)->assertStatus(201)->assertJsonPath('state', 'confirmed')
            ->assertJsonPath('confirmedByPersonId', null)->assertJsonPath('confirmedByIntegrationKey.id', $made->key->public_id);
        $this->assertSame($confirmed->json(), $this->confirm($orderId, $confirming)->assertStatus(201)->json(), 'The repeat answers the first.');
        $this->confirm($orderId, KeysAlone::headers($made))->assertStatus(201);

        $order = $this->stored(CreditPayoutOrder::class)->where('public_id', $orderId)->sole();
        $this->assertSame(1, $this->stored(CreditPayoutOrder::class)->where('payer_person_id', $payer->id)->count(), 'One order.');
        $payout = $this->stored(CreditPayout::class)->where('credit_payout_order_id', $order->id)->sole();
        $this->assertSame([null, $made->key->id, null, $made->key->id], [$order->ordered_by_person_id, $order->ordered_by_integration_key_id, $payout->confirmed_by_person_id, $payout->confirmed_by_integration_key_id]);
        $this->assertSame(100, $this->app->make(LedgerReader::class)->balance($payer)->inCredit->amount, 'The credit is spent once, by the order\'s amount.');
        KeyActorChecks::assertActorIsTheKey($this, $order->public_id, $made);
        KeyActorChecks::assertActorIsTheKey($this, $payout->public_id, $made);
        $someone = $this->people->person();
        KeyColumnChecks::assertHeld($this, $this->app, 'credit_payout_orders', $order->id, 'ordered', $someone->id);
        KeyColumnChecks::assertHeld($this, $this->app, 'credit_payouts', $payout->id, 'confirmed', $someone->id);
        [, $unseeing] = $this->signedIn(self::PAYS_OUT);
        $this->callOperation('GET', '/api/v1/creditPayoutOrders/'.$orderId, headers: $unseeing)->assertStatus(200)
            ->assertJsonPath('orderedByPersonId', null)->assertJsonPath('orderedByIntegrationKey.id', $made->key->public_id)->assertJsonPath('confirmedByIntegrationKey.id', $made->key->public_id);
        $listed = $this->callOperation('GET', '/api/v1/people/'.$payer->public_id.'/creditPayoutOrders', headers: $headers)->assertStatus(200);
        $this->assertSame([$orderId], array_map(static fn (array $item): mixed => $item['id'], (array) $listed->json('items')), 'A key\'s order is listed.');
    }

    public function test_a_key_releases_a_payments_credit_once_in_the_name_of_the_key(): void
    {
        $this->freezeTime();
        $awaiting = $this->awaiting();
        $made = KeysAlone::make($this->app, $this->people, self::PAYS_OUT);
        $headers = KeysAlone::headers($made);

        $first = $this->release($awaiting['payment'], $headers)->assertStatus(200)->assertHeader('Cache-Control', 'no-store')->assertJsonPath('awaitingDecision', false);
        $this->assertSame($first->json(), $this->release($awaiting['payment'], $headers)->assertStatus(200)->json(), 'The repeat answers the first.');
        $this->release($awaiting['payment'], KeysAlone::headers($made))->assertStatus(200);

        $release = $this->stored(CreditRelease::class)->where('credit_id', $this->creditOf($awaiting['payment'])->id)->sole();
        $this->assertSame([null, $made->key->id], [$release->released_by_person_id, $release->released_by_integration_key_id]);
        $balance = $this->app->make(LedgerReader::class)->balance($awaiting['payer']);
        $this->assertSame([0, 0], [$balance->awaitingDecision->amount, $balance->inCredit->amount], 'The credit is released once, and spent at once on what the payer owes.');
        KeyActorChecks::assertActorIsTheKey($this, $release->public_id, $made);
        KeyColumnChecks::assertHeld($this, $this->app, 'credit_releases', $release->id, 'released', $this->people->person()->id);
    }

    public function test_a_key_without_the_permission_is_refused_and_moves_no_credit_and_a_persons_acts_name_the_person(): void
    {
        $this->freezeTime();
        $payer = $this->inCredit(400);
        $awaiting = $this->awaiting();
        $unable = KeysAlone::make($this->app, $this->people, [Permission::MoneyInvoiceView, Permission::MoneyPaymentView, Permission::MoneyChargeView, Permission::MoneyRefundOrderView, Permission::MembersPersonView, Permission::MoneyAccountView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        [$admin, $as] = $this->signedIn(self::PAYS_OUT);
        $waiting = (string) $this->order($payer, [...$as, ...$this->key()])->assertStatus(201)->assertJsonPath('orderedByPersonId', $admin->public_id)->json('id');

        $this->order($payer, KeysAlone::headers($unable))->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->confirm($waiting, KeysAlone::headers($unable))->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->release($awaiting['payment'], KeysAlone::headers($unable))->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->assertSame(1, $this->stored(CreditPayoutOrder::class)->where('payer_person_id', $payer->id)->count(), 'Nothing more is ordered.');
        $this->assertSame(400, $this->app->make(LedgerReader::class)->balance($payer)->inCredit->amount, 'No credit is spent.');
        $this->assertSame(1800, $this->app->make(LedgerReader::class)->balance($awaiting['payer'])->awaitingDecision->amount, 'No credit is released.');

        $this->confirm($waiting, [...$as, ...$this->key()])->assertStatus(201)->assertJsonPath('confirmedByPersonId', $admin->public_id);
        $this->release($awaiting['payment'], [...$as, ...$this->key()])->assertStatus(200);

        $order = $this->stored(CreditPayoutOrder::class)->where('public_id', $waiting)->sole();
        $payout = $this->stored(CreditPayout::class)->where('credit_payout_order_id', $order->id)->sole();
        $release = $this->stored(CreditRelease::class)->where('credit_id', $this->creditOf($awaiting['payment'])->id)->sole();
        $this->assertSame([$admin->id, null, $admin->id, null, $admin->id, null], [$order->ordered_by_person_id, $order->ordered_by_integration_key_id, $payout->confirmed_by_person_id, $payout->confirmed_by_integration_key_id, $release->released_by_person_id, $release->released_by_integration_key_id]);
    }

    public function test_a_personal_token_and_the_frontends_key_beside_a_persons_token_each_record_the_person(): void
    {
        $this->freezeTime();
        [$owner, $token] = $this->signedInWithPersonalToken(self::PAYS_OUT, KeyActorChecks::withFactor($this->app, $this->people));
        [$beside, $as] = $this->signedIn(self::PAYS_OUT);
        $frontend = [...$as, ...KeyActorChecks::frontendKey($this->app)];

        foreach ([[$token, $owner], [$frontend, $beside]] as [$headers, $person]) {
            $payer = $this->inCredit(400);
            $awaiting = $this->awaiting();
            $orderId = (string) $this->order($payer, [...$headers, ...$this->key()])->assertStatus(201)->json('id');
            $this->confirm($orderId, [...$headers, ...$this->key()])->assertStatus(201);
            $this->release($awaiting['payment'], [...$headers, ...$this->key()])->assertStatus(200);

            $order = $this->stored(CreditPayoutOrder::class)->where('public_id', $orderId)->sole();
            $payout = $this->stored(CreditPayout::class)->where('credit_payout_order_id', $order->id)->sole();
            $release = $this->stored(CreditRelease::class)->where('credit_id', $this->creditOf($awaiting['payment'])->id)->sole();
            $this->assertSame([$person->id, null, $person->id, null, $person->id, null], [$order->ordered_by_person_id, $order->ordered_by_integration_key_id, $payout->confirmed_by_person_id, $payout->confirmed_by_integration_key_id, $release->released_by_person_id, $release->released_by_integration_key_id]);
        }
    }

    public function test_while_the_columns_are_pending_a_key_is_refused_and_a_persons_acts_are_taken(): void
    {
        $this->freezeTime();
        $payer = $this->inCredit(400);
        $awaiting = $this->awaiting();
        $made = KeysAlone::make($this->app, $this->people, self::PAYS_OUT);
        [$admin, $as] = $this->signedIn(self::PAYS_OUT);
        $order = $this->ledger()->orderPayout($payer, new Money(300, self::CURRENCY), LedgerOutsideMethod::Transfer, null, ActedBy::person($admin));
        $this->assertInstanceOf(CreditPayoutOrder::class, $order);
        $waiting = $order->public_id;
        DB::beginTransaction();
        try {
            $this->app->make(MigrationWindow::class)->during(static function (): void {
                DB::statement('ALTER TABLE credit_payout_orders DROP COLUMN ordered_by_integration_key_id');
                DB::statement('ALTER TABLE credit_payouts DROP COLUMN confirmed_by_integration_key_id');
                DB::statement('ALTER TABLE credit_releases DROP COLUMN released_by_integration_key_id');
            });
            $this->app->instance(KeyColumns::class, new KeyColumns($this->app->make(ConnectionResolverInterface::class)));
            // The ledger, made before, keeps the columns it found; a new one asks again, as after a deploy.
            $this->app->forgetInstance(Ledger::class);

            $this->order($payer, KeysAlone::headers($made))->assertStatus(503)->assertJsonPath('error.code', 'unavailable')
                ->assertJsonPath('error.message', "You can't order credit payouts with an integration key until the update finishes.");
            $this->confirm($waiting, KeysAlone::headers($made))->assertStatus(503)->assertJsonPath('error.code', 'unavailable');
            $this->release($awaiting['payment'], KeysAlone::headers($made))->assertStatus(503)->assertJsonPath('error.code', 'unavailable');
            $this->assertSame(400, $this->app->make(LedgerReader::class)->balance($payer)->inCredit->amount, 'No credit is spent.');

            $this->confirm($waiting, [...$as, ...$this->key()])->assertStatus(201)->assertJsonPath('confirmedByPersonId', $admin->public_id);
            $this->release($awaiting['payment'], [...$as, ...$this->key()])->assertStatus(200)->assertJsonPath('awaitingDecision', false);
        } finally {
            DB::rollBack();
        }
    }

    /**
     * Order 300 of a person's credit paid out by a transfer, through the API.
     *
     * @param  Person  $payer  Whose credit.
     * @param  array<string, string>  $headers  The headers, with an idempotency key.
     * @return TestResponse<Response>
     */
    private function order(Person $payer, array $headers): TestResponse
    {
        return $this->callOperationFromRead('POST', '/api/v1/people/'.$payer->public_id.'/creditPayoutOrders', ['amount' => ['amount' => 300, 'currency' => self::CURRENCY], 'method' => 'transfer', 'note' => 'To the account on file.'], $headers);
    }

    /**
     * Confirm a payout order through the API.
     *
     * @param  string  $orderId  The order's id.
     * @param  array<string, string>  $headers  The headers, with an idempotency key.
     * @return TestResponse<Response>
     */
    private function confirm(string $orderId, array $headers): TestResponse
    {
        return $this->callOperationFromRead('POST', '/api/v1/creditPayoutOrders/'.$orderId.'/confirm', null, $headers);
    }

    /**
     * Release a payment's credit awaiting a decision, through the API.
     *
     * @param  Payment  $payment  The payment.
     * @param  array<string, string>  $headers  The headers, with an idempotency key.
     * @return TestResponse<Response>
     */
    private function release(Payment $payment, array $headers): TestResponse
    {
        return $this->callOperationFromRead('POST', '/api/v1/payments/'.$payment->public_id.'/releaseCredit', ['reason' => 'Kept for the next term, as the payer asked.'], $headers);
    }

    /**
     * A new payer with some credit: an invoice of 1000 paid with 1000 more.
     *
     * @param  int  $credit  How much credit, in minor units.
     */
    private function inCredit(int $credit): Person
    {
        $payer = $this->people->person();
        $this->ledgerRows->pay($this->ledgerRows->invoice($payer, [1000]), 1000 + $credit);

        return $payer;
    }

    /**
     * A payment a fake plugin took through a charge that succeeded, whose line's handler threw, so it is kept
     * whole as credit awaiting a decision: the company declined the refund ordered at once, so it waits for
     * the treasurer.
     *
     * @return array{payment: Payment, payer: Person}
     */
    private function awaiting(): array
    {
        $plugin = $this->fakePlugin();
        $payer = $this->people->person(name: 'Awaiting Payer');
        $method = $this->fakeMethod();
        $this->company->methodRefundsEnd[$method->token] = 'neverWorks';
        $this->payments->savedMethod($payer, $plugin, $method);
        $invoice = $this->ledgerRows->invoice($payer, [1800], type: InvoiceLineType::ClassSeat, forId: 'SampleSeat'.substr($this->unknownId()->value, 0, 12));
        $handler = $this->seats ??= $this->handlerOf(InvoiceLineType::ClassSeat);
        $handler->throws = true;
        $charge = $this->payments->charge($invoice);
        $this->work();
        $handler->throws = false;
        $this->assertSame(PaymentsChargeState::Succeeded, $this->stored(Charge::class)->whereKey($charge->id)->sole()->state);
        $payment = $this->stored(Payment::class)->where('reference', $charge->public_id)->sole();
        $this->assertTrue($this->creditOf($payment)->awaiting_decision);

        return ['payment' => $payment, 'payer' => $payer];
    }

    /**
     * The credit a payment left.
     *
     * @param  Payment  $payment  The payment.
     */
    private function creditOf(Payment $payment): Credit
    {
        return $this->stored(Credit::class)->where('from_payment_id', $payment->id)->whereNull('given_back_of_line_id')->sole();
    }
}
