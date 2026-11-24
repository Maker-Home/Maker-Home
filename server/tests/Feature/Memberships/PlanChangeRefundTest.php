<?php

declare(strict_types=1);

namespace Tests\Feature\Memberships;

use App\Contracts\Capabilities\PaymentReport;
use App\Contracts\Capabilities\PaymentReports;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\PaymentAbility;
use App\Enums\Integrations\PaymentDisputeState;
use App\Enums\Integrations\PaymentReportType;
use App\Enums\Integrations\PluginState;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Ledger\LedgerOutsideMethod;
use App\Enums\PaymentReports\PaymentReportsRefundState;
use App\Enums\Payments\PaymentsChargeOrigin;
use App\Models\Integrations\PluginRecord;
use App\Models\Ledger\Credit;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\InvoiceLine;
use App\Models\Ledger\Payment;
use App\Models\Ledger\PaymentAllocation;
use App\Models\Ledger\Refund;
use App\Models\Ledger\RefundCredit;
use App\Models\Ledger\RefundLine;
use App\Models\Memberships\Membership;
use App\Models\Memberships\MembershipPlanChange;
use App\Models\Memberships\Plan;
use App\Models\PaymentReports\RefundOrder;
use App\Models\PaymentReports\RefundOrderLine;
use App\Models\Payments\Charge;
use App\Models\People\Person;
use App\Services\Ledger\LedgerReader;
use App\Services\Ledger\PaidLineHandlers;
use App\Services\Memberships\MembershipDays;
use App\Services\Memberships\MembershipPlanChanges;
use App\Services\Memberships\MembershipPlans;
use App\Services\Memberships\PlanChangePaidLines;
use App\Services\PaymentReports\RefundOrders;
use App\Services\PaymentReports\RefundWorker;
use App\Support\ActedBy;
use App\Support\Memberships\Money;
use App\Support\Payments\ChargeFollowUps;
use App\Support\Payments\PaymentsSettings;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Billing\BillingTestCase;
use Tests\Feature\Billing\MembershipTermDays;
use Tests\Support\FakeActorContext;
use Tests\Support\IntegrationKeys\KeysAlone;
use Tests\Support\Memberships\ShownPlanChange;

/**
 * An admin's move down made now refunds the difference to the payment method that paid the present term
 * (docs/design.md D306, PAY-41, PAY-10, PAY-16, R180, R645): the change orders and confirms one refund of the
 * term's payment that names the credit the change left, and the credit is held while the refund is under
 * way, so a renewal does not spend it, a payout does not take it and the balance does not count it. Once the
 * money has gone back the ledger records one refund against that credit, and nothing against the term's line,
 * so nothing is given back twice. A refund that fails leaves the plan changed and the difference as credit.
 * What cannot go back to a method stays as credit, and the preview says how much goes where, to the minor
 * unit. The refund asks its own permission and a recent reauthentication, on the admin's own membership as
 * well, and neither where nothing is refunded. No order of any refund gives back more than its payment
 * still holds, nor more of the term's line than it still stands at once the change gave back its unused days.
 * A key alone moves a plan down now with one refund the key orders and confirms, and is refused without the permission to refund.
 */
final class PlanChangeRefundTest extends BillingTestCase
{
    use TermsPaidThroughAPlugin;

