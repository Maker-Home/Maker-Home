<?php

declare(strict_types=1);

namespace Tests\Feature\PaymentReports;

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\QueueKey;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\PaymentReports\PaymentReportsRefundState;
use App\Enums\Payments\PaymentsChargeState;
use App\Enums\Queues\QueueRecordType;
use App\Models\Ledger\Credit;
use App\Models\Ledger\CreditRelease;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\Payment;
use App\Models\Ledger\Refund;
use App\Models\Ledger\RefundCredit;
use App\Models\Payments\Charge;
use App\Models\People\Person;
use App\Services\Ledger\LedgerReader;
use App\Support\ActedBy;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Memberships\Money;
use App\Support\Queues\QueueDeclaration;
use App\Support\Queues\QueueDeclarations;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Api\GuardedWrites;
use Tests\Support\IntegrationKeys\KeyActorChecks;
use Tests\Support\IntegrationKeys\KeysAlone;
use Tests\Support\Ledger\RecordingPaidLineHandler;

/**
 * A payment kept as credit awaiting a decision, and its way out (docs/design.md PAY-41, PAY-54, QUE-3): it is
 * in the treasurer's queue until it is decided; refunded to where it came from, whole or in part, by an
 * order that takes the amount from its credit; or released as credit the payer can spend, once. Each is a
 * new row, and neither is taken while the other holds it.
 */
final class CreditAwaitingDecisionTest extends PaymentReportsTestCase
{
    use GuardedWrites;

    /** The handler of seats, registered once for the test. */
    private ?RecordingPaidLineHandler $seats = null;

    public function test_a_payment_that_could_not_be_applied_is_refunded_whole_from_its_credit_and_leaves_the_queue(): void
    {
        $awaiting = $this->awaiting();
        $payment = $awaiting['payment'];
        $item = $this->queue()->reader()->find($payment->publicId());
        $this->assertNotNull($item, 'It is in the treasurer\'s queue.');
        $this->assertSame([QueueRecordType::Payment, $awaiting['payer']->id], [$item->type, $item->person?->id]);

        $order = $this->confirmed($payment, 1800);
        $this->assertSame(1800, $this->fresh($order)->credit_amount, 'The order takes the amount from the payment\'s credit.');
        $this->work();

        $this->assertSame(PaymentReportsRefundState::Succeeded, $this->fresh($order)->state);
        $refund = $this->stored(Refund::class)->where('payment_id', $payment->id)->sole();
        $this->assertSame(1800, (int) $this->stored(RefundCredit::class)->where('refund_id', $refund->id)->sum('amount'));
        $balance = $this->app->make(LedgerReader::class)->balance($awaiting['payer']);
        $this->assertSame([0, 0], [$balance->awaitingDecision->amount, $balance->inCredit->amount]);
        $this->assertNull($this->queue()->reader()->find($payment->publicId()), 'Decided, it leaves the queue.');
        $again = $this->orders()->order($payment, new Money(1, self::CURRENCY), null, 'Once more.', ActedBy::person($this->admin()[0]));
        $this->assertInstanceOf(Refusal::class, $again);
        $this->assertSame(RefusalCode::RefundTooLarge, $again->code);
        [, $as] = $this->admin();
        $this->callOperation('GET', '/api/v1/payments/'.$payment->public_id, headers: $as)->assertStatus(200)
            ->assertJsonPath('awaitingDecision', false)->assertJsonPath('refunded.amount', 1800)->assertJsonPath('leftAsCredit.amount', 0);
    }

    public function test_part_of_it_refunded_leaves_the_rest_awaiting(): void
    {
        $awaiting = $this->awaiting();

        $this->confirmed($awaiting['payment'], 500);
        $this->work();

        $this->assertSame(1300, $this->app->make(LedgerReader::class)->balance($awaiting['payer'])->awaitingDecision->amount);
        $this->assertNotNull($this->queue()->reader()->find($awaiting['payment']->publicId()));
        $tooLarge = $this->orders()->order($awaiting['payment'], new Money(1301, self::CURRENCY), null, 'Too much.', ActedBy::person($this->admin()[0]));
        $this->assertInstanceOf(Refusal::class, $tooLarge);
        $this->assertSame(RefusalCode::RefundTooLarge, $tooLarge->code);
    }

