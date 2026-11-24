<?php

declare(strict_types=1);

namespace Tests\Feature\PaymentReports;

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Ledger\LedgerAdjustmentType;
use App\Enums\PaymentReports\PaymentReportsRefundState;
use App\Models\Ledger\Credit;
use App\Models\Ledger\InvoiceAdjustment;
use App\Models\Ledger\Refund;
use App\Models\PaymentReports\RefundOrder;
use App\Services\Ledger\LedgerReader;
use App\Support\ActedBy;
use App\Support\Refusal;

/**
 * A void of a line while a refund of it is under way (docs/design.md PAY-5, PAY-10): it is refused, so the
 * money never goes back twice, once to the card and once as credit; after the refund settles, a void of the
 * whole line gives back as credit only what the refund did not; and of two refunds confirmed for the same
 * money, the second is refused.
 */
final class VoidDuringRefundTest extends PaymentReportsTestCase
{
    public function test_a_void_while_a_refund_of_the_line_is_under_way_is_refused_and_after_it_settles_gives_back_only_what_was_not_refunded(): void
    {
        $paid = $this->paid([1800], refunds: 'pending');
        [$line] = $this->linesOf($paid['invoice']);
        $order = $this->confirmed($paid['payment'], 1200);
        $this->work();
        $this->assertSame(PaymentReportsRefundState::Pending, $this->fresh($order)->state);

        $refused = $this->ledger()->adjust($paid['invoice'], $line, LedgerAdjustmentType::Void, 1800, 'Class canceled.', ActedBy::system());
        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertSame(RefusalCode::RefundUnderWay, $refused->code);
        [, $as] = $this->signedIn([Permission::MoneyInvoiceAdjustmentCreate, Permission::MoneyInvoiceView, Permission::MembersPersonView, Permission::MoneyAccountView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $this->callOperationFromRead('POST', '/api/v1/invoices/'.$paid['invoice']->public_id.'/adjustments', ['type' => 'void', 'lineId' => $line->public_id, 'amount' => ['amount' => 1800, 'currency' => self::CURRENCY], 'reason' => 'Class canceled.'], [...$as, ...$this->key()])
            ->assertStatus(409)->assertJsonPath('error.code', 'refundUnderWay');
        $this->assertSame(0, $this->stored(InvoiceAdjustment::class)->where('invoice_line_id', $line->id)->count());
        $this->assertSame(0, $this->stored(Credit::class)->where('given_back_of_line_id', $line->id)->count());

        $this->company->settleRefund($order->public_id, new \DateTimeImmutable);
        $this->settleRefunds();
        $this->work();
        $this->assertSame(PaymentReportsRefundState::Succeeded, $this->fresh($order)->state);
        $this->assertSame(1, $this->stored(Refund::class)->where('reference', $order->public_id)->count(), 'Succeeded, with its ledger row.');

        $this->assertInstanceOf(InvoiceAdjustment::class, $this->ledger()->adjust($paid['invoice'], $line, LedgerAdjustmentType::Void, 1800, 'Class canceled.', ActedBy::system()));
        $this->assertSame(600, (int) $this->stored(Credit::class)->where('given_back_of_line_id', $line->id)->sum('amount'), 'Only what the refund did not give back comes back as credit.');
        $this->assertSame(600, $this->app->make(LedgerReader::class)->balance($paid['payer'])->inCredit->amount);
    }

    public function test_a_void_of_another_line_and_an_amount_waived_are_not_held_by_a_refund_under_way(): void
    {
        $paid = $this->paid([1000, 800], refunds: 'pending');
        [$first, $second] = $this->linesOf($paid['invoice']);
        [$admin] = $this->admin();
        $order = $this->orders()->order($paid['payment'], $this->ledgerRows->money(1000), [['lineId' => $first->public_id, 'amount' => 1000]], 'Back.', ActedBy::person($admin));
        $this->assertInstanceOf(RefundOrder::class, $order);
        $this->assertNotInstanceOf(Refusal::class, $this->orders()->confirm($order, ActedBy::person($admin)));
        $this->work();

        $this->assertInstanceOf(InvoiceAdjustment::class, $this->ledger()->adjust($paid['invoice'], $second, LedgerAdjustmentType::Void, 800, 'Not given.', ActedBy::system()));
    }

    public function test_of_two_refunds_confirmed_for_the_same_money_the_second_is_refused(): void
    {
        $paid = $this->paid([1800], refunds: 'pending');
        [$admin] = $this->admin();
        $first = $this->ordered($paid['payment'], 1800, $admin);
        $second = $this->ordered($paid['payment'], 1800, $admin);

        $this->assertNotInstanceOf(Refusal::class, $this->orders()->confirm($first, ActedBy::person($admin)));
        $refused = $this->orders()->confirm($second, ActedBy::person($admin));

        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertSame(RefusalCode::RefundTooLarge, $refused->code);
    }
}
