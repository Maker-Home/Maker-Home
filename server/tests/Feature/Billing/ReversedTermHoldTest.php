<?php

declare(strict_types=1);

namespace Tests\Feature\Billing;

use App\Enums\Billing\BillingRunOutcome;
use App\Enums\Catalogue\Permission;
use App\Enums\Ledger\LedgerAdjustmentType;
use App\Enums\PaymentReports\PaymentReportsRefundState;
use App\Enums\Payments\PaymentsChargeState;
use App\Models\Billing\RenewalResumption;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\InvoiceAdjustment;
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

/**
 * A term given back is not billed again by itself (docs/design.md PAY-6, PAY-10, R567): a renewal paid and
 * then refunded whole with the paid-through day moved back, and an unpaid renewal voided whole, each hold
 * the membership's renewal, with its reason written to the billing run, until an admin resumes it. After
 * the resumption the next run invoices the term once. Resuming is for an admin who may run billing and
 * has just confirmed it is them, and a membership not held is answered as it stands.
 *
 * Its tests that take seconds are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
final class ReversedTermHoldTest extends BillingTestCase
{
    #[Group('slow')]
    public function test_a_renewal_refunded_whole_with_the_day_moved_back_is_not_charged_again_until_an_admin_resumes_it(): void
    {
        [$payer, $membership, $due] = $this->renewed();
        $renewal = $this->renewals($payer)[0];
        $payment = $this->stored(Payment::class)->where('reference', $this->stored(Charge::class)->where('person_id', $payer->id)->orderByDesc('id')->firstOrFail()->public_id)->sole();
        [$admin] = $this->signedIn([Permission::MoneyPaymentRefund, Permission::MoneyPaymentEdit, Permission::MoneyPaymentRecordOutsideRefund, Permission::MoneyRefundOrderConfirm, Permission::MoneyRefundOrderSettle]);
        $orders = $this->app->make(RefundOrders::class);
        $order = $orders->order($payment, new Money(2500, self::CURRENCY), null, 'Charged by mistake.', ActedBy::person($admin), true);
        $this->assertInstanceOf(RefundOrder::class, $order);
        $this->assertInstanceOf(RefundOrder::class, $orders->confirm($order, ActedBy::person($admin)));
        $this->work();
        $this->assertSame(PaymentReportsRefundState::Succeeded, $this->stored(RefundOrder::class)->whereKey($order->id)->sole()->state);

        $this->runHour();
        $this->onDay(MembershipTermDays::after($due, 1));
        $this->runHour();

        $this->assertSame([$renewal->id], array_map(static fn (Invoice $invoice): int => $invoice->id, $this->renewals($payer)), 'The term given back is not invoiced again.');
        $this->assertSame(1, $this->stored(Charge::class)->where('person_id', $payer->id)->count(), 'The renewal\'s charge, and no second.');
        $row = DB::table('billing_run_rows')->where('payer_person_id', $payer->id)->where('on_day', MembershipTermDays::after($due, 1))->first(['outcome', 'words']);
        $this->assertNotNull($row);
        $this->assertSame([BillingRunOutcome::LeftOut->value, 'Renewal is held: its last term was refunded.'], [$row->outcome, $row->words]);

        [, $as] = $this->signedIn([Permission::MoneyAccountChargeDue, Permission::MoneyMembershipRenewalDelete, Permission::MoneyMembershipRenewalEdit, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::MembersMembershipView, Permission::MembersFreeMonthGrantView]);
        $this->callOperation('GET', '/api/v1/memberships/'.$membership->public_id, headers: $as)->assertStatus(200)->assertJsonPath('renewalHoldReasons', ['termRefunded']);
        $this->callOperationFromRead('DELETE', '/api/v1/memberships/'.$membership->public_id.'/renewalHold', headers: $as)->assertStatus(200)->assertHeader('Cache-Control', 'no-store')
            ->assertJsonPath('id', $membership->public_id)->assertJsonPath('renewalHoldReasons', []);
        $this->callOperationFromRead('DELETE', '/api/v1/memberships/'.$membership->public_id.'/renewalHold', headers: $as)->assertStatus(200)->assertJsonPath('renewalHoldReasons', []);
        $this->assertSame(1, $this->stored(RenewalResumption::class)->where('membership_id', $membership->id)->count(), 'One not held is answered as it stands.');

        $this->onDay(MembershipTermDays::after($due, 2));
        $this->runHour();
        $this->assertCount(2, $this->renewals($payer), 'After the resumption the next run invoices the term once.');
        $this->runHour();
        $this->assertCount(2, $this->renewals($payer));
    }

    public function test_an_unpaid_renewal_voided_whole_is_left_out_the_next_day(): void
    {
        $today = $this->billingToday();
        $payer = $this->payer('neverWorks');
        $billingDay = new BillingDay($today);
        $membership = $this->paidMembership($payer, $this->planOf(), $today, MembershipTermDays::lastOf($billingDay, $today));
        $due = $billingDay->monthsAfter($today, 1);
        $this->onDay($due);
        $this->runHour();
        $renewal = $this->renewals($payer)[0];
        $this->assertSame(PaymentsChargeState::Failed, $this->stored(Charge::class)->where('person_id', $payer->id)->orderByDesc('id')->firstOrFail()->state);
        $line = $this->linesOf($renewal)[0];
        $this->assertInstanceOf(InvoiceAdjustment::class, $this->ledger()->adjust($renewal, $line, LedgerAdjustmentType::Void, 2500, 'Raised by mistake.', ActedBy::system()));

        $this->onDay(MembershipTermDays::after($due, 1));
        $this->runHour();

        $this->assertCount(1, $this->renewals($payer), 'The voided term is not invoiced again.');
        $this->assertSame('Renewal is held: its last term was voided.', DB::table('billing_run_rows')->where('payer_person_id', $payer->id)->where('on_day', MembershipTermDays::after($due, 1))->value('words'));
        $this->assertSame(0, $this->stored(RenewalResumption::class)->where('membership_id', $membership->id)->count());
    }

    public function test_resuming_needs_the_permission_a_recent_reauthentication_and_a_membership_the_caller_may_be_given(): void
    {
        [$payer, $membership] = $this->renewed();
        [, $as] = $this->signedIn([Permission::MoneyAccountChargeDue, Permission::MoneyMembershipRenewalDelete, Permission::MoneyMembershipRenewalEdit, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::MembersMembershipView, Permission::MembersFreeMonthGrantView]);
        [, $member] = $this->signedIn(person: $payer);
        $path = '/api/v1/memberships/'.$membership->public_id.'/renewalHold';

        $this->callOperationFromRead('DELETE', $path, headers: $member)->assertStatus(403);
        $this->callOperation('GET', '/api/v1/memberships/'.$membership->public_id, headers: $member)->assertStatus(200)->assertJsonPath('id', $membership->public_id)->assertJsonMissingPath('renewalHoldReasons');
        $this->callOperationFromRead('DELETE', '/api/v1/memberships/'.$this->unknownId()->value.'/renewalHold', headers: $as)->assertStatus(404);
        $this->callOperationFromRead('DELETE', $path, ['reason' => 'Why not.'], $as)->assertStatus(400)->assertJsonPath('error.code', 'malformed');
        $this->reauthentications->given = false;
        $this->callOperationFromRead('DELETE', $path, headers: $as)->assertStatus(403)->assertJsonPath('error.code', 'reauthenticationNeeded');
        $this->reauthentications->given = true;
        $this->callOperationFromRead('DELETE', $path, headers: $as)->assertStatus(200)->assertJsonPath('renewalHoldReasons', []);
        $this->assertContains(['recent', 'resumeRenewal'], array_map(static fn (array $asked): array => [$asked[0]->value, $asked[1]], $this->reauthentications->asked));
        $this->assertSame(0, $this->stored(RenewalResumption::class)->where('membership_id', $membership->id)->count(), 'A membership not held writes nothing.');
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
}