    public function test_a_payment_that_could_not_be_applied_is_released_as_credit_the_payer_spends_once(): void
    {
        $awaiting = $this->awaiting();
        $payment = $awaiting['payment'];
        [$admin, $as] = $this->releaser();
        $releases = $this->stored(CreditRelease::class)->count();

        $this->callOperationFromRead('POST', $this->releasePath($payment), ['reason' => 'Kept for the next term, as the payer asked.'], [...$as, ...$this->key()])->assertStatus(200)
            ->assertHeader('Cache-Control', 'no-store')->assertJsonPath('id', $payment->public_id)->assertJsonPath('awaitingDecision', false)->assertJsonPath('leftAsCredit.amount', 1800);
        $this->callOperationFromRead('POST', $this->releasePath($payment), ['reason' => 'Pressed again.'], [...$as, ...$this->key()])->assertStatus(200)->assertJsonPath('awaitingDecision', false);

        $this->assertSame($releases + 1, $this->stored(CreditRelease::class)->count(), 'A second release writes nothing.');
        $release = $this->stored(CreditRelease::class)->where('released_by_person_id', $admin->id)->sole();
        $this->assertSame('Kept for the next term, as the payer asked.', $release->reason);
        $balance = $this->app->make(LedgerReader::class)->balance($awaiting['payer']);
        $this->assertSame([0, 0], [$balance->awaitingDecision->amount, $balance->inCredit->amount], 'Released, it is spent at once on what the payer owes.');
        $this->assertSame(0, $this->app->make(LedgerReader::class)->view($awaiting['invoice'])->owed(), 'The line the payment could not pay is paid by the credit.');
        $this->assertNull($this->queue()->reader()->find($payment->publicId()));
        $next = $this->ledgerRows->invoice($awaiting['payer'], [1000]);
        $this->assertSame(0, $this->ledger()->spendCredit($next), 'Nothing is left to spend twice.');
    }

    public function test_the_release_repeated_under_one_key_answers_the_first_and_spends_once(): void
    {
        $awaiting = $this->awaiting();
        $payment = $awaiting['payment'];
        $later = $this->ledgerRows->invoice($awaiting['payer'], [1000], dueInDays: 5);
        [, $as] = $this->releaser();
        $key = $this->key();
        $releases = $this->stored(CreditRelease::class)->count();

        $first = $this->callOperationFromRead('POST', $this->releasePath($payment), ['reason' => 'Kept for the next term.'], [...$as, ...$key])->assertStatus(200);
        $again = $this->callOperationFromRead('POST', $this->releasePath($payment), ['reason' => 'Kept for the next term.'], [...$as, ...$key])->assertStatus(200);

        $this->assertSame($first->json(), $again->json(), 'The repeat answers the first.');
        $this->assertSame($releases + 1, $this->stored(CreditRelease::class)->count());
        $reader = $this->app->make(LedgerReader::class);
        $this->assertSame([0, 1000, 0], [$reader->view($awaiting['invoice'])->owed(), $reader->view($later)->owed(), $reader->spendableTotal($awaiting['payer'])], 'The credit was spent once, on the line it could not pay.');
    }

    public function test_released_credit_leaves_a_line_a_charge_on_its_way_pays_to_that_charge(): void
    {
        $awaiting = $this->awaiting();
        $sooner = $this->ledgerRows->invoice($awaiting['payer'], [1000], dueInDays: -5);
        $charge = $this->payments->charge($sooner);
        [, $as] = $this->releaser();

        $this->callOperationFromRead('POST', $this->releasePath($awaiting['payment']), ['reason' => 'Kept for the next term.'], [...$as, ...$this->key()])->assertStatus(200);

        $reader = $this->app->make(LedgerReader::class);
        $this->assertSame([1000, 0, 0], [$reader->view($sooner)->owed(), $reader->view($awaiting['invoice'])->owed(), $reader->spendableTotal($awaiting['payer'])], 'The invoice due first is left to its charge, and the credit pays the next.');
        $this->assertSame(PaymentsChargeState::Ordered, $this->stored(Charge::class)->whereKey($charge->id)->sole()->state);
    }