    /** What an admin who moves a plan down now with a refund holds, with the classes that read the answer whole. */
    private const array ADMIN = [Permission::MembersMembershipCancel, Permission::MembersMembershipReactivate, Permission::MembersMembershipPlanChangeCreate, Permission::MembersMembershipPlanChangeDelete, Permission::MembersMembershipPlanChangePreview, Permission::MembersMembershipView, Permission::MembersFreeMonthGrantView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::MoneyPaymentRefund, Permission::MoneyPaymentEdit, Permission::MoneyPaymentRecordOutsideRefund, Permission::MoneyRefundOrderConfirm, Permission::MoneyRefundOrderSettle];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->app->make(PaidLineHandlers::class)->register(InvoiceLineType::PlanChangeCharge, fn (): PlanChangePaidLines => $this->app->make(PlanChangePaidLines::class));
        $this->app->make(ChargeFollowUps::class)->add(PaymentsChargeOrigin::MembershipChange, function (Charge $charge): void {
            $this->app->make(MembershipPlanChanges::class)->chargeEnded($charge);
        });
    }

    public function test_a_term_paid_through_a_plugin_is_refunded_to_it_with_the_change_and_the_credit_is_held_until_the_money_has_gone_back(): void
    {
        $term = $this->paidThroughPlugin();
        [$admin, $as] = $this->signedIn(self::ADMIN);
        $reader = $this->app->make(LedgerReader::class);
        $before = $reader->balance($term['payer'])->inCredit->amount;

        $preview = $this->preview($term, $as)->assertJsonPath('direction', 'down')->assertJsonPath('now.refundTo', 'paymentMethod');
        $difference = -(int) $preview->json('price.total.amount');
        $this->assertGreaterThan(0, $difference);
        $this->assertSame([$difference, $difference], [$preview->json('now.amount.amount'), $preview->json('now.refundAmount.amount')], 'All of it goes back to the card.');
        $made = $this->moveDownNow($term, $difference, $as)->assertStatus(202)->assertJsonPath('state', 'applied')->assertJsonPath('chargeId', null);

        $order = $this->stored(RefundOrder::class)->where('public_id', $made->json('refundOrderId'))->sole();
        $credit = $this->changeCredit($made);
        $this->assertSame([$term['payment']->id, $credit->id, $difference, $difference, PaymentReportsRefundState::Ordered, $admin->id], [$order->payment_id, $order->credit_id, $order->amount, $order->credit_amount, $order->state, $order->confirmed_by_person_id]);
        $this->assertSame($difference, $credit->amount, 'The preview equals the credit the change left, to the minor unit.');
        $this->assertSame(0, $this->stored(RefundOrderLine::class)->where('refund_order_id', $order->id)->count(), 'The order names the credit, and no line.');
        $this->assertSame($term['to']->id, $this->app->make(MembershipPlans::class)->now($term['membership'])->id, 'The plan changed in the same act.');
        $this->assertSame($order->id, $this->stored(MembershipPlanChange::class)->where('public_id', $made->json('id'))->sole()->refund_order_id);

        $this->assertSame($before, $reader->balance($term['payer'])->inCredit->amount, 'The credit held is not counted as the payer\'s.');
        $this->assertNotContains($credit->id, array_map(static fn (array $left): int => $left['credit']->id, $reader->creditsToSpend($term['payer'])));
        $payout = $this->ledger()->orderPayout($term['payer'], new Money(1, self::CURRENCY), LedgerOutsideMethod::Check, null, ActedBy::person($admin));
        $this->assertInstanceOf(Refusal::class, $payout);
        $this->assertSame(RefusalCode::NotEnoughCredit, $payout->code, 'The credit held is not paid out.');
        $renewalDay = MembershipTermDays::after($term['last'], 1);
        $this->onDay($renewalDay);
        $this->assertNotInstanceOf(Refusal::class, $this->bill($term['payer'], $renewalDay));
        [$renewal] = $this->renewals($term['payer']);
        $this->assertSame(0, $this->stored(PaymentAllocation::class)->where('credit_id', $credit->id)->count(), 'A renewal does not spend the credit held.');
        $this->assertSame(1500, $reader->view($renewal)->owed(), 'The renewal is owed whole.');

        $this->work();

        $this->assertSame(PaymentReportsRefundState::Succeeded, $this->fresh($order)->state);
        $refund = $this->stored(Refund::class)->where('reference', $order->public_id)->sole();
        $this->assertSame([$term['payment']->id, 0], [$refund->payment_id, $refund->unapplied_amount]);
        $this->assertSame([[$credit->id, $difference]], $this->stored(RefundCredit::class)->where('refund_id', $refund->id)->get()->map(static fn (RefundCredit $row): array => [$row->credit_id, $row->amount])->all(), 'One refund of the credit.');
        $this->assertSame(0, $this->stored(RefundLine::class)->where('refund_id', $refund->id)->count(), 'Nothing of the term\'s line is given back.');
        $figures = $reader->figures([$term['line']->id])[$term['line']->id];
        $this->assertSame([0, true], [$figures->refunded, $figures->paidInFull], 'The term\'s line is untouched and stays paid in full.');
        $this->assertNotContains($credit->id, array_map(static fn (array $left): int => $left['credit']->id, $reader->creditsToSpend($term['payer'], keepHeld: true)), 'No credit is left.');

        $worker = $this->app->make(RefundWorker::class);
        $worker->carryOut($order->public_id);
        $worker->carryOut($order->public_id);

        $this->assertSame(1, $this->stored(Refund::class)->where('payment_id', $term['payment']->id)->count(), 'Recorded once, though the worker ran again.');
        $this->assertSame([$order->public_id => 1], $this->company->givenBack, 'The company gave it back once.');
        $this->assertSame(2500 - $difference, $this->app->make(RefundOrders::class)->stillHolds($term['payment']));
    }

    public function test_a_refund_the_company_refuses_leaves_the_plan_changed_and_the_difference_as_credit_to_spend_or_pay_out(): void
    {
        $term = $this->paidThroughPlugin('neverWorks');
        [$admin, $as] = $this->signedIn(self::ADMIN);
        $reader = $this->app->make(LedgerReader::class);
        $before = $reader->balance($term['payer'])->inCredit->amount;
        $difference = (int) $this->preview($term, $as)->json('now.refundAmount.amount');

        $made = $this->moveDownNow($term, $difference, $as)->assertStatus(202);
        $this->work();

        $order = $this->stored(RefundOrder::class)->where('public_id', $made->json('refundOrderId'))->sole();
        $this->assertSame(PaymentReportsRefundState::Failed, $order->state);
        $this->assertSame(0, $this->stored(Refund::class)->where('payment_id', $term['payment']->id)->count());
        $this->assertSame($term['to']->id, $this->app->make(MembershipPlans::class)->now($term['membership'])->id, 'A refund that fails does not put the plan back.');
        $this->assertSame($difference, $reader->balance($term['payer'])->inCredit->amount - $before, 'The difference is credit.');
        $payout = $this->ledger()->orderPayout($term['payer'], new Money($difference, self::CURRENCY), LedgerOutsideMethod::Check, null, ActedBy::person($admin));
        $this->assertNotInstanceOf(Refusal::class, $payout, 'It can be paid out.');

        $renewalDay = MembershipTermDays::after($term['last'], 1);
        $this->onDay($renewalDay);
        $this->assertNotInstanceOf(Refusal::class, $this->bill($term['payer'], $renewalDay));
        $this->assertSame($difference, (int) $this->stored(PaymentAllocation::class)->where('credit_id', $this->changeCredit($made)->id)->sum('amount'), 'Or the next charge spends it.');
    }

    public function test_a_refund_with_no_answer_holds_the_credit_until_an_admin_settles_it_by_hand_either_way(): void
    {
        foreach (['givenBack', 'notGivenBack'] as $outcome) {
            $term = $this->paidThroughPlugin('pending');
            [, $as] = $this->signedIn(self::ADMIN);
            $reader = $this->app->make(LedgerReader::class);
            $before = $reader->balance($term['payer'])->inCredit->amount;
            $difference = (int) $this->preview($term, $as)->json('now.refundAmount.amount');
            $made = $this->moveDownNow($term, $difference, $as)->assertStatus(202);
            $this->work();
            $order = $this->stored(RefundOrder::class)->where('public_id', $made->json('refundOrderId'))->sole();
            $this->assertSame(PaymentReportsRefundState::Pending, $order->state);
            $this->assertSame($before, $reader->balance($term['payer'])->inCredit->amount, 'Held while there is no answer.');

            $this->travel(PaymentsSettings::DEFAULT_STUCK_AFTER_SECONDS + 1)->seconds();
            $given = $outcome === 'givenBack';
            DB::transaction(function () use ($order, $given): void {
                $settled = $this->app->make(RefundWorker::class)->settleByHand($order, $given ? 'fake-re-by-hand-'.$order->public_id : null, $given ? $this->app->make(MembershipDays::class)->today() : null);
                $this->assertInstanceOf(RefundOrder::class, $settled);
            });

            $credit = $this->changeCredit($made);
            if ($given) {
                $this->assertSame(PaymentReportsRefundState::Succeeded, $this->fresh($order)->state);
                $this->assertSame($difference, (int) $this->stored(RefundCredit::class)->where('credit_id', $credit->id)->sum('amount'), 'Given back: one refund of the credit.');
                $this->assertSame($before, $reader->balance($term['payer'])->inCredit->amount);
            } else {
                $this->assertSame(PaymentReportsRefundState::Failed, $this->fresh($order)->state);
                $this->assertSame(0, $this->stored(Refund::class)->where('payment_id', $term['payment']->id)->count());
                $this->assertSame($difference, $reader->balance($term['payer'])->inCredit->amount - $before, 'Not given back: the difference is credit.');
            }
            $this->travelBack();
        }
    }

    public function test_what_cannot_go_back_to_a_payment_method_stays_as_credit_and_the_preview_says_so_to_the_minor_unit(): void
    {
        $wholeOnly = $this->fakePlugin(['abilities' => array_map(static fn (PaymentAbility $ability): string => $ability->value, array_values(array_filter(PaymentAbility::cases(), static fn (PaymentAbility $ability): bool => $ability !== PaymentAbility::RefundsInPart)))]);
        $ways = [
            'cash' => fn (): array => $this->paidOutside(),
            'account credit' => fn (): array => $this->paidFromCredit(),
            'a disputed payment' => fn (): array => $this->disputed($this->paidThroughPlugin()),
            'a plugin that refunds only the whole' => fn (): array => $this->paidThroughPlugin(plugin: $wholeOnly),
            'a plugin switched off' => fn (): array => $this->switchedOff($this->paidThroughPlugin()),
        ];
        $reader = $this->app->make(LedgerReader::class);
        foreach ($ways as $way => $paid) {
            $term = $paid();
            [, $as] = $this->signedIn([Permission::MembersMembershipCancel, Permission::MembersMembershipReactivate, Permission::MembersMembershipPlanChangeCreate, Permission::MembersMembershipPlanChangeDelete, Permission::MembersMembershipPlanChangePreview, Permission::MembersMembershipView, Permission::MembersFreeMonthGrantView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
            $before = $reader->balance($term['payer'])->inCredit->amount;
            $preview = $this->preview($term, $as)->assertJsonPath('now.refundTo', 'credit')->assertJsonPath('now.refundAmount.amount', 0);
            $difference = (int) $preview->json('now.amount.amount');

            $made = $this->moveDownNow($term, 0, $as)->assertStatus(202)->assertJsonPath('refundOrderId', null);

            $this->assertSame(0, $this->stored(RefundOrder::class)->where('person_id', $term['payer']->id)->count(), "Nothing is ordered for {$way}.");
            $this->assertSame($difference, $reader->balance($term['payer'])->inCredit->amount - $before, "All of it stays as credit for {$way}.");
            $this->assertSame($difference, $this->changeCredit($made)->amount, "The preview equals the act for {$way}.");
        }
    }

    public function test_a_term_refunded_in_part_since_or_paid_in_part_from_credit_gives_back_no_more_than_the_payment_still_holds(): void
    {
        $reader = $this->app->make(LedgerReader::class);
        $refunded = $this->paidThroughPlugin(to: 1000);
        [$admin, $as] = $this->signedIn(self::ADMIN);
        $orders = $this->app->make(RefundOrders::class);
        $part = $orders->order($refunded['payment'], new Money(1000, self::CURRENCY), null, 'A part given back.', ActedBy::person($admin));
        $this->assertInstanceOf(RefundOrder::class, $part);
        $this->assertInstanceOf(RefundOrder::class, $orders->confirm($part, ActedBy::person($admin)));
        $this->work();
        $termDays = self::days($refunded['start'], $refunded['last']);
        $left = self::days($refunded['today'], $refunded['last']);
        $credit = intdiv(1500 * $left + $termDays - 1, $termDays);

        $preview = $this->preview($refunded, $as);
        $this->assertSame(-$credit, $preview->json('price.lines.0.total.amount'), 'The proration credits only what the line still stands at.');
        $difference = (int) $preview->json('now.amount.amount');
        $this->assertSame($difference, $preview->json('now.refundAmount.amount'));
        $made = $this->moveDownNow($refunded, $difference, $as)->assertStatus(202);
        $this->assertSame($difference, $this->stored(RefundOrder::class)->where('public_id', $made->json('refundOrderId'))->sole()->amount);

        $split = $this->paidThroughPlugin(fromCredit: 2000);
        [, $as] = $this->signedIn(self::ADMIN);
        $before = $reader->balance($split['payer'])->inCredit->amount;
        $preview = $this->preview($split, $as)->assertJsonPath('now.refundTo', 'paymentMethod')->assertJsonPath('now.refundAmount.amount', 500);
        $difference = (int) $preview->json('now.amount.amount');
        $this->assertGreaterThan(500, $difference);
        $made = $this->moveDownNow($split, 500, $as)->assertStatus(202);

        $order = $this->stored(RefundOrder::class)->where('public_id', $made->json('refundOrderId'))->sole();
        $this->assertSame([500, $split['payment']->id], [$order->amount, $order->payment_id], 'One payment, up to its share.');
        $this->assertSame($difference - 500, $reader->balance($split['payer'])->inCredit->amount - $before, 'The rest is credit.');
    }

    public function test_the_refund_asks_its_permission_and_a_recent_reauthentication_on_an_admin_s_own_membership_too_and_neither_where_nothing_is_refunded(): void
    {
        $term = $this->paidThroughPlugin();
        [$admin, $as] = $this->signedIn([Permission::MembersMembershipCancel, Permission::MembersMembershipReactivate, Permission::MembersMembershipPlanChangeCreate, Permission::MembersMembershipPlanChangeDelete, Permission::MembersMembershipPlanChangePreview, Permission::MembersMembershipView, Permission::MembersFreeMonthGrantView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $difference = (int) $this->preview($term, $as)->json('now.refundAmount.amount');

        $this->moveDownNow($term, $difference, $as)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'money.payment.refund');
        $this->assertSame(0, $this->stored(MembershipPlanChange::class)->where('membership_id', $term['membership']->id)->count());

        $own = $this->paidThroughPlugin();
        [, $asOwn] = $this->signedIn(self::ADMIN, person: $own['payer']);
        $ownDifference = (int) $this->preview($own, $asOwn)->json('now.refundAmount.amount');
        $this->reauthentications->given = false;
        $this->moveDownNow($own, $ownDifference, $asOwn)->assertStatus(403)->assertJsonPath('error.code', 'reauthenticationNeeded');
        $this->assertSame(0, $this->stored(MembershipPlanChange::class)->where('membership_id', $own['membership']->id)->count());
        $this->reauthentications->given = true;
        $this->moveDownNow($own, $ownDifference, $asOwn)->assertStatus(202)->assertJsonPath('state', 'applied');
        $this->assertContains(['recent', 'changeMembershipPlan'], array_map(static fn (array $asked): array => [$asked[0]->value, $asked[1]], $this->reauthentications->asked));

        $cash = $this->paidOutside();
        [, $asOwnCash] = $this->signedIn([Permission::MembersMembershipCancel, Permission::MembersMembershipReactivate, Permission::MembersMembershipPlanChangeCreate, Permission::MembersMembershipPlanChangeDelete, Permission::MembersMembershipPlanChangePreview, Permission::MembersMembershipView, Permission::MembersFreeMonthGrantView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView], person: $cash['payer']);
        $this->reauthentications->given = false;
        $this->reauthentications->asked = [];
        $this->moveDownNow($cash, 0, $asOwnCash)->assertStatus(202)->assertJsonPath('refundOrderId', null);
        $this->assertSame([], $this->reauthentications->asked, 'Nothing refunded: no permission to refund and no reauthentication asked of the admin\'s own membership.');
        $this->assertNotSame($admin->id, $cash['payer']->id);
    }

    public function test_a_key_alone_moves_a_plan_down_now_with_one_refund_under_the_key_and_is_refused_without_the_permission_to_refund(): void
    {
        $term = $this->paidThroughPlugin();
        [, $admin] = $this->signedIn(self::ADMIN);
        $difference = (int) $this->preview($term, $admin)->json('now.refundAmount.amount');
        $unable = KeysAlone::make($this->app, $this->people, [Permission::MembersMembershipCancel, Permission::MembersMembershipReactivate, Permission::MembersMembershipPlanChangeCreate, Permission::MembersMembershipPlanChangeDelete, Permission::MembersMembershipPlanChangePreview, Permission::MembersMembershipView, Permission::MembersFreeMonthGrantView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $made = KeysAlone::make($this->app, $this->people, self::ADMIN);
        $headers = KeysAlone::headers($made);

        $this->moveDownNow($term, $difference, KeysAlone::headers($unable))->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'money.payment.refund');
        $this->assertSame(0, $this->stored(MembershipPlanChange::class)->where('membership_id', $term['membership']->id)->count(), 'Nothing is changed.');
        $first = $this->moveDownNow($term, $difference, $headers)->assertStatus(202)->assertJsonPath('state', 'applied');
        $this->moveDownNow($term, $difference, $headers)->assertStatus(202)->assertJsonPath('id', $first->json('id'));

        $change = $this->stored(MembershipPlanChange::class)->where('membership_id', $term['membership']->id)->sole();
        $this->assertSame([null, $made->key->id], [$change->requested_by_person_id, $change->requested_by_integration_key_id]);
        $this->assertSame(1, $this->stored(RefundOrder::class)->where('payment_id', $term['payment']->id)->count(), 'One refund.');
        $order = $this->stored(RefundOrder::class)->where('public_id', $first->json('refundOrderId'))->sole();
        $this->assertSame([null, $made->key->id, null, $made->key->id, PaymentReportsRefundState::Ordered], [$order->ordered_by_person_id, $order->ordered_by_integration_key_id, $order->confirmed_by_person_id, $order->confirmed_by_integration_key_id, $order->state]);
        $entry = DB::table('audit_entries')->where('record_public_id', $order->public_id)->orderBy('sequence')->first();
        $this->assertNotNull($entry);
        $this->assertSame(['integrationKey', $made->key->public_id], [$entry->actor_type, $entry->actor_integration_key_id]);
    }

    public function test_a_stale_or_missing_refund_amount_is_malformed_and_a_change_now_waits_for_a_refund_of_the_term_under_way(): void
    {
        $term = $this->paidThroughPlugin();
        [$admin, $as] = $this->signedIn(self::ADMIN);
        $difference = (int) $this->preview($term, $as)->json('now.refundAmount.amount');
        $words = '$'.intdiv($difference, 100).'.'.str_pad((string) ($difference % 100), 2, '0', STR_PAD_LEFT);

        $this->moveDownNow($term, $difference - 1, $as)->assertStatus(400)->assertJsonPath('error.fields.refundAmount', "The refund is now {$words}. Review it again.");
        $this->moveDownNow($term, null, $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['refundAmount']]]);
        $this->callOperationFromRead('POST', $this->changes($term['membership']), $this->shown($term['membership'], ['planId' => $term['to']->public_id, 'takesEffect' => 'termEnd', 'effectiveOn' => MembershipTermDays::after($term['last'], 1), 'refundAmount' => ['amount' => 0, 'currency' => self::CURRENCY]]), $as)
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['refundAmount']]]);
        $this->assertSame(0, $this->stored(MembershipPlanChange::class)->where('membership_id', $term['membership']->id)->count());

        $orders = $this->app->make(RefundOrders::class);
        $underWay = $orders->order($term['payment'], new Money(100, self::CURRENCY), null, 'A part given back.', ActedBy::person($admin));
        $this->assertInstanceOf(RefundOrder::class, $underWay);
        $this->assertInstanceOf(RefundOrder::class, $orders->confirm($underWay, ActedBy::person($admin)));
        $counts = [DB::table('invoices')->count(), DB::table('refund_orders')->count()];

        $this->moveDownNow($term, $difference, $as)->assertStatus(409)->assertJsonPath('error.code', 'refundUnderWay');

        $this->assertSame(0, $this->stored(MembershipPlanChange::class)->where('membership_id', $term['membership']->id)->count(), 'Nothing is written.');
        $this->assertSame($counts, [DB::table('invoices')->count(), DB::table('refund_orders')->count()]);
    }

    public function test_an_ordinary_refund_after_the_change_is_held_to_what_the_term_s_line_still_stands_at(): void
    {
        $term = $this->paidThroughPlugin('pending');
        [$admin, $as] = $this->signedIn(self::ADMIN);
        $difference = (int) $this->preview($term, $as)->json('now.refundAmount.amount');
        $this->moveDownNow($term, $difference, $as)->assertStatus(202);
        $orders = $this->app->make(RefundOrders::class);
        $credited = $this->app->make(LedgerReader::class)->figures([$term['line']->id])[$term['line']->id]->credited;
        $this->assertGreaterThan($difference, $credited, 'The change\'s credit line gave back the unused days, of which the difference is the part not spent on the new plan.');

        $whole = $orders->order($term['payment'], new Money(2500, self::CURRENCY), null, 'The whole term.', ActedBy::person($admin));
        $this->assertInstanceOf(Refusal::class, $whole);
        $this->assertSame(RefusalCode::RefundTooLarge, $whole->code);
        $held = $orders->order($term['payment'], new Money(2500 - $difference, self::CURRENCY), null, 'What the payment still holds.', ActedBy::person($admin));
        $this->assertInstanceOf(Refusal::class, $held);
        $this->assertSame(RefusalCode::RefundTooLarge, $held->code, 'The payment still holds it, but the change gave back the unused days of the term\'s line already.');
        $this->assertSame(2500 - $credited, $orders->refundable($term['payment']));
        $rest = $orders->order($term['payment'], new Money(2500 - $credited, self::CURRENCY), null, 'The rest.', ActedBy::person($admin));
        $this->assertInstanceOf(RefundOrder::class, $rest);

        $confirmed = $orders->confirm($rest, ActedBy::person($admin));
        $this->assertInstanceOf(RefundOrder::class, $confirmed);
        $this->assertSame(2500 - $difference - (2500 - $credited), $orders->stillHolds($term['payment']), 'Never more than the payment took.');
        $this->assertSame(0, $orders->refundable($term['payment']));
        $again = $orders->order($term['payment'], new Money(1, self::CURRENCY), null, 'One more.', ActedBy::person($admin));
        $this->assertInstanceOf(Refusal::class, $again);
        $this->assertSame(RefusalCode::RefundTooLarge, $again->code);
    }

    /**
     * A member like {@see paidThroughPlugin()}'s, the first term paid in cash an admin recorded.
     *
     * @return array{payer: Person, membership: Membership, from: Plan, to: Plan, start: string, last: string, today: string, line: InvoiceLine, payment: Payment}
     */
    private function paidOutside(): array
    {
        $start = $this->billingToday();
        $payer = $this->payer(null);
        [$membership, $from, $to, $invoice, $last] = $this->firstTermInvoice($payer, $start, 1500);
        $payment = $this->ledger()->recordOutsidePayment($invoice, new Money(2500, self::CURRENCY), LedgerOutsideMethod::Cash, $start, null, ActedBy::system());
        $this->assertInstanceOf(Payment::class, $payment);

        return $this->onTenthDay($payer, $membership, $from, $to, $start, $last, $invoice, $payment);
    }

    /**
     * A member like {@see paidThroughPlugin()}'s, the first term paid wholly from account credit.
     *
     * @return array{payer: Person, membership: Membership, from: Plan, to: Plan, start: string, last: string, today: string, line: InvoiceLine, payment: Payment}
     */
    private function paidFromCredit(): array
    {
        $start = $this->billingToday();
        $payer = $this->payer(null);
        [$membership, $from, $to, $invoice, $last] = $this->firstTermInvoice($payer, $start, 1500);
        $this->assertInstanceOf(Credit::class, $this->ledger()->giveCredit($payer, new Money(2500, self::CURRENCY), 'A credit given.'));
        $this->assertSame(2500, $this->ledger()->spendCredit($invoice));
        // No payment paid the term; one of another invoice stands in for the type the helpers answer.
        $other = $this->ledgerRows->invoice($payer, [100]);

        return $this->onTenthDay($payer, $membership, $from, $to, $start, $last, $invoice, $this->ledgerRows->pay($other));
    }

    /**
     * A term whose card charge has a dispute opened at the company.
     *
     * @param  array{payer: Person, membership: Membership, from: Plan, to: Plan, start: string, last: string, today: string, line: InvoiceLine, payment: Payment}  $term  The term.
     * @return array{payer: Person, membership: Membership, from: Plan, to: Plan, start: string, last: string, today: string, line: InvoiceLine, payment: Payment}
     */
    private function disputed(array $term): array
    {
        $charge = $this->stored(Charge::class)->where('public_id', $term['payment']->reference)->sole();
        $reference = (string) $charge->company_reference;
        $report = new PaymentReport(PaymentReportType::Dispute, 'fake-dp-'.$reference, new \DateTimeImmutable('-1 hour'), chargeCompanyReference: $reference, amount: new Money(2500, self::CURRENCY), disputeStatus: PaymentDisputeState::Opened);
        DB::transaction(function () use ($report): void {
            $this->app->make(PaymentReports::class)->record($this->plugin, $report);
        });

        return $term;
    }

    /**
     * A term whose card's plugin is switched off since.
     *
     * @param  array{payer: Person, membership: Membership, from: Plan, to: Plan, start: string, last: string, today: string, line: InvoiceLine, payment: Payment}  $term  The term.
     * @return array{payer: Person, membership: Membership, from: Plan, to: Plan, start: string, last: string, today: string, line: InvoiceLine, payment: Payment}
     */
    private function switchedOff(array $term): array
    {
        // Switching off is refused while a card is saved with the plugin, so the row is set as an admin would
        // leave it once every card was moved: a payment it took can no longer be refunded through it.
        $record = $this->stored(PluginRecord::class)->whereKey($this->plugin->recordId)->sole();
        $record->state = PluginState::Off;
        $this->actors->actingAs(FakeActorContext::job('test:switchOff'), fn (): bool => DB::transaction(static fn (): bool => $record->save()));

        return $term;
    }

    /**
     * Preview the move down as a caller.
     *
     * @param  array{membership: Membership, to: Plan}  $term  The term.
     * @param  array<string, string>  $as  The caller's headers.
     * @return TestResponse<Response>
     */
    private function preview(array $term, array $as): TestResponse
    {
        return $this->callOperationFromRead('POST', '/api/v1/memberships/'.$term['membership']->public_id.'/planChanges/preview', ['planId' => $term['to']->public_id], $as)->assertStatus(200);
    }

    /**
     * Make the move down now as a caller, with the refund the review showed.
     *
     * @param  array{membership: Membership, to: Plan, today: string}  $term  The term.
     * @param  ?int  $refund  The refund sent, in minor units; null sends none.
     * @param  array<string, string>  $as  The caller's headers.
     * @return TestResponse<Response>
     */
    private function moveDownNow(array $term, ?int $refund, array $as): TestResponse
    {
        $body = ['planId' => $term['to']->public_id, 'takesEffect' => 'now', 'effectiveOn' => $term['today']];
        if ($refund !== null) {
            $body['refundAmount'] = ['amount' => $refund, 'currency' => self::CURRENCY];
        }

        return $this->callOperationFromRead('POST', $this->changes($term['membership']), $this->shown($term['membership'], $body), $as);
    }

    /**
     * The credit a change's invoice left.
     *
     * @param  TestResponse<Response>  $made  The change's answer.
     */
    private function changeCredit(TestResponse $made): Credit
    {
        $invoice = $this->stored(Invoice::class)->where('public_id', $made->json('invoiceId'))->sole();
        $line = $this->stored(InvoiceLine::class)->where('invoice_id', $invoice->id)->where('type', InvoiceLineType::PlanChangeCredit->value)->sole();

        return $this->stored(Credit::class)->where('from_line_id', $line->id)->sole();
    }

    /**
     * An order as stored now.
     *
     * @param  RefundOrder  $order  The order.
     */
    private function fresh(RefundOrder $order): RefundOrder
    {
        return $this->stored(RefundOrder::class)->whereKey($order->id)->sole();
    }

    /**
     * A change's body as the review page sends it, with the total the preview shows now.
     *
     * @param  Membership  $membership  The membership.
     * @param  array<string, mixed>  $body  The plan, and how and when it takes effect.
     * @return array<string, mixed>
     */
    private function shown(Membership $membership, array $body): array
    {
        return ShownPlanChange::body($this->app->make(MembershipPlanChanges::class), $membership, $body);
    }

    /**
     * The path of a membership's changes of plan.
     *
     * @param  Membership  $membership  The membership.
     */
    private function changes(Membership $membership): string
    {
        return '/api/v1/memberships/'.$membership->public_id.'/planChanges';
    }

    /**
     * How many days run from one day to another, both counted.
     *
     * @param  string  $from  The first day, `Y-m-d`.
     * @param  string  $to  The last day, `Y-m-d`.
     */
    private static function days(string $from, string $to): int
    {
        return (int) (new \DateTimeImmutable($from))->diff(new \DateTimeImmutable($to))->days + 1;
    }
}
