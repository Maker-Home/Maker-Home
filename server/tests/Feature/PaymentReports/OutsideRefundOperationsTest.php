<?php

declare(strict_types=1);

namespace Tests\Feature\PaymentReports;

use App\Contracts\Capabilities\PaymentReport;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Integrations\PaymentDisputeState;
use App\Enums\Integrations\PaymentReportType;
use App\Models\Ledger\InvoiceLine;
use App\Models\Ledger\Payment;
use App\Models\Ledger\Refund;
use App\Models\Ledger\RefundCredit;
use App\Models\Ledger\RefundLine;
use App\Models\PaymentReports\Dispute;
use App\Models\People\Person;
use App\Services\Ledger\LedgerReader;
use App\Support\Memberships\Money;

/**
 * recordOutsideRefund (docs/design.md PAY-10, PAY-11, PAY-12): an admin records by hand money that went back
 * outside the system and that no report brought, once for one key, naming the dispute it answers where there
 * is one. What the payment left as credit is given back first, then what it paid of its lines, so a payment
 * recorded by mistake is undone with no credit left to spend. Where it names lines, it comes off those lines
 * alone, each a line of the payment and no more than is left of it, as an ordered refund checks them.
 * Payments, so each check has its test.
 */
final class OutsideRefundOperationsTest extends PaymentReportsTestCase
{
    public function test_a_payment_recorded_twice_by_mistake_is_given_back_its_credit_first_and_leaves_none(): void
    {
        [, $as] = $this->refunder();
        $invoice = $this->ledgerRows->invoice(amounts: [1000]);
        $payer = $this->stored(Person::class)->whereKey($invoice->payer_person_id)->sole();
        $cash = ['method' => 'cash', 'amount' => ['amount' => 600, 'currency' => self::CURRENCY], 'receivedOn' => $this->ledgerRows->day(0)];
        [, $recorder] = $this->signedIn([Permission::MoneyPaymentCreate, Permission::MoneyPaymentView, Permission::MoneyChargeView, Permission::MoneyRefundOrderView, Permission::MembersPersonView, Permission::MoneyAccountView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $this->callOperationFromRead('POST', '/api/v1/invoices/'.$invoice->public_id.'/payments', $cash, [...$recorder, ...$this->key()])->assertStatus(201);
        $second = (string) $this->callOperationFromRead('POST', '/api/v1/invoices/'.$invoice->public_id.'/payments', $cash, [...$recorder, ...$this->key()])->assertStatus(201)->json('id');
        $this->assertSame(200, $this->app->make(LedgerReader::class)->balance($payer)->inCredit->amount);
        $headers = [...$as, ...$this->key()];
        $body = ['amount' => ['amount' => 600, 'currency' => self::CURRENCY], 'givenBackOn' => $this->ledgerRows->day(0), 'reason' => 'The same cash was recorded twice.'];

        $made = $this->callOperationFromRead('POST', $this->path($second), $body, $headers)->assertStatus(201)->assertHeader('Cache-Control', 'no-store')
            ->assertJsonPath('amount.amount', 600)->assertJsonPath('givenBackOn', $this->ledgerRows->day(0))->assertJsonPath('disputeId', null)->assertJsonPath('unappliedAmount.amount', 0);
        $this->callOperationFromRead('POST', $this->path($second), $body, $headers)->assertStatus(201)->assertJsonPath('id', $made->json('id'));

        $refund = $this->stored(Refund::class)->where('public_id', $made->json('id'))->sole();
        $this->assertSame(1, $this->stored(Refund::class)->where('payment_id', $refund->payment_id)->count(), 'A repeat records no second refund.');
        $this->assertSame([200, 400], [(int) $this->stored(RefundCredit::class)->where('refund_id', $refund->id)->sum('amount'), (int) $this->stored(RefundLine::class)->where('refund_id', $refund->id)->sum('amount')]);
        $this->assertSame(0, $this->app->make(LedgerReader::class)->balance($payer)->inCredit->amount, 'No credit is left to spend.');
        $this->callOperationFromRead('POST', $this->path($second), [...$body, 'amount' => ['amount' => 1, 'currency' => self::CURRENCY]], [...$as, ...$this->key()])->assertJsonPath('error.code', 'refundTooLarge');
    }

    public function test_a_refund_naming_its_lines_comes_off_those_lines_alone_and_no_more_than_is_left_of_each(): void
    {
        $paid = $this->paid([1000, 800]);
        $other = $this->paid([500]);
        [$first, $second] = $this->linesOf($paid['invoice']);
        [$elsewhere] = $this->linesOf($other['invoice']);
        $this->confirmed($paid['payment'], 300);
        [, $as] = $this->refunder();
        $path = $this->path($paid['payment']->public_id);
        $body = fn (InvoiceLine $line, int $amount): array => ['amount' => ['amount' => $amount, 'currency' => self::CURRENCY], 'givenBackOn' => $this->ledgerRows->day(0), 'reason' => 'Given back in cash.', 'lines' => [['lineId' => $line->public_id, 'amount' => $amount]]];

        $this->callOperationFromRead('POST', $path, $body($first, 800), [...$as, ...$this->key()])->assertStatus(422)->assertJsonPath('error.code', 'refundTooLarge')->assertJsonStructure(['error' => ['fields' => ['lines.0.amount']]]);
        $this->callOperationFromRead('POST', $path, $body($elsewhere, 500), [...$as, ...$this->key()])->assertJsonPath('error.code', 'unknownReference')->assertJsonStructure(['error' => ['fields' => ['lines.0.lineId']]]);
        $this->callOperationFromRead('POST', $path, [...$body($second, 800), 'amount' => ['amount' => 900, 'currency' => self::CURRENCY]], [...$as, ...$this->key()])->assertStatus(400);
        $this->assertSame(0, $this->stored(Refund::class)->where('payment_id', $paid['payment']->id)->count(), 'Nothing refused is recorded.');

        $made = $this->callOperationFromRead('POST', $path, $body($second, 800), [...$as, ...$this->key()])->assertStatus(201)->assertJsonPath('unappliedAmount.amount', 0);
        $refund = $this->stored(Refund::class)->where('public_id', $made->json('id'))->sole();
        $this->assertSame([$second->id => 800], $this->stored(RefundLine::class)->where('refund_id', $refund->id)->pluck('amount', 'invoice_line_id')->map(static fn (mixed $amount): int => (int) $amount)->all(), 'It comes off the line named alone.');
        $this->assertSame(0, (int) $this->stored(RefundCredit::class)->where('refund_id', $refund->id)->sum('amount'));
        $this->assertSame([$first->id => 700, $second->id => 0], $this->orders()->leftOf($this->stored(Payment::class)->whereKey($paid['payment']->id)->sole()), 'The first line keeps what the order does not hold.');
        $this->callOperationFromRead('POST', $path, $body($first, 700), [...$as, ...$this->key()])->assertStatus(201);
    }

    public function test_a_refund_names_the_dispute_of_its_own_payment_and_no_other(): void
    {
        $paid = $this->paid([1800]);
        $other = $this->paid([900]);
        $this->report($paid['plugin'], new PaymentReport(PaymentReportType::Dispute, 'fake-dp-'.$paid['charge']->public_id, new \DateTimeImmutable('-1 hour'), chargeCompanyReference: $paid['charge']->company_reference, amount: new Money(1800, self::CURRENCY), disputeStatus: PaymentDisputeState::Opened));
        $dispute = $this->stored(Dispute::class)->where('charge_id', $paid['charge']->id)->sole();
        [, $as] = $this->refunder();
        $body = ['amount' => ['amount' => 1800, 'currency' => self::CURRENCY], 'givenBackOn' => $this->ledgerRows->day(-1), 'reason' => 'The chargeback was taken at the bank.', 'disputeId' => $dispute->public_id];

        $this->callOperationFromRead('POST', $this->path($other['payment']->public_id), [...$body, 'amount' => ['amount' => 900, 'currency' => self::CURRENCY]], [...$as, ...$this->key()])->assertJsonPath('error.code', 'unknownReference');
        $this->assertSame(0, $this->stored(Refund::class)->where('payment_id', $other['payment']->id)->count());
        $this->callOperationFromRead('POST', $this->path($paid['payment']->public_id), $body, [...$as, ...$this->key()])->assertStatus(201)->assertJsonPath('disputeId', $dispute->public_id);

        $this->assertSame($dispute->id, $this->stored(Refund::class)->where('payment_id', $paid['payment']->id)->sole()->dispute_id);
    }

    public function test_a_member_an_unknown_payment_another_currency_a_day_ahead_an_undeclared_field_and_a_missing_key_are_refused(): void
    {
        $paid = $this->paid([1800]);
        [, $own] = $this->signedIn(person: $paid['payer']);
        [, $as] = $this->refunder();
        $body = ['amount' => ['amount' => 100, 'currency' => self::CURRENCY], 'givenBackOn' => $this->ledgerRows->day(0), 'reason' => 'Back.'];
        $path = $this->path($paid['payment']->public_id);

        $this->callOperationFromRead('POST', $path, $body, [...$own, ...$this->key()])->assertStatus(403)->assertJsonPath('error.permission', 'money.refund.create');
        $this->callOperationFromRead('POST', $this->path($this->unknownId()->value), $body, [...$as, ...$this->key()])->assertStatus(404);
        $this->callOperationFromRead('POST', $path, [...$body, 'amount' => ['amount' => 100, 'currency' => 'EUR']], [...$as, ...$this->key()])->assertJsonPath('error.code', 'currencyRefused');
        $this->callOperationFromRead('POST', $path, [...$body, 'givenBackOn' => $this->ledgerRows->day(1)], [...$as, ...$this->key()])->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['givenBackOn']]]);
        $this->callOperationFromRead('POST', $path, [...$body, 'lines' => []], [...$as, ...$this->key()])->assertStatus(400)->assertJsonPath('error.code', 'malformed');
        $this->freshKeyForEachWrite = false;
        $this->callOperationFromRead('POST', $path, $body, $as)->assertStatus(400)->assertJsonPath('error.code', 'idempotencyKeyNeeded');

