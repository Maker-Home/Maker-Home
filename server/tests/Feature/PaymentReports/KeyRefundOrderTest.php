<?php

declare(strict_types=1);

namespace Tests\Feature\PaymentReports;

use App\Enums\Catalogue\Permission;
use App\Models\Ledger\Payment;
use App\Models\Ledger\Refund;
use App\Models\PaymentReports\RefundOrder;
use App\Models\People\Person;
use App\Services\Audit\MigrationWindow;
use App\Services\IntegrationKeys\KeyColumns;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\IntegrationKeys\KeyActorChecks;
use Tests\Support\IntegrationKeys\KeyColumnChecks;
use Tests\Support\IntegrationKeys\KeysAlone;

/**
 * An integration key orders a refund and confirms it (docs/design.md PAY-10, SEC-59, API-22, AUD-1): a key
 * given the permission to refund orders one, once for one press, and confirms it, once, and exactly one
 * refund goes back through the payment company. The order names the key as who ordered and confirmed it and
 * no person, with the key as its audit entries' actor, and the key is given only to a reader who may see
 * integration keys. A key without the permission is refused with nothing ordered or given back. A person's
 * order names the person, and so does one by a personal token and one by the frontend's key beside a
 * person's token. Until the migration that keeps the key has run, a key is refused and a person's order is
 * taken. Money moves, so each protection has its test.
 */
final class KeyRefundOrderTest extends PaymentReportsTestCase
{
    /** What a key, or an admin, who refunds is given. */
    private const array REFUNDS = [Permission::MoneyRefundOrderCreate, Permission::MoneyPaymentEdit, Permission::MoneyRefundCreate, Permission::MoneyRefundOrderConfirm, Permission::MoneyRefundOrderSettle, Permission::MoneyPaymentView, Permission::MoneyChargeView, Permission::MoneyRefundOrderView, Permission::MoneyAccountView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView];

    public function test_a_key_orders_and_confirms_a_refund_and_one_refund_goes_back_in_the_name_of_the_key(): void
    {
        $this->freezeTime();
        $paid = $this->paid([1800]);
        $made = KeysAlone::make($this->app, $this->people, [...self::REFUNDS, Permission::SystemIntegrationKeyView]);
        $headers = KeysAlone::headers($made);

        $ordered = $this->order($paid['payment'], $headers)->assertStatus(201)->assertHeader('Cache-Control', 'no-store')
            ->assertJsonPath('orderedByPersonId', null)->assertJsonPath('orderedByIntegrationKey.id', $made->key->public_id);
        $again = $this->order($paid['payment'], $headers)->assertStatus(201);
        $this->assertSame($ordered->json(), $again->json(), 'The repeat answers the first.');
        $orderId = (string) $ordered->json('id');
        $confirming = KeysAlone::headers($made);
        $confirmed = $this->confirm($orderId, $confirming)->assertStatus(202)->assertJsonPath('state', 'ordered')->assertJsonPath('confirmedByIntegrationKey.id', $made->key->public_id);
        $this->assertSame($confirmed->json(), $this->confirm($orderId, $confirming)->assertStatus(202)->json(), 'The repeat answers the first.');
        $this->confirm($orderId, KeysAlone::headers($made))->assertStatus(202);
        KeyActorChecks::assertActorIsTheKey($this, $orderId, $made);
        $this->work();

        $order = $this->stored(RefundOrder::class)->where('public_id', $orderId)->sole();
        $this->assertSame(1, $this->stored(RefundOrder::class)->where('payment_id', $paid['payment']->id)->count(), 'One order.');
        $this->assertSame([null, $made->key->id, null, $made->key->id], [$order->ordered_by_person_id, $order->ordered_by_integration_key_id, $order->confirmed_by_person_id, $order->confirmed_by_integration_key_id]);
        $this->assertSame([$orderId => 1], $this->company->givenBack, 'The company gave the money back once.');
        $refund = $this->stored(Refund::class)->where('reference', $orderId)->sole();
        $this->assertSame([null, $made->key->id], [$refund->made_by_person_id, $refund->made_by_integration_key_id], 'One refund, which names the key that ordered it.');
        KeyColumnChecks::assertHeld($this, $this->app, 'refunds', $refund->id, 'made', $this->people->person()->id);
        $someone = $this->people->person();
        KeyColumnChecks::assertHeld($this, $this->app, 'refund_orders', $order->id, 'ordered', $someone->id);
        KeyColumnChecks::assertHeld($this, $this->app, 'refund_orders', $order->id, 'confirmed', $someone->id);
        [, $unseeing] = $this->admin();
        $this->callOperation('GET', '/api/v1/refundOrders/'.$orderId, headers: $unseeing)->assertStatus(200)
            ->assertJsonPath('orderedByIntegrationKey.id', $made->key->public_id)->assertJsonPath('confirmedByIntegrationKey.id', $made->key->public_id);
    }

