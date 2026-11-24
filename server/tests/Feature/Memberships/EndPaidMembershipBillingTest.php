<?php

declare(strict_types=1);

namespace Tests\Feature\Memberships;

use App\Enums\Catalogue\Permission;
use App\Enums\PaymentReports\PaymentReportsRefundState;
use App\Enums\Payments\PaymentsChargeState;
use App\Models\Ledger\Payment;
use App\Models\Memberships\Membership;
use App\Models\PaymentReports\RefundOrder;
use App\Models\Payments\Charge;
use App\Models\People\Person;
use App\Services\PaymentReports\RefundOrders;
use App\Support\ActedBy;
use App\Support\Billing\BillingDay;
use App\Support\Memberships\Money;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Feature\Billing\BillingTestCase;
use Tests\Feature\Billing\MembershipTermDays;

/**
 * A paid membership an admin ends, as the billing schedule meets it (docs/design.md MEM-9, MEM-11,
 * PAY-10, R197): ending moves no money and writes nothing on the ledger, nothing renews after the end,
 * and a hold on renewal for a term refunded whole ends with the membership, so it is not left waiting
 * for an admin to resume it.
 *
 * Its tests that take seconds are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
final class EndPaidMembershipBillingTest extends BillingTestCase
{
    /** The tables of the ledger, which ending a membership never writes. */
    private const array LEDGER_TABLES = ['invoices', 'invoice_lines', 'invoice_adjustments', 'invoice_line_taxes', 'invoice_line_price_changes', 'payments', 'payment_allocations', 'credits', 'refunds', 'refund_lines'];

    /** What an admin who ends memberships and reads why a renewal is held holds. */
    private const array ADMIN = [Permission::MembersFreeMonthGrantCreate, Permission::MembersFreeMonthGrantDelete, Permission::MembersMembershipCreate, Permission::MembersMembershipEnd, Permission::MembersMembershipView, Permission::MembersFreeMonthGrantView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::MoneyAccountChargeDue, Permission::MoneyMembershipRenewalDelete, Permission::MoneyMembershipRenewalEdit];

    #[Group('slow')]
    public function test_a_term_refunded_whole_then_the_membership_ended_writes_no_ledger_row_and_nothing_is_raised_that_hour_or_the_next_day(): void
    {
        [$payer, $membership, $due] = $this->renewed();
        $payment = $this->stored(Payment::class)->where('reference', $this->stored(Charge::class)->where('person_id', $payer->id)->orderByDesc('id')->firstOrFail()->public_id)->sole();
        [$refunder] = $this->signedIn([Permission::MoneyPaymentRefund, Permission::MoneyPaymentEdit, Permission::MoneyPaymentRecordOutsideRefund, Permission::MoneyRefundOrderConfirm, Permission::MoneyRefundOrderSettle]);
        $orders = $this->app->make(RefundOrders::class);
        $order = $orders->order($payment, new Money(2500, self::CURRENCY), null, 'Charged by mistake.', ActedBy::person($refunder), true);
        $this->assertInstanceOf(RefundOrder::class, $order);
        $this->assertInstanceOf(RefundOrder::class, $orders->confirm($order, ActedBy::person($refunder)));
        $this->work();
        $this->assertSame(PaymentReportsRefundState::Succeeded, $this->stored(RefundOrder::class)->whereKey($order->id)->sole()->state);
        [, $as] = $this->signedIn(self::ADMIN);
        $this->callOperation('GET', '/api/v1/memberships/'.$membership->public_id, headers: $as)->assertStatus(200)->assertJsonPath('renewalHoldReasons', ['termRefunded']);
        $ledger = $this->ledgerRows();
        $charges = $this->stored(Charge::class)->where('person_id', $payer->id)->count();

        $this->callOperationFromRead('POST', '/api/v1/memberships/'.$membership->public_id.'/end', ['reason' => 'Not coming back.'], $as)->assertStatus(200)
            ->assertJsonPath('standing', 'ended')->assertJsonPath('endReason', 'Not coming back.')->assertJsonPath('renewalHoldReasons', []);
        $this->assertSame($ledger, $this->ledgerRows(), 'Ending writes no row on the ledger.');

        $this->runHour();
        $this->onDay(MembershipTermDays::after($due, 1));
        $this->runHour();

        $this->assertSame($ledger, $this->ledgerRows(), 'The schedule raises nothing that hour or the next day.');
        $this->assertSame($charges, $this->stored(Charge::class)->where('person_id', $payer->id)->count());
    }

    public function test_a_paid_membership_ended_at_once_is_not_renewed_on_its_due_day(): void
    {
        $today = $this->billingToday();
        $payer = $this->payer();
        $billingDay = new BillingDay($today);
        $membership = $this->paidMembership($payer, $this->planOf(), $today, MembershipTermDays::lastOf($billingDay, $today));
        [, $as] = $this->signedIn(self::ADMIN);
        $this->callOperationFromRead('POST', '/api/v1/memberships/'.$membership->public_id.'/end', ['reason' => 'Ended for cause.'], $as)->assertStatus(200)->assertJsonPath('standing', 'ended');

        $this->onDay($billingDay->monthsAfter($today, 1));
        $this->runHour();

        $this->assertSame([], $this->renewals($payer), 'Nothing renews after the end.');
        $this->assertSame(0, $this->stored(Charge::class)->where('person_id', $payer->id)->count());
    }

    /**
     * A member whose first term was paid and whose renewal was charged and paid on its due day, the clock
     * left on that day.
     *
     * @return array{0: Person, 1: Membership, 2: string} The payer, the membership and the due day.
     */
    private function renewed(): array
    {
        $today = $this->billingToday();
        $payer = $this->payer();
        $billingDay = new BillingDay($today);
        $membership = $this->paidMembership($payer, $this->planOf(), $today, MembershipTermDays::lastOf($billingDay, $today));
        $due = $billingDay->monthsAfter($today, 1);
        $this->onDay($due);
        $this->runHour();
        $this->assertCount(1, $this->renewals($payer));
        $this->assertSame(PaymentsChargeState::Succeeded, $this->stored(Charge::class)->where('person_id', $payer->id)->orderByDesc('id')->firstOrFail()->state);

        return [$payer, $membership, $due];
    }

    /**
     * How many rows each table of the ledger holds.
     *
     * @return array<string, int>
     */
    private function ledgerRows(): array
    {
        $rows = [];
        foreach (self::LEDGER_TABLES as $table) {
            $rows[$table] = DB::table($table)->count();
        }

        return $rows;
    }
}
