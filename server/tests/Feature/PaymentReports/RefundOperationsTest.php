<?php

declare(strict_types=1);

namespace Tests\Feature\PaymentReports;

use App\Contracts\ReauthenticationVerifier;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Integrations\PaymentAbility;
use App\Enums\Ledger\LedgerExternalMethod;
use App\Enums\PaymentReports\PaymentReportsRefundState;
use App\Models\Ledger\Payment;
use App\Models\Ledger\Refund;
use App\Models\Ledger\RefundLine;
use App\Models\PaymentReports\RefundOrder;
use App\Models\People\Person;
use App\Services\Ledger\Ledger;
use App\Support\ActedBy;
use App\Support\Api\Caller;
use App\Support\PaymentReports\PaymentReportsSettings;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\ApiTestCase;
use Tests\Support\Api\GuardedWrites;
use Tests\Support\IntegrationKeys\KeyActorChecks;
use Tests\Support\IntegrationKeys\KeysAlone;

/**
 * orderRefund, confirmRefundOrder and readRefundOrder through the whole API layer: an order moves nothing, its
 * confirmation under a reauthentication sends it to the payment company once, and each refusal (PAY-10, PAY-50, PAY-69,
 * SEC-10, SEC-59, API-4).
 */
final class RefundOperationsTest extends PaymentReportsTestCase
{
    use GuardedWrites;

    public function test_an_order_moves_nothing_and_its_confirmation_gives_the_money_back_once_with_its_tax(): void
    {
        $paid = $this->paid([1000, 500], [0 => [['Sales tax', 70000, 70]]]);
        [$admin, $as] = $this->admin();

        $ordered = $this->callOperationFromRead('POST', $this->orderPath($paid['payment']), ['amount' => ['amount' => 1070, 'currency' => self::CURRENCY], 'reason' => 'The class was cancelled.'], [...$as, ...$this->key()])
            ->assertStatus(201)->assertJsonPath('state', 'awaitingConfirmation')->assertJsonPath('payer.name', 'Refund Payer')
            ->assertJsonPath('orderedByPersonId', $admin->public_id)->assertHeader('Cache-Control', 'no-store');
        $orderId = (string) $ordered->json('id');
        $this->callOperation('GET', '/api/v1/refundOrders/'.$orderId.'?include=lines', headers: $as)->assertStatus(200)->assertJsonPath('included.lines.items.0.amount.amount', 1070);
        $this->assertSame([], $this->provider->givenBack, 'Nothing moves at the order.');
        $this->assertSame(0, $this->waiting());

        $headers = [...$as, ...$this->key()];
        $this->callOperationFromRead('POST', $this->confirmPath($orderId), null, $headers)->assertStatus(202)->assertJsonPath('state', 'ordered')->assertJsonPath('confirmedByPersonId', $admin->public_id);
        $this->callOperationFromRead('POST', $this->confirmPath($orderId), null, $headers)->assertStatus(202)->assertJsonPath('state', 'ordered');
        $this->callOperationFromRead('POST', $this->confirmPath($orderId), null, [...$as, ...$this->key()])->assertStatus(202);
        $this->work();

        $this->callOperation('GET', '/api/v1/refundOrders/'.$orderId, headers: $as)->assertStatus(200)->assertJsonPath('state', 'succeeded')
            ->assertJsonPath('givenBackOn', $this->ledgerRows->day(0))->assertHeader('Cache-Control', 'no-store');
        $this->assertSame([$orderId => 1], $this->provider->givenBack, 'The company gave the money back once.');
        $refund = $this->stored(Refund::class)->where('reference', $orderId)->sole();
        $this->assertSame([$paid['payment']->id, $admin->id], [$refund->payment_id, $refund->made_by_person_id]);
        $lines = $this->stored(RefundLine::class)->where('refund_id', $refund->id)->orderBy('id')->get();
        $this->assertSame([[70, true], [1000, false]], $lines->map(static fn (RefundLine $line): array => [$line->amount, $line->invoice_line_tax_id !== null])->sort()->values()->all(), 'The tax goes back with the amount it belonged to.');
        $this->assertSame(1, $this->hooksAbout('payment.refunded', 'paymentId', $paid['payment']->public_id));
    }