        $this->assertSame(0, $this->stored(Refund::class)->where('payment_id', $paid['payment']->id)->count());
    }

    public function test_a_payer_whose_money_the_caller_may_not_see_is_refused_as_an_unknown_id_is(): void
    {
        // The answer is the payer's money and names nobody, so it is the money the caller must see.
        foreach ([VisibilityClass::Money] as $class) {
            $paid = $this->paid([1800]);
            [, $as] = $this->blindTo($class);
            $body = ['amount' => ['amount' => 100, 'currency' => self::CURRENCY], 'givenBackOn' => $this->ledgerRows->day(0), 'reason' => 'Back.'];

            $made = $this->callOperationFromRead('POST', $this->path($paid['payment']->public_id), $body, [...$as, ...$this->key()]);
            $unknown = $this->callOperationFromRead('POST', $this->path($this->unknownId()->value), $body, [...$as, ...$this->key()]);

            $made->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', $class->seenWith()->value);
            $this->assertSame($made->getContent(), $unknown->getContent(), $class->value);
            $this->assertSame(0, $this->stored(Refund::class)->where('payment_id', $paid['payment']->id)->count());
        }
    }

    /**
     * An admin who may refund a payment and be given every payer.
     *
     * @return array{0: Person, 1: array<string, string>}
     */
    private function refunder(): array
    {
        return $this->signedIn([Permission::MoneyRefundOrderCreate, Permission::MoneyPaymentEdit, Permission::MoneyRefundCreate, Permission::MoneyRefundOrderConfirm, Permission::MoneyRefundOrderSettle, Permission::MoneyPaymentView, Permission::MoneyChargeView, Permission::MoneyRefundOrderView, Permission::MembersPersonView, Permission::MoneyAccountView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
    }

    /**
     * The path that records a refund made outside of a payment.
     *
     * @param  string  $paymentId  The payment's id.
     */
    private function path(string $paymentId): string
    {
        return '/api/v1/payments/'.$paymentId.'/refunds';
    }

    /**
     * A caller who holds what a refunder holds but the permission that shows a class of the payer's details.
     *
     * @param  VisibilityClass  $class  The class the caller may not see.
     * @return array{0: Person, 1: array<string, string>}
     */
    private function blindTo(VisibilityClass $class): array
    {
        return $this->signedIn(array_values(array_filter([Permission::MoneyRefundOrderCreate, Permission::MoneyPaymentEdit, Permission::MoneyRefundCreate, Permission::MoneyRefundOrderConfirm, Permission::MoneyRefundOrderSettle, Permission::MoneyPaymentView, Permission::MoneyChargeView, Permission::MoneyRefundOrderView, Permission::MembersPersonView, Permission::MoneyAccountView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView], static fn (Permission $held): bool => $held !== $class->seenWith())));
    }
}