    public function test_a_credit_is_not_released_while_a_refund_of_it_is_under_way_nor_refunded_once_released(): void
    {
        $awaiting = $this->awaiting(refunds: 'pending');
        $this->confirmed($awaiting['payment'], 800);
        $this->work();
        [, $as] = $this->releaser();

        $this->callOperationFromRead('POST', $this->releasePath($awaiting['payment']), ['reason' => 'Keep it.'], [...$as, ...$this->key()])->assertStatus(409)->assertJsonPath('error.code', 'refundUnderWay');
        $this->assertSame(0, $this->stored(CreditRelease::class)->where('credit_id', $this->creditOf($awaiting['payment'])->id)->count());

        $other = $this->awaiting();
        $this->callOperationFromRead('POST', $this->releasePath($other['payment']), ['reason' => 'Keep it.'], [...$as, ...$this->key()])->assertStatus(200);
        $refused = $this->orders()->order($other['payment'], new Money(100, self::CURRENCY), null, 'Back.', ActedBy::person($this->admin()[0]));
        $this->assertInstanceOf(Refusal::class, $refused, 'Released credit is the payer\'s to spend, and is not refunded as the payment\'s.');
    }

    public function test_one_with_nothing_awaiting_is_answered_as_it_stands_and_writes_nothing(): void
    {
        $paid = $this->paid([500]);
        [, $as] = $this->releaser();
        $releases = $this->stored(CreditRelease::class)->count();

        $this->callOperationFromRead('POST', $this->releasePath($paid['payment']), ['reason' => 'Nothing to release.'], [...$as, ...$this->key()])->assertStatus(200)->assertJsonPath('awaitingDecision', false);

        $this->assertSame($releases, $this->stored(CreditRelease::class)->count());
    }

    public function test_a_member_an_unknown_payment_an_undeclared_field_a_blank_reason_and_a_missing_key_are_refused(): void
    {
        $awaiting = $this->awaiting();
        [, $own] = $this->signedIn(person: $awaiting['payer']);
        [, $as] = $this->releaser();
        $body = ['reason' => 'Keep it.'];

        $this->callOperationFromRead('POST', $this->releasePath($awaiting['payment']), $body, [...$own, ...$this->key()])->assertStatus(403)->assertJsonPath('error.permission', 'money.payment.releaseCredit');
        $this->callOperationFromRead('POST', '/api/v1/payments/'.$this->unknownId()->value.'/releaseCredit', $body, [...$as, ...$this->key()])->assertStatus(404);
        $this->callOperationFromRead('POST', $this->releasePath($awaiting['payment']), [...$body, 'amount' => 5], [...$as, ...$this->key()])->assertStatus(400)->assertJsonPath('error.code', 'malformed');
        $this->callOperationFromRead('POST', $this->releasePath($awaiting['payment']), ['reason' => ''], [...$as, ...$this->key()])->assertStatus(400)->assertJsonPath('error.code', 'malformed');

        $this->assertSame(0, $this->stored(CreditRelease::class)->where('credit_id', $this->creditOf($awaiting['payment'])->id)->count());
    }

    public function test_a_payer_the_caller_may_not_be_given_is_refused_as_an_unknown_id_is(): void
    {
        foreach ([VisibilityClass::Name, VisibilityClass::Money] as $class) {
            $awaiting = $this->awaiting();
            [, $as] = $this->blindTo($class);

            $released = $this->callOperationFromRead('POST', $this->releasePath($awaiting['payment']), ['reason' => 'Keep it.'], [...$as, ...$this->key()]);
            $unknown = $this->callOperationFromRead('POST', '/api/v1/payments/'.$this->unknownId()->value.'/releaseCredit', ['reason' => 'Keep it.'], [...$as, ...$this->key()]);

            $released->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', $class->seenWith()->value);
            $this->assertSame($released->getContent(), $unknown->getContent(), $class->value);
            $this->assertSame(0, $this->stored(CreditRelease::class)->where('credit_id', $this->creditOf($awaiting['payment'])->id)->count());
        }
    }

    public function test_releasing_a_payments_credit_is_refused_without_its_tag_and_from_a_stale_one_and_taken_from_the_current_one(): void
    {
        [, $as] = $this->releaser();
        $this->reauthentications->given = true;

        $this->assertRefusedWithoutTag($this->releases(), $as);
        $this->assertStaleRefusedAndCurrentTaken($this->releases(), $as);
    }

    public function test_a_weak_tag_and_any_tag_are_refused_and_a_token_and_a_key_are_held_to_the_tag_as_a_person_is(): void
    {
        [, $as] = $this->releaser();
        $this->reauthentications->given = true;
        $holds = [Permission::MoneyCreditPayoutOrderCreate, Permission::MoneyCreditPayoutOrderConfirm, Permission::MoneyCreditPayoutOrderView, Permission::MoneyPaymentReleaseCredit, Permission::MoneyInvoiceView, Permission::MoneyPaymentView, Permission::MoneyChargeView, Permission::MoneyRefundOrderView, Permission::MoneyAccountView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView];
        [, $token] = $this->signedInWithPersonalToken($holds, KeyActorChecks::withFactor($this->app, $this->people));
        $key = KeysAlone::headers(KeysAlone::make($this->app, $this->people, $holds));

        $this->assertWeakAndAnyRefused($this->releases()['releasePaymentCredit'], $as);
        $this->assertGuardedFor($this->releases()['releasePaymentCredit'], $token, 'A personal token');
        $this->assertGuardedFor($this->releases()['releasePaymentCredit'], $key, 'An integration key');
    }