    public function test_a_refund_larger_than_what_is_left_is_refused_counting_one_under_way(): void
    {
        $paid = $this->paid([1800]);
        [, $as] = $this->admin();
        $body = fn (int $amount): array => ['amount' => ['amount' => $amount, 'currency' => self::CURRENCY], 'reason' => 'Too much.'];

        $this->callOperationFromRead('POST', $this->orderPath($paid['payment']), $body(1801), [...$as, ...$this->key()])->assertStatus(422)->assertJsonPath('error.code', 'refundTooLarge');
        $this->confirmed($paid['payment'], 1000);
        $this->callOperationFromRead('POST', $this->orderPath($paid['payment']), $body(801), [...$as, ...$this->key()])->assertStatus(422)->assertJsonPath('error.code', 'refundTooLarge');
        $waiting = $this->ordered($paid['payment'], 800);
        $this->work();
        $this->callOperationFromRead('POST', $this->orderPath($paid['payment']), $body(1), [...$as, ...$this->key()])->assertStatus(201);
        $this->callOperationFromRead('POST', $this->confirmPath($waiting->public_id), null, [...$as, ...$this->key()])->assertStatus(202);
        $this->callOperationFromRead('POST', $this->orderPath($paid['payment']), $body(1), [...$as, ...$this->key()])->assertStatus(422)->assertJsonPath('error.code', 'refundTooLarge');
        $this->work();

        $this->assertSame(1800, (int) $this->stored(RefundLine::class)->whereIn('refund_id', $this->stored(Refund::class)->select('id')->where('payment_id', $paid['payment']->id))->sum('amount'));
    }