    public function test_a_key_without_the_permission_is_refused_and_a_persons_order_names_the_person(): void
    {
        $this->freezeTime();
        $paid = $this->paid([1800]);
        $unable = KeysAlone::make($this->app, $this->people, [Permission::MoneyPaymentView, Permission::MoneyChargeView, Permission::MoneyRefundOrderView, Permission::MembersPersonView, Permission::MoneyAccountView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $waiting = $this->ordered($paid['payment'], 500);
        [$admin, $as] = $this->admin();

        $this->order($paid['payment'], KeysAlone::headers($unable))->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->confirm($waiting->public_id, KeysAlone::headers($unable))->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->work();
        $this->assertSame(1, $this->stored(RefundOrder::class)->where('payment_id', $paid['payment']->id)->count(), 'Nothing more is ordered.');
        $this->assertNull($this->fresh($waiting)->confirmed_at, 'Nothing is confirmed.');
        $this->assertSame([], $this->company->givenBack, 'Nothing goes back.');

        $orderId = (string) $this->order($paid['payment'], [...$as, ...$this->key()])->assertStatus(201)->assertJsonPath('orderedByPersonId', $admin->public_id)->json('id');
        $this->confirm($orderId, [...$as, ...$this->key()])->assertStatus(202)->assertJsonPath('confirmedByPersonId', $admin->public_id);

        $order = $this->stored(RefundOrder::class)->where('public_id', $orderId)->sole();
        $this->assertSame([$admin->id, null, $admin->id, null], [$order->ordered_by_person_id, $order->ordered_by_integration_key_id, $order->confirmed_by_person_id, $order->confirmed_by_integration_key_id]);
    }

    public function test_a_personal_token_and_the_frontends_key_beside_a_persons_token_each_record_the_person(): void
    {
        $this->freezeTime();
        $first = $this->paid([1800]);
        $second = $this->paid([1800]);
        [$owner, $token] = $this->signedInWithPersonalToken(self::REFUNDS, KeyActorChecks::withFactor($this->app, $this->people));
        [$beside, $as] = $this->signedIn(self::REFUNDS);
        $frontend = [...$as, ...KeyActorChecks::frontendKey($this->app)];

        $byToken = (string) $this->order($first['payment'], [...$token, ...$this->key()])->assertStatus(201)->json('id');
        $this->confirm($byToken, [...$token, ...$this->key()])->assertStatus(202);
        $byFrontend = (string) $this->order($second['payment'], [...$frontend, ...$this->key()])->assertStatus(201)->json('id');
        $this->confirm($byFrontend, [...$frontend, ...$this->key()])->assertStatus(202);

        foreach ([[$byToken, $owner->id], [$byFrontend, $beside->id]] as [$orderId, $person]) {
            $order = $this->stored(RefundOrder::class)->where('public_id', $orderId)->sole();
            $this->assertSame([$person, null, $person, null], [$order->ordered_by_person_id, $order->ordered_by_integration_key_id, $order->confirmed_by_person_id, $order->confirmed_by_integration_key_id]);
        }
    }

    public function test_while_the_column_is_pending_a_key_is_refused_and_a_persons_order_is_taken(): void
    {
        $this->freezeTime();
        $paid = $this->paid([1800]);
        $made = KeysAlone::make($this->app, $this->people, self::REFUNDS);
        [$admin, $as] = $this->admin();
        DB::beginTransaction();
        try {
            $this->app->make(MigrationWindow::class)->during(static function (): void {
                DB::statement('ALTER TABLE refund_orders DROP COLUMN confirmed_by_integration_key_id');
            });
            $this->app->instance(KeyColumns::class, new KeyColumns($this->app->make(ConnectionResolverInterface::class)));

            $this->order($paid['payment'], KeysAlone::headers($made))->assertStatus(503)->assertJsonPath('error.code', 'unavailable')
                ->assertJsonPath('error.message', "You can't order refunds with an integration key until the update finishes.");
            $this->assertSame(0, $this->stored(RefundOrder::class)->where('payment_id', $paid['payment']->id)->count());
            $this->order($paid['payment'], [...$as, ...$this->key()])->assertStatus(201)->assertJsonPath('orderedByPersonId', $admin->public_id);
        } finally {
            DB::rollBack();
        }
    }

    /**
     * Order a refund of the whole of a payment of 1800 through the API.
     *
     * @param  Payment  $payment  The payment.
     * @param  array<string, string>  $headers  The headers, with an idempotency key.
     * @return TestResponse<Response>
     */
    private function order(Payment $payment, array $headers): TestResponse
    {
        return $this->callOperationFromRead('POST', '/api/v1/payments/'.$payment->public_id.'/refundOrders', ['amount' => ['amount' => 1800, 'currency' => self::CURRENCY], 'reason' => 'The class was cancelled.'], $headers);
    }

    /**
     * Confirm an order through the API.
     *
     * @param  string  $orderId  The order's id.
     * @param  array<string, string>  $headers  The headers, with an idempotency key.
     * @return TestResponse<Response>
     */
    private function confirm(string $orderId, array $headers): TestResponse
    {
        return $this->callOperationFromRead('POST', '/api/v1/refundOrders/'.$orderId.'/confirm', null, $headers);
    }
}