    /**
     * Releasing the credit a payment left awaiting a decision, its payment's tag guarding it: another admin
     * orders part of the payment refunded meanwhile.
     *
     * @return array<string, array{record: \Closure(): string, write: \Closure(string, array<string, string>): TestResponse<Response>, meanwhile: \Closure(string): void, stored: \Closure(string): mixed}>
     */
    private function releases(): array
    {
        return [
            'releasePaymentCredit' => [
                'record' => fn (): string => '/api/v1/payments/'.$this->awaiting()['payment']->public_id,
                'write' => fn (string $read, array $headers): TestResponse => $this->callOperation('POST', $read.'/releaseCredit', ['reason' => 'Kept for the next term.'], [...$headers, ...$this->key()]),
                'meanwhile' => function (string $read): void {
                    $this->ordered($this->stored(Payment::class)->where('public_id', basename($read))->firstOrFail(), 100);
                },
                'stored' => static fn (string $read): array => [DB::table('credit_releases')->count(), DB::table('credits')->count()],
            ],
        ];
    }

    /**
     * A payment a fake plugin took through a charge that succeeded, whose line's handler threw, so it is
     * kept whole as credit awaiting a decision: the company declined the refund ordered at once, so it waits
     * for the treasurer, and a refund of the charge ordered after that ends as the test says.
     *
     * @param  string  $refunds  How a refund of the charge ends at the company.
     * @return array{payment: Payment, plugin: InstalledPlugin, payer: Person, invoice: Invoice}
     */
    private function awaiting(string $refunds = 'succeeded'): array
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
        $this->company->refundsEnd[$charge->public_id] = $refunds;
        $this->assertSame(PaymentsChargeState::Succeeded, $this->stored(Charge::class)->whereKey($charge->id)->sole()->state);
        $payment = $this->stored(Payment::class)->where('reference', $charge->public_id)->sole();
        $this->assertTrue($this->creditOf($payment)->awaiting_decision);

        return ['payment' => $payment, 'plugin' => $plugin, 'payer' => $payer, 'invoice' => $invoice];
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

    /**
     * The treasurer's queue of payments with no member.
     */
    private function queue(): QueueDeclaration
    {
        $queue = $this->app->make(QueueDeclarations::class)->find(QueueKey::PaymentsWithNoMember);
        $this->assertNotNull($queue);

        return $queue;
    }

    /**
     * An admin who may release credit and be given every payer.
     *
     * @return array{0: Person, 1: array<string, string>}
     */
    private function releaser(): array
    {
        return $this->signedIn([Permission::MoneyCreditPayoutOrderCreate, Permission::MoneyCreditPayoutOrderConfirm, Permission::MoneyCreditPayoutOrderView, Permission::MoneyPaymentReleaseCredit, Permission::MoneyPaymentView, Permission::MoneyChargeView, Permission::MoneyRefundOrderView, Permission::MembersPersonView, Permission::MoneyAccountView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
    }

    /**
     * The path that releases a payment's credit.
     *
     * @param  Payment  $payment  The payment.
     */
    private function releasePath(Payment $payment): string
    {
        return '/api/v1/payments/'.$payment->public_id.'/releaseCredit';
    }

    /**
     * A caller who holds what a releaser holds but the permission that shows a class of the payer's details.
     *
     * @param  VisibilityClass  $class  The class the caller may not see.
     * @return array{0: Person, 1: array<string, string>}
     */
    private function blindTo(VisibilityClass $class): array
    {
        return $this->signedIn(array_values(array_filter([Permission::MoneyCreditPayoutOrderCreate, Permission::MoneyCreditPayoutOrderConfirm, Permission::MoneyCreditPayoutOrderView, Permission::MoneyPaymentReleaseCredit, Permission::MoneyPaymentView, Permission::MoneyChargeView, Permission::MoneyRefundOrderView, Permission::MembersPersonView, Permission::MoneyAccountView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView], static fn (Permission $held): bool => $held !== $class->seenWith())));
    }
}