    public function test_a_line_named_takes_what_goes_back_from_it_and_one_the_payment_did_not_pay_is_refused(): void
    {
        $paid = $this->paid([1000, 800]);
        [, $as] = $this->admin();
        $lines = $this->linesOf($paid['invoice']);

        $this->callOperationFromRead('POST', $this->orderPath($paid['payment']), ['amount' => ['amount' => 300, 'currency' => self::CURRENCY], 'reason' => 'A part.', 'lines' => [['lineId' => $lines[1]->public_id, 'amount' => 300]]], [...$as, ...$this->key()])
            ->assertStatus(201);
        $ordered = $this->stored(RefundOrder::class)->where('payment_id', $paid['payment']->id)->orderByDesc('id')->firstOrFail();
        $this->assertSame([['lineId' => $lines[1]->public_id, 'amount' => ['amount' => 300, 'currency' => self::CURRENCY]]], array_map(static fn (array $line): array => ApiTestCase::withoutTags($line), (array) $this->callOperation('GET', '/api/v1/refundOrders/'.$ordered->public_id.'/lines', headers: $as)->assertStatus(200)->json('items')));
        $other = $this->linesOf($this->ledgerRows->invoice($paid['payer'], [100]))[0];
        $this->callOperationFromRead('POST', $this->orderPath($paid['payment']), ['amount' => ['amount' => 100, 'currency' => self::CURRENCY], 'reason' => 'A part.', 'lines' => [['lineId' => $other->public_id, 'amount' => 100]]], [...$as, ...$this->key()])
            ->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        $this->callOperationFromRead('POST', $this->orderPath($paid['payment']), ['amount' => ['amount' => 300, 'currency' => self::CURRENCY], 'reason' => 'A part.', 'lines' => [['lineId' => $lines[0]->public_id, 'amount' => 200]]], [...$as, ...$this->key()])
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['lines']]]);
        $this->callOperationFromRead('POST', $this->orderPath($paid['payment']), ['amount' => ['amount' => 300, 'currency' => 'EUR'], 'reason' => 'A part.'], [...$as, ...$this->key()])
            ->assertStatus(422)->assertJsonPath('error.code', 'currencyRefused');
    }

    public function test_an_orders_lines_are_listed_in_the_order_named_a_page_at_a_time_to_its_payer_and_refused_to_another_person(): void
    {
        $paid = $this->paid([1000, 800]);
        [, $as] = $this->admin();
        [, $payer] = $this->signedIn(person: $paid['payer']);
        [, $stranger] = $this->signedIn();
        $lines = $this->linesOf($paid['invoice']);
        $this->callOperationFromRead('POST', $this->orderPath($paid['payment']), ['amount' => ['amount' => 500, 'currency' => self::CURRENCY], 'reason' => 'A part.',
            'lines' => [['lineId' => $lines[1]->public_id, 'amount' => 300], ['lineId' => $lines[0]->public_id, 'amount' => 200]]], [...$as, ...$this->key()])->assertStatus(201);
        $order = $this->stored(RefundOrder::class)->where('payment_id', $paid['payment']->id)->sole();
        $path = '/api/v1/refundOrders/'.$order->public_id.'/lines';

        $first = $this->callOperation('GET', $path.'?limit=1', headers: $payer)->assertStatus(200)->assertHeader('Cache-Control', 'no-store');
        $this->assertSame([[$lines[1]->public_id, 300]], array_map(static fn (array $line): array => [$line['lineId'], $line['amount']['amount']], (array) $first->json('items')));
        $next = $this->callOperation('GET', $path.'?limit=1&cursor='.urlencode((string) $first->json('nextCursor')), headers: $payer)->assertStatus(200);
        $this->assertSame([[$lines[0]->public_id, 200]], array_map(static fn (array $line): array => [$line['lineId'], $line['amount']['amount']], (array) $next->json('items')), 'In the order the lines were named.');
        $this->assertNull($next->json('nextCursor'));
        $this->assertSame([$lines[1]->public_id, $lines[0]->public_id], array_column((array) $this->callOperation('GET', '/api/v1/refundOrders/'.$order->public_id.'?include=lines', headers: $as)->assertStatus(200)->json('included.lines.items'), 'lineId'), 'The read gives the first page.');

        $this->callOperation('GET', $path, headers: $stranger)->assertStatus(403);
    }

    public function test_part_of_a_payment_needs_the_plugins_ability_and_the_whole_does_not(): void
    {
        $abilities = array_values(array_filter(PaymentAbility::cases(), static fn (PaymentAbility $ability): bool => $ability !== PaymentAbility::RefundsInPart));
        $paid = $this->paid([1800], manifest: ['abilities' => array_map(static fn (PaymentAbility $ability): string => $ability->value, $abilities)]);
        [, $as] = $this->admin();

        $this->callOperationFromRead('POST', $this->orderPath($paid['payment']), ['amount' => ['amount' => 900, 'currency' => self::CURRENCY], 'reason' => 'Half.'], [...$as, ...$this->key()])
            ->assertStatus(422)->assertJsonPath('error.code', 'partRefundNotOffered');
        $this->callOperationFromRead('POST', $this->orderPath($paid['payment']), ['amount' => ['amount' => 1800, 'currency' => self::CURRENCY], 'reason' => 'All.'], [...$as, ...$this->key()])->assertStatus(201);
    }

    public function test_a_payment_recorded_by_hand_or_without_its_charge_is_not_refunded_through_a_plugin(): void
    {
        [$admin, $as] = $this->admin();
        $payer = $this->people->person();
        $invoice = $this->ledgerRows->invoice($payer, [1200]);
        $byHand = $this->app->make(Ledger::class)->recordExternalPayment($invoice, $this->ledgerRows->money(1200), LedgerExternalMethod::Check, $this->ledgerRows->day(0), null, ActedBy::person($admin));
        $this->assertInstanceOf(Payment::class, $byHand);
        $noCharge = $this->ledgerRows->pay($this->ledgerRows->invoice($payer, [500]));

        foreach ([$byHand, $noCharge] as $payment) {
            $this->callOperationFromRead('POST', $this->orderPath($payment), ['amount' => ['amount' => 100, 'currency' => self::CURRENCY], 'reason' => 'Back.'], [...$as, ...$this->key()])
                ->assertStatus(422)->assertJsonPath('error.code', 'notRefundableHere');
        }
        $this->assertSame(0, $this->stored(RefundOrder::class)->whereIn('payment_id', [$byHand->id, $noCharge->id])->count());
    }

    public function test_an_order_nobody_confirms_lapses_by_the_setting_and_is_never_confirmed(): void
    {
        $paid = $this->paid([1800]);
        $order = $this->ordered($paid['payment'], 500);
        $days = PaymentReportsSettings::DEFAULT_REFUND_ORDER_DAYS;

        $this->travelTo($order->ordered_at->addDays($days));
        [, $as] = $this->admin();
        $this->callOperation('GET', '/api/v1/refundOrders/'.$order->public_id, headers: $as)->assertStatus(200)->assertJsonPath('state', 'awaitingConfirmation');
        $this->travelTo($order->ordered_at->addDays($days)->addSecond());
        [, $as] = $this->admin();
        $this->callOperation('GET', '/api/v1/refundOrders/'.$order->public_id, headers: $as)->assertStatus(200)->assertJsonPath('state', 'lapsed');
        $this->callOperationFromRead('POST', $this->confirmPath($order->public_id), null, [...$as, ...$this->key()])->assertStatus(422)->assertJsonPath('error.code', 'refundOrderLapsed');

        $this->assertSame(PaymentReportsRefundState::AwaitingConfirmation, $this->fresh($order)->state, 'Nothing is stored of its lapsing.');
        $this->assertSame(0, $this->waiting());
    }

    public function test_confirming_a_refund_asks_a_standing_reauthentication_which_covers_every_order(): void
    {
        $paid = $this->paid([1800]);
        $first = $this->ordered($paid['payment'], 500);
        $second = $this->ordered($paid['payment'], 600);
        [, $as] = $this->admin();
        $this->swap(ReauthenticationVerifier::class, new class implements ReauthenticationVerifier
        {
            /**
             * A standing reauthentication is there, given for another action; a reauthentication for one call never is.
             *
             * @param  Caller  $caller  Who is calling.
             * @param  Reauthentication  $asked  What is asked for.
             * @param  string  $operationId  The operation.
             * @param  list<string>  $recordIds  The ids in the path.
             */
            #[\Override]
            public function hasReauthentication(Caller $caller, Reauthentication $asked, string $operationId, array $recordIds): bool
            {
                return $asked === Reauthentication::Recent;
            }

            /**
             * The claim holds.
             */
            #[\Override]
            public function claim(): bool
            {
                return true;
            }
        });

        $this->callOperationFromRead('POST', $this->confirmPath($first->public_id), null, [...$as, ...$this->key()])->assertStatus(202);
        $this->callOperationFromRead('POST', $this->confirmPath($second->public_id), null, [...$as, ...$this->key()])->assertStatus(202);

        $this->assertSame(PaymentReportsRefundState::Ordered, $this->fresh($first)->state);
        $this->assertSame(PaymentReportsRefundState::Ordered, $this->fresh($second)->state);
    }

    public function test_a_confirmation_rolled_back_leaves_no_job_and_no_change(): void
    {
        $paid = $this->paid([1800]);
        [$admin] = $this->admin();
        $order = $this->ordered($paid['payment'], 500, $admin);

        try {
            DB::transaction(function () use ($order, $admin): void {
                $this->assertNotInstanceOf(Refusal::class, $this->orders()->confirm($order, ActedBy::person($admin)));

                throw new \RuntimeException('The operation failed after the refund was confirmed.');
            });
        } catch (\RuntimeException) {
        }

        $this->assertSame(PaymentReportsRefundState::AwaitingConfirmation, $this->fresh($order)->state);
        $this->assertSame(0, $this->waiting());
        $this->work();
        $this->assertSame([], $this->provider->givenBack);
    }

    public function test_a_member_a_key_an_unknown_payment_an_undeclared_field_and_a_missing_key_are_refused(): void
    {
        $paid = $this->paid([1800]);
        [, $own] = $this->signedIn(person: $paid['payer']);
        [, $as] = $this->admin();
        $body = ['amount' => ['amount' => 100, 'currency' => self::CURRENCY], 'reason' => 'Back.'];

        $this->callOperationFromRead('POST', $this->orderPath($paid['payment']), $body, [...$own, ...$this->key()])->assertStatus(403)->assertJsonPath('error.permission', 'money.refundOrder.create');
        $this->callOperationFromRead('POST', '/api/v1/payments/'.$this->unknownId()->value.'/refundOrders', $body, [...$as, ...$this->key()])->assertStatus(404);
        $this->callOperationFromRead('POST', $this->orderPath($paid['payment']), [...$body, 'state' => 'succeeded'], [...$as, ...$this->key()])->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
        $this->freshKeyForEachWrite = false;
        $this->callOperationFromRead('POST', $this->orderPath($paid['payment']), $body, $as)->assertStatus(400)->assertJsonPath('error.code', 'idempotencyKeyNeeded');

        $this->assertSame(0, $this->stored(RefundOrder::class)->where('payment_id', $paid['payment']->id)->count());
    }

    public function test_a_payer_the_caller_may_not_be_given_is_refused_as_an_unknown_id_is(): void
    {
        foreach ([VisibilityClass::Money] as $class) {
            $paid = $this->paid([1800]);
            $order = $this->ordered($paid['payment'], 100);
            [, $as] = $this->blindTo($class);
            $body = ['amount' => ['amount' => 100, 'currency' => self::CURRENCY], 'reason' => 'Back.'];

            $read = $this->callOperation('GET', '/api/v1/refundOrders/'.$order->public_id, headers: $as);
            $unknownRead = $this->callOperation('GET', '/api/v1/refundOrders/'.$this->unknownId()->value, headers: $as);
            $orderIt = $this->callOperationFromRead('POST', $this->orderPath($paid['payment']), $body, [...$as, ...$this->key()]);
            $unknownOrder = $this->callOperationFromRead('POST', '/api/v1/payments/'.$this->unknownId()->value.'/refundOrders', $body, [...$as, ...$this->key()]);
            $confirm = $this->callOperationFromRead('POST', $this->confirmPath($order->public_id), null, [...$as, ...$this->key()]);
            $unknownConfirm = $this->callOperationFromRead('POST', $this->confirmPath($this->unknownId()->value), null, [...$as, ...$this->key()]);

            $read->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', $class->getVisibilityPermission()->value);
            $this->assertSame($read->getContent(), $unknownRead->getContent(), $class->value);
            $orderIt->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', $class->getVisibilityPermission()->value);
            $this->assertSame($orderIt->getContent(), $unknownOrder->getContent(), $class->value);
            $confirm->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', $class->getVisibilityPermission()->value);
            $this->assertSame($confirm->getContent(), $unknownConfirm->getContent(), $class->value);
            $this->assertSame(PaymentReportsRefundState::AwaitingConfirmation, $this->fresh($order)->state);
        }
    }

    public function test_confirming_a_refund_is_refused_without_its_tag_and_from_a_stale_one_and_taken_from_the_current_one(): void
    {
        [, $as] = $this->admin();
        $this->reauthentications->given = true;

        $this->assertRefusedWithoutTag($this->confirmations(), $as);
        $this->assertStaleRefusedAndCurrentTaken($this->confirmations(), $as);
    }

    public function test_a_weak_tag_and_any_tag_are_refused_and_a_token_and_a_key_are_held_to_the_tag_as_a_person_is(): void
    {
        [, $as] = $this->admin();
        $this->reauthentications->given = true;
        $holds = [Permission::MoneyRefundOrderCreate, Permission::MoneyPaymentEdit, Permission::MoneyRefundCreate, Permission::MoneyRefundOrderConfirm, Permission::MoneyRefundOrderSettle, Permission::MoneyInvoiceView, Permission::MoneyPaymentView, Permission::MoneyChargeView, Permission::MoneyRefundOrderView, Permission::MoneyAccountView, Permission::MembersPersonView, Permission::MembersPersonPhotoView];
        [, $token] = $this->signedInWithPersonalToken($holds, KeyActorChecks::withFactor($this->app, $this->people));
        $key = KeysAlone::headers(KeysAlone::make($this->app, $this->people, $holds));

        $this->assertWeakAndAnyRefused($this->confirmations()['confirmRefundOrder'], $as);
        $this->assertGuardedFor($this->confirmations()['confirmRefundOrder'], $token, 'A personal token');
        $this->assertGuardedFor($this->confirmations()['confirmRefundOrder'], $key, 'An integration key');
    }

    /**
     * Confirming an order to refund a payment, the order's tag guarding what goes back: its reason, as another
     * admin words it again meanwhile.
     *
     * @return array<string, array{record: \Closure(): string, write: \Closure(string, array<string, string>): TestResponse<Response>, meanwhile: \Closure(string): void, stored: \Closure(string): mixed}>
     */
    private function confirmations(): array
    {
        return [
            'confirmRefundOrder' => [
                'record' => fn (): string => '/api/v1/refundOrders/'.$this->ordered($this->paid()['payment'], 700)->public_id,
                'write' => fn (string $read, array $headers): TestResponse => $this->callOperation('POST', $read.'/confirm', null, [...$headers, ...$this->key()]),
                'meanwhile' => function (string $read): void {
                    DB::transaction(function () use ($read): void {
                        $order = $this->stored(RefundOrder::class)->where('public_id', basename($read))->firstOrFail();
                        $order->reason = 'Worded again meanwhile.';
                        $order->save();
                    });
                },
                'stored' => static fn (string $read): array => [(array) DB::table('refund_orders')->where('public_id', basename($read))->first(), DB::table('refunds')->count()],
            ],
        ];
    }

    /**
     * The path that orders a refund of a payment.
     *
     * @param  Payment  $payment  The payment.
     */
    private function orderPath(Payment $payment): string
    {
        return '/api/v1/payments/'.$payment->public_id.'/refundOrders';
    }

    /**
     * The path that confirms an order.
     *
     * @param  string  $orderId  The order's id.
     */
    private function confirmPath(string $orderId): string
    {
        return '/api/v1/refundOrders/'.$orderId.'/confirm';
    }

    /**
     * A caller who holds what a refunding admin holds but the permission that shows a class of the payer's details.
     *
     * @param  VisibilityClass  $class  The class the caller may not see.
     * @return array{0: Person, 1: array<string, string>}
     */
    private function blindTo(VisibilityClass $class): array
    {
        return $this->signedIn(array_values(array_filter([Permission::MoneyRefundOrderCreate, Permission::MoneyPaymentEdit, Permission::MoneyRefundCreate, Permission::MoneyRefundOrderConfirm, Permission::MoneyRefundOrderSettle, Permission::MoneyPaymentView, Permission::MoneyChargeView, Permission::MoneyRefundOrderView, Permission::MoneyAccountView, Permission::MembersPersonView, Permission::MembersPersonPhotoView], static fn (Permission $granted): bool => $granted !== $class->getVisibilityPermission())));
    }
}
