<?php

declare(strict_types=1);

namespace Tests\Feature\Memberships;

use App\Contracts\Memberships\MembershipRepository;
use App\Contracts\People\HouseholdRepository;
use App\Contracts\People\PersonRepository;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Ledger\LedgerAdjustmentType;
use App\Enums\Ledger\LedgerExternalMethod;
use App\Enums\Ledger\LedgerInvoiceType;
use App\Enums\Ledger\LedgerPaymentMethod;
use App\Enums\Memberships\MembershipStatus;
use App\Enums\Memberships\PlanTerm;
use App\Enums\PaymentReports\PaymentReportsRefundState;
use App\Enums\Payments\PaymentsChargeOrigin;
use App\Enums\Payments\PaymentsChargeState;
use App\Models\Ledger\Credit;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\InvoiceAdjustment;
use App\Models\Ledger\InvoiceLine;
use App\Models\Ledger\Payment;
use App\Models\Ledger\Refund;
use App\Models\Ledger\RefundCredit;
use App\Models\Memberships\Membership;
use App\Models\Memberships\MembershipInvitation;
use App\Models\Memberships\Plan;
use App\Models\PaymentReports\RefundOrder;
use App\Models\Payments\Charge;
use App\Models\People\Person;
use App\Services\Audit\MigrationWindow;
use App\Services\Billing\EndedTermVoids;
use App\Services\Ledger\LedgerReader;
use App\Services\Memberships\EndedMembershipColumn;
use App\Services\Memberships\MembershipDays;
use App\Services\Memberships\MembershipInvitations;
use App\Services\Memberships\MembershipStatusService;
use App\Services\PaymentReports\RefundOrders;
use App\Services\People\PersonRecordService;
use App\Support\ActedBy;
use App\Support\Ledger\DueItem;
use App\Support\Ledger\LedgerAmounts;
use App\Support\Ledger\LineTax;
use App\Support\Ledger\LineTerm;
use App\Support\Ledger\NewInvoice;
use App\Support\Ledger\NewPayment;
use App\Support\Ledger\PricedLine;
use App\Support\Memberships\InvitationView;
use App\Support\Memberships\Money;
use App\Support\Memberships\NewMembership;
use App\Support\Pricing\Millionths;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Billing\BillingTestCase;
use Tests\Feature\Billing\MembershipTermDays;
use Tests\Support\FakeActorContext;

/**
 * A person who pays for a membership of their own takes a place on another payer's plan (docs/design.md MEM-2,
 * PAY-38, PAY-41, PAY-5, PAY-16, PAY-69): the invitation's read says first which membership ends and what of
 * its present term is left and is refunded; the accept ends it yesterday, starts the place today, voids what is
 * left off the term's line as credit and refunds as much of that as the payment that paid the term can take, in
 * the person's own name, the rest kept as their credit, which their own next invoice spends and the other
 * payer's never does. The figures the read gives are what is written, to the minor unit, tax included, and only
 * what the line still stands at is given back. The accept is refused, with nothing written, while a charge of the
 * membership or a refund of its term is going through, and where the refund sent is not the one accepting gives
 * now. A membership an admin gave is refused. Until the change that records the end has run, a person who pays
 * for their own is refused as before.
 */
final class AcceptWithOwnMembershipTest extends BillingTestCase
{
    use OwnMembershipToEnd;

    /** The rate of the tax on a taxed term: 7.5%. */
    private const int TAX_RATE = 75_000;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        // The run's first test migrates, and what that makes holds the announcer that was bound then.
        foreach ([PersonRepository::class, PersonRecordService::class] as $holdsAnnouncer) {
            $this->app->forgetInstance($holdsAnnouncer);
        }
    }

    public function test_a_monthly_term_paid_by_card_is_refunded_to_it_as_the_membership_ends_yesterday_and_the_place_starts_today(): void
    {
        $own = $this->ownTerm();
        $invited = $this->invited($own['person']);
        $unused = $this->unusedOf($own, 2500, 0);

        $read = $this->read($invited)->assertStatus(200)
            ->assertJsonPath('ownMembership.membershipId', $own['membership']->public_id)
            ->assertJsonPath('ownMembership.plan.id', $own['plan']->public_id)
            ->assertJsonPath('ownMembership.unusedPart', ['amount' => $unused, 'currency' => self::CURRENCY])
            ->assertJsonPath('ownMembership.refundAmount', ['amount' => $unused, 'currency' => self::CURRENCY])
            ->assertJsonPath('ownMembership.creditAmount', ['amount' => 0, 'currency' => self::CURRENCY]);
        $this->assertSame('no-store', $read->headers->get('Cache-Control'));

        $this->accept($invited, $unused)->assertStatus(200)->assertJsonPath('state', 'accepted')
            ->assertJsonPath('ownMembership.membershipId', $own['membership']->public_id)
            ->assertJsonPath('ownMembership.unusedPart.amount', $unused)->assertJsonPath('ownMembership.refundAmount.amount', $unused)
            ->assertJsonPath('ownMembership.creditAmount.amount', 0);

        $ended = $this->stored(Membership::class)->whereKey($own['membership']->id)->sole();
        $this->assertSame([MembershipTermDays::before($own['today']), 'Took a place on another payer\'s plan'], [$ended->ends_on, $ended->end_reason]);
        $place = $this->app->make(HouseholdRepository::class)->findMember($own['person']);
        $this->assertSame([$this->stored(Membership::class)->whereKey($invited['family']->id)->value('household_id'), $own['today']], [$place?->household_id, $place?->first_day], 'The place starts today, the day after the last day of their own.');
        $this->assertCount(1, $this->announced(HookName::MembershipEnded, $own['membership']->public_id));
        $void = $this->stored(InvoiceAdjustment::class)->where('invoice_line_id', $own['line']->id)->sole();
        $this->assertSame([LedgerAdjustmentType::Void, $unused], [$void->type, $void->amount], 'What is left is voided off the term\'s line.');
        $credit = $this->stored(Credit::class)->where('given_back_of_line_id', $own['line']->id)->sole();
        $this->assertSame([$own['person']->id, $unused, $this->paymentOf($own)->id], [$credit->payer_person_id, $credit->amount, $credit->from_payment_id]);
        $order = $this->stored(RefundOrder::class)->where('payment_id', $this->paymentOf($own)->id)->sole();
        $this->assertSame([$unused, $credit->id, PaymentReportsRefundState::Ordered, $own['person']->id, $own['person']->id], [$order->amount, $order->credit_id, $order->state, $order->ordered_by_person_id, $order->confirmed_by_person_id], 'One refund of the credit, ordered and confirmed in the person\'s own name.');
        $invitation = $this->stored(MembershipInvitation::class)->where('public_id', $invited['id'])->sole();
        $this->assertSame([$own['membership']->id, $own['person']->id], [$invitation->ended_membership_id, $invitation->person_id]);
        $statuses = $this->app->make(MembershipStatusService::class);
        $midnight = $this->app->make(MembershipDays::class)->startOf($own['today']);
        $before = $statuses->getStatusAt($own['person'], $midnight->modify('-1 second'));
        $after = $statuses->getStatusAt($own['person'], $midnight);
        $this->assertSame([MembershipStatus::Good, $own['membership']->id, MembershipStatus::Good, $invited['family']->id], [$before->status, $before->membership?->id, $after->status, $after->membership?->id], 'The last second of yesterday is theirs by their own membership and the first of today by the plan: no moment without access they paid for.');
        $this->assertSame(MembershipStatus::Ended, $statuses->getMembershipStatusAt($ended, $midnight), 'Their own gives no access from today, which they were refunded.');

        $this->work();

        $this->assertSame(PaymentReportsRefundState::Succeeded, $this->stored(RefundOrder::class)->whereKey($order->id)->sole()->state);
        $refund = $this->stored(Refund::class)->where('reference', $order->public_id)->sole();
        $this->assertSame([[$credit->id, $unused]], $this->stored(RefundCredit::class)->where('refund_id', $refund->id)->get()->map(static fn (RefundCredit $row): array => [$row->credit_id, $row->amount])->all(), 'The credit is paid out once.');
        $this->assertSame([$order->public_id => 1], $this->provider->givenBack);
        $this->assertSame([], $this->app->make(LedgerReader::class)->creditsToSpend($own['person']), 'Nothing is left as credit.');
        $renewalDay = MembershipTermDays::after($own['last'], 1);
        $this->onDay($renewalDay);
        $renewal = $this->bill($own['person'], $renewalDay);
        $this->assertInstanceOf(Refusal::class, $renewal);
        $this->assertSame(RefusalCode::NothingOwed, $renewal->code, 'The ended membership does not renew.');
    }

    public function test_a_yearly_term_with_tax_paid_by_card_gives_back_its_unused_days_tax_included_as_the_read_said(): void
    {
        $tax = Millionths::shareOf(new Money(30_000, self::CURRENCY), self::TAX_RATE)->amount;
        $own = $this->ownTerm(30_000, PlanTerm::Yearly, [new LineTax('Sales tax', self::TAX_RATE, new Money($tax, self::CURRENCY))], days: 100);
        $invited = $this->invited($own['person']);
        $unused = $this->unusedOf($own, 30_000, self::TAX_RATE);

        $shown = (int) $this->read($invited)->assertStatus(200)->json('ownMembership.unusedPart.amount');
        $this->assertSame($unused, $shown);
        $this->assertSame($unused, (int) $this->read($invited)->json('ownMembership.refundAmount.amount'));
        $this->accept($invited, $unused)->assertStatus(200);

        $this->assertSame($unused, $this->stored(Credit::class)->where('given_back_of_line_id', $own['line']->id)->sole()->amount);
        $this->assertSame($unused, $this->stored(RefundOrder::class)->where('payment_id', $this->paymentOf($own)->id)->sole()->amount, 'The refund is the unused part, tax included, to the minor unit.');
    }

    public function test_a_term_paid_by_hand_is_kept_as_credit_their_next_invoice_spends_and_the_other_payer_s_never_does(): void
    {
        $own = $this->ownTerm(paidBy: 'hand');
        $invited = $this->invited($own['person']);
        $unused = $this->unusedOf($own, 2500, 0);
        $this->read($invited)->assertJsonPath('ownMembership.unusedPart.amount', $unused)->assertJsonPath('ownMembership.refundAmount.amount', 0)
            ->assertJsonPath('ownMembership.creditAmount.amount', $unused);

        $this->accept($invited, 1)->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')->assertJsonPath('error.fields.refundAmount', 'The refund is now $0.00. Review it again.');
        $this->assertNull($this->stored(Membership::class)->whereKey($own['membership']->id)->value('ends_on'), 'Nothing is written.');
        $this->accept($invited, 0)->assertStatus(200)->assertJsonPath('ownMembership.refundAmount.amount', 0);

        $credit = $this->stored(Credit::class)->where('given_back_of_line_id', $own['line']->id)->sole();
        $this->assertSame([$own['person']->id, $unused], [$credit->payer_person_id, $credit->amount]);
        $this->assertSame(0, $this->stored(RefundOrder::class)->where('person_id', $own['person']->id)->count(), 'Nothing goes back to a method.');
        $theirs = $this->oneOffInvoice($own['person'], 5000);
        $payers = $this->oneOffInvoice($invited['payer'], 5000);
        $this->assertSame(0, $this->ledger()->spendCredit($payers), 'The other payer\'s invoice spends none of it.');
        $this->assertSame($unused, $this->ledger()->spendCredit($theirs), 'Their own next invoice spends it.');
    }

    public function test_a_refund_the_company_refuses_leaves_the_unused_part_as_credit_to_spend(): void
    {
        $own = $this->ownTerm(refunds: 'neverWorks');
        $invited = $this->invited($own['person']);
        $unused = $this->unusedOf($own, 2500, 0);

        $this->accept($invited, $unused)->assertStatus(200);
        $this->work();

        $order = $this->stored(RefundOrder::class)->where('payment_id', $this->paymentOf($own)->id)->sole();
        $this->assertSame(PaymentReportsRefundState::Failed, $order->state);
        $left = array_map(static fn (array $credit): array => [$credit['credit']->given_back_of_line_id, $credit['left']], $this->app->make(LedgerReader::class)->creditsToSpend($own['person']));
        $this->assertSame([[$own['line']->id, $unused]], $left, 'The credit stays theirs to spend.');
    }

    public function test_a_term_paid_in_part_by_a_code_or_half_refunded_gives_back_only_what_still_stands(): void
    {
        $coded = $this->ownTerm(codeOff: 1000);
        $invited = $this->invited($coded['person']);
        $unused = $this->unusedOf($coded, 1500, 0);
        $this->read($invited)->assertJsonPath('ownMembership.unusedPart.amount', $unused)->assertJsonPath('ownMembership.refundAmount.amount', $unused);
        $this->accept($invited, $unused)->assertStatus(200);
        $this->assertSame($unused, $this->stored(RefundOrder::class)->where('payment_id', $this->paymentOf($coded)->id)->sole()->amount);

        $half = $this->ownTerm();
        $refunds = $this->app->make(RefundOrders::class);
        $admin = ActedBy::person($this->people->person());
        $payment = $this->paymentOf($half);
        $ordered = DB::transaction(static fn (): mixed => $refunds->order($payment, new Money(1250, self::CURRENCY), null, 'Half back.', $admin));
        $this->assertInstanceOf(RefundOrder::class, $ordered);
        $this->assertInstanceOf(RefundOrder::class, DB::transaction(static fn (): mixed => $refunds->confirm($ordered, $admin)));
        $this->work();
        $halfInvited = $this->invited($half['person']);
        $halfUnused = $this->unusedOf($half, 1250, 0);

        $this->read($halfInvited)->assertJsonPath('ownMembership.unusedPart.amount', $halfUnused)->assertJsonPath('ownMembership.refundAmount.amount', $halfUnused);
        $this->accept($halfInvited, $halfUnused)->assertStatus(200);

        $this->assertSame($halfUnused, $this->stored(Credit::class)->where('given_back_of_line_id', $half['line']->id)->sole()->amount, 'The void gives back what is left of what still stands, and no more.');
        $this->assertSame(2, $this->stored(RefundOrder::class)->where('payment_id', $this->paymentOf($half)->id)->count());
        $this->assertSame(1250 - $halfUnused, $refunds->stillHolds($this->paymentOf($half)));
    }

    public function test_a_term_paid_with_their_own_credit_gives_that_part_back_as_their_credit_and_the_card_s_part_to_the_card(): void
    {
        $own = $this->ownTerm(creditFirst: 1000);
        $invited = $this->invited($own['person']);
        $unused = $this->unusedOf($own, 2500, 0);
        $this->assertGreaterThan(1500, $unused);

        $this->read($invited)->assertJsonPath('ownMembership.unusedPart.amount', $unused)->assertJsonPath('ownMembership.refundAmount.amount', 1500)
            ->assertJsonPath('ownMembership.creditAmount.amount', $unused - 1500);
        $this->accept($invited, 1500)->assertStatus(200)->assertJsonPath('ownMembership.creditAmount.amount', $unused - 1500);

        $given = $this->stored(Credit::class)->where('given_back_of_line_id', $own['line']->id)->orderBy('id')->get()->map(static fn (Credit $credit): array => [$credit->payer_person_id, $credit->from_payment_id, $credit->amount])->all();
        $this->assertSame([[$own['person']->id, $this->paymentOf($own)->id, 1500], [$own['person']->id, null, $unused - 1500]], $given, 'The card paid last and is given back first, whole; the rest goes back to the credit that paid it.');
        $this->assertSame([1500], $this->stored(RefundOrder::class)->where('payment_id', $this->paymentOf($own)->id)->pluck('amount')->all());
        $this->assertSame([$unused - 1500], array_map(static fn (array $credit): int => $credit['left'], $this->app->make(LedgerReader::class)->creditsToSpend($own['person'])), 'What their credit paid is their credit again, once.');

        $whole = $this->ownTerm(paidBy: 'none', creditFirst: 2500);
        $wholeInvited = $this->invited($whole['person']);
        $wholeUnused = $this->unusedOf($whole, 2500, 0);
        $this->read($wholeInvited)->assertJsonPath('ownMembership.refundAmount.amount', 0)->assertJsonPath('ownMembership.creditAmount.amount', $wholeUnused);
        $this->accept($wholeInvited, 0)->assertStatus(200);
        $this->assertSame([$wholeUnused], array_map(static fn (array $credit): int => $credit['left'], $this->app->make(LedgerReader::class)->creditsToSpend($whole['person'])));
    }

    public function test_a_term_paid_in_part_by_a_line_that_gives_back_keeps_that_part_as_their_credit(): void
    {
        $own = $this->ownTerm(lineOff: 1000);
        $invited = $this->invited($own['person']);
        $unused = $this->unusedOf($own, 2500, 0);
        $this->assertGreaterThan(1500, $unused);
        $givesBack = $this->stored(InvoiceLine::class)->where('invoice_id', $own['line']->invoice_id)->where('type', InvoiceLineType::PlanChangeCredit->value)->sole();

        $this->read($invited)->assertJsonPath('ownMembership.unusedPart.amount', $unused)->assertJsonPath('ownMembership.refundAmount.amount', 1500)
            ->assertJsonPath('ownMembership.creditAmount.amount', $unused - 1500);
        $this->accept($invited, 1500)->assertStatus(200)->assertJsonPath('ownMembership.creditAmount.amount', $unused - 1500);

        $given = $this->stored(Credit::class)->where('given_back_of_line_id', $own['line']->id)->orderBy('id')->get()->map(static fn (Credit $credit): array => [$credit->payer_person_id, $credit->from_payment_id, $credit->from_line_id, $credit->amount])->all();
        $this->assertSame([[$own['person']->id, $this->paymentOf($own)->id, null, 1500], [$own['person']->id, null, $givesBack->id, $unused - 1500]], $given, 'The card is given back first; the rest goes to the payer of the invoice the line is on.');
        $this->assertSame([1500], $this->stored(RefundOrder::class)->where('payment_id', $this->paymentOf($own)->id)->pluck('amount')->all());
        $this->assertSame([$unused - 1500], array_map(static fn (array $credit): int => $credit['left'], $this->app->make(LedgerReader::class)->creditsToSpend($own['person'])));
    }

    public function test_a_term_paid_whole_by_a_code_gives_back_nothing_and_still_ends(): void
    {
        $own = $this->ownTerm(codeOff: 2500, paidBy: 'none');
        $invited = $this->invited($own['person']);
        $this->read($invited)->assertJsonPath('ownMembership.unusedPart.amount', 0)->assertJsonPath('ownMembership.refundAmount.amount', 0)
            ->assertJsonPath('ownMembership.creditAmount.amount', 0);

        $this->accept($invited, 0)->assertStatus(200);

        $this->assertNotNull($this->stored(Membership::class)->whereKey($own['membership']->id)->value('ends_on'));
        $this->assertSame(0, $this->stored(InvoiceAdjustment::class)->where('invoice_line_id', $own['line']->id)->count(), 'Nothing is voided.');
    }

    public function test_a_pending_membership_with_an_unpaid_term_ends_with_nothing_refunded_and_the_job_voids_the_term(): void
    {
        $own = $this->ownTerm(paidBy: 'none');
        $invited = $this->invited($own['person']);
        $this->read($invited)->assertJsonPath('ownMembership.unusedPart.amount', 0)->assertJsonPath('ownMembership.refundAmount.amount', 0);

        $this->accept($invited, 0)->assertStatus(200);

        $this->assertSame(MembershipTermDays::before($own['today']), $this->stored(Membership::class)->whereKey($own['membership']->id)->value('ends_on'));
        $this->assertSame(0, $this->stored(Credit::class)->where('payer_person_id', $own['person']->id)->count());
        $this->actors->actingAs(FakeActorContext::job('scheduledJob:billing.voidEndedTerms'), fn (): int => $this->app->make(EndedTermVoids::class)->voidDue());
        $this->assertTrue($this->app->make(LedgerReader::class)->figures([$own['line']->id])[$own['line']->id]->void, 'The unpaid term of the ended membership is voided by the job.');
    }

    public function test_a_membership_with_no_line_here_ends_and_gives_back_nothing(): void
    {
        $holding = $this->fixture->inGoodStanding(null, $this->people->person());
        $person = $this->stored(Person::class)->whereKey($holding->person_id)->sole();
        $invited = $this->invited($person);
        $this->read($invited)->assertJsonPath('ownMembership.membershipId', $holding->public_id)->assertJsonPath('ownMembership.unusedPart.amount', 0);

        $this->accept($invited, null)->assertStatus(400)->assertJsonPath('error.fields.refundAmount', 'The refund is now $0.00. Review it again.');
        $this->accept($invited, 0)->assertStatus(200)->assertJsonPath('ownMembership.refundAmount.amount', 0);
        $this->assertSame('Took a place on another payer\'s plan', $this->stored(Membership::class)->whereKey($holding->id)->value('end_reason'));
    }

    public function test_a_payment_or_a_refund_of_their_own_going_through_refuses_the_accept_and_writes_nothing(): void
    {
        $owing = $this->ownTerm(paidBy: 'none', days: 2);
        $invited = $this->invited($owing['person']);
        $this->payments->charge($this->stored(Invoice::class)->whereKey($owing['line']->invoice_id)->sole());

        $this->accept($invited, 0)->assertStatus(409)->assertJsonPath('error.code', 'paymentUnderWay')
            ->assertJsonPath('error.message', 'A payment of your membership is still going through, so you can\'t take this place yet. Try again once it has.');
        $this->assertNothingWritten($owing, $invited);

        $paid = $this->ownTerm();
        $refunds = $this->app->make(RefundOrders::class);
        $admin = ActedBy::person($this->people->person());
        $payment = $this->paymentOf($paid);
        $ordered = DB::transaction(static fn (): mixed => $refunds->order($payment, new Money(100, self::CURRENCY), null, 'Some back.', $admin));
        $this->assertInstanceOf(RefundOrder::class, $ordered);
        $this->assertInstanceOf(RefundOrder::class, DB::transaction(static fn (): mixed => $refunds->confirm($ordered, $admin)));
        $refunding = $this->invited($paid['person']);

        $this->accept($refunding, (int) $this->read($refunding)->json('ownMembership.refundAmount.amount'))->assertStatus(409)->assertJsonPath('error.code', 'refundUnderWay');
        $this->assertNothingWritten($paid, $refunding);
    }

    public function test_a_refund_shown_before_a_day_passed_is_refused_with_the_new_amount(): void
    {
        $own = $this->ownTerm();
        $invited = $this->invited($own['person']);
        $shown = (int) $this->read($invited)->json('ownMembership.refundAmount.amount');
        $this->onDay(MembershipTermDays::after($own['today'], 1));
        $invited['link'] = $this->linkOf($invited['id']);
        $now = $this->unusedOf([...$own, 'today' => MembershipTermDays::after($own['today'], 1)], 2500, 0);
        $this->assertNotSame($shown, $now);

        $this->accept($invited, $shown)->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')
            ->assertJsonPath('error.fields.refundAmount', 'The refund is now '.LedgerAmounts::words(new Money($now, self::CURRENCY)).'. Review it again.');
        $this->assertNothingWritten($own, $invited);
        $this->accept($invited, $now)->assertStatus(200);
    }

    public function test_a_refund_sent_where_nothing_of_theirs_ends_or_with_a_decline_is_refused_and_nobody_else_is_shown_one(): void
    {
        $nobody = $this->people->person();
        $invited = $this->invited($nobody);
        $this->read($invited)->assertStatus(200)->assertJsonPath('ownMembership', null);
        $this->callOperation('GET', '/api/v1/memberships/'.$invited['family']->public_id, headers: $invited['as'])->assertStatus(200)
            ->assertJsonPath('invitations.0.id', $invited['id'])->assertJsonPath('invitations.0.ownMembership', null);

        $this->decline($invited, ['refundAmount' => ['amount' => 0, 'currency' => self::CURRENCY]])->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['refundAmount']]]);
        $this->accept($invited, 0)->assertStatus(400)->assertJsonPath('error.fields.refundAmount', 'Nothing of yours ends as you answer, so no refund is sent.');
        $this->accept($invited, null)->assertStatus(200)->assertJsonPath('ownMembership', null);
    }

    public function test_the_payer_reading_their_plan_is_shown_no_membership_of_the_person_invited(): void
    {
        $own = $this->ownTerm();
        $invited = $this->invited($own['person']);
        $this->read($invited)->assertJsonPath('ownMembership.membershipId', $own['membership']->public_id);

        $this->callOperation('GET', '/api/v1/memberships/'.$invited['family']->public_id, headers: $invited['as'])->assertStatus(200)
            ->assertJsonPath('invitations.0.id', $invited['id'])->assertJsonPath('invitations.0.ownMembership', null);
    }

    public function test_while_its_migration_is_pending_a_person_who_pays_for_their_own_is_refused_as_before(): void
    {
        $own = $this->ownTerm();
        $invited = $this->invited($own['person']);
        DB::beginTransaction();
        try {
            $this->app->make(MigrationWindow::class)->during(static function (): void {
                DB::statement('ALTER TABLE membership_invitations DROP COLUMN ended_membership_id');
            });
            $this->swap(EndedMembershipColumn::class, new EndedMembershipColumn($this->app->make(ConnectionResolverInterface::class)));
            $this->app->forgetInstance(MembershipInvitations::class);

            $this->read($invited)->assertStatus(200)->assertJsonPath('ownMembership', null);
            $this->accept($invited, null)->assertStatus(409)->assertJsonPath('error.code', 'alreadyMember');
            $this->assertNull($this->stored(Membership::class)->whereKey($own['membership']->id)->value('ends_on'));
        } finally {
            DB::rollBack();
        }
    }

    public function test_a_term_paid_by_card_and_then_by_hand_refunds_the_card_s_share_and_keeps_the_hand_payment_s_as_credit(): void
    {
        $own = $this->paidByCardFirst(1500);
        $cash = $this->ledger()->recordExternalPayment($this->stored(Invoice::class)->whereKey($own['line']->invoice_id)->sole(), new Money(1000, self::CURRENCY), LedgerExternalMethod::Cash, $own['today'], null, ActedBy::system());
        $this->assertInstanceOf(Payment::class, $cash);
        $invited = $this->invited($own['person']);
        $unused = $this->unusedOf($own, 2500, 0);
        $this->assertGreaterThan(1000, $unused);

        $this->read($invited)->assertJsonPath('ownMembership.unusedPart.amount', $unused)->assertJsonPath('ownMembership.refundAmount.amount', $unused - 1000)
            ->assertJsonPath('ownMembership.creditAmount.amount', 1000);
        $this->accept($invited, $unused - 1000)->assertStatus(200)->assertJsonPath('ownMembership.refundAmount.amount', $unused - 1000)
            ->assertJsonPath('ownMembership.creditAmount.amount', 1000);

        $this->assertSame([$this->paymentOf($own)->id => $unused - 1000, $cash->id => 1000], $this->creditsOfTheVoid($own), 'The void gives back the hand payment\'s share and the card\'s.');
        $this->assertSame([$unused - 1000], $this->stored(RefundOrder::class)->where('payment_id', $this->paymentOf($own)->id)->where('reason', 'like', 'Took a place%')->pluck('amount')->all(), 'The card\'s share goes back to the card.');
        $this->assertSame(0, $this->stored(RefundOrder::class)->where('payment_id', $cash->id)->count());
        $this->assertSame([1000], array_map(static fn (array $credit): int => $credit['left'], $this->app->make(LedgerReader::class)->creditsToSpend($own['person'])), 'What the hand payment paid stays as their credit; the card\'s is held to its refund.');
    }

    public function test_a_term_paid_by_two_cards_refunds_each_card_its_own_share(): void
    {
        $own = $this->paidByCardFirst(1500, true);
        $secondPayment = $this->stored(Payment::class)->where('payer_person_id', $own['person']->id)->where('id', '<>', $this->paymentOf($own)->id)->sole();
        $invited = $this->invited($own['person']);
        $unused = $this->unusedOf($own, 2500, 0);

        $this->read($invited)->assertJsonPath('ownMembership.refundAmount.amount', $unused);
        $this->accept($invited, $unused)->assertStatus(200);

        $this->assertSame([$this->paymentOf($own)->id => $unused - 1000, $secondPayment->id => 1000], $this->creditsOfTheVoid($own));
        $orders = $this->stored(RefundOrder::class)->where('reason', 'like', 'Took a place%')->whereIn('payment_id', [$this->paymentOf($own)->id, $secondPayment->id])->orderBy('payment_id')->get();
        $this->assertSame([[$this->paymentOf($own)->id, $unused - 1000], [$secondPayment->id, 1000]], $orders->map(static fn (RefundOrder $order): array => [$order->payment_id, $order->amount])->all(), 'Each card is given back its own share.');
        $this->assertSame([], $this->app->make(LedgerReader::class)->creditsToSpend($own['person']), 'Nothing is left to spend: each credit is held to its refund.');
    }

    public function test_a_membership_in_grace_ends_with_nothing_left_to_give_back(): void
    {
        $own = $this->ownTerm();
        $this->onDay(MembershipTermDays::after($own['last'], 3));
        $invited = $this->invited($own['person']);
        $this->read($invited)->assertJsonPath('ownMembership.membershipId', $own['membership']->public_id)->assertJsonPath('ownMembership.unusedPart.amount', 0)->assertJsonPath('ownMembership.refundAmount.amount', 0);

        $this->accept($invited, 0)->assertStatus(200);

        $this->assertSame(MembershipTermDays::after($own['last'], 2), $this->stored(Membership::class)->whereKey($own['membership']->id)->value('ends_on'));
        $this->assertSame(0, $this->stored(InvoiceAdjustment::class)->where('invoice_line_id', $own['line']->id)->count(), 'The paid term is past and nothing of it is given back.');
    }

    public function test_a_person_who_pays_for_two_memberships_of_their_own_is_refused_before_anything_is_written(): void
    {
        $own = $this->ownTerm();
        $second = $this->app->make(MembershipRepository::class)->create(new NewMembership($own['person'], $own['plan']));
        $this->assertInstanceOf(Membership::class, $second);
        $invoice = $this->ledger()->raise(new NewInvoice($own['person'], LedgerInvoiceType::Joining, [
            new PricedLine(new DueItem(InvoiceLineType::MembershipTerm, $second->public_id, 'First term', new Money(2500, self::CURRENCY), new LineTerm($own['today'], $own['last']))),
        ], $own['today']));
        $this->assertInstanceOf(Invoice::class, $invoice);
        $this->ledgerRows->pay($invoice);
        $invited = $this->invited($own['person']);

        $this->accept($invited, 0)->assertStatus(409)->assertJsonPath('error.code', 'alreadyMember')
            ->assertJsonPath('error.message', 'You have more than one membership of your own. Ask an admin to end one first.');
        $this->assertNothingWritten($own, $invited);
        $this->assertNull($this->stored(Membership::class)->whereKey($second->id)->value('ends_on'));
    }

    public function test_the_accept_sent_again_answers_what_it_did_and_writes_nothing(): void
    {
        $own = $this->ownTerm();
        $invited = $this->invited($own['person']);
        $unused = $this->unusedOf($own, 2500, 0);
        $this->accept($invited, $unused)->assertStatus(200);
        $invitation = $this->stored(MembershipInvitation::class)->where('public_id', $invited['id'])->sole();
        $writes = $this->auditEntries();

        $again = $this->app->make(MembershipInvitations::class)->acceptInvitation($invitation, (string) $own['person']->date_of_birth, new Money(1, self::CURRENCY));

        $this->assertInstanceOf(InvitationView::class, $again);
        $this->assertSame([$own['membership']->id, $unused, $unused, 0], [$again->ownMembership?->membership->id, $again->ownMembership?->unusedPart->amount, $again->ownMembership?->refundAmount->amount, $again->ownMembership?->creditAmount->amount], 'It answers what the accept ended, refunded and kept as credit, from what it recorded.');
        $this->assertSame($writes, $this->auditEntries(), 'Nothing is written again.');
        $this->assertSame(1, $this->stored(RefundOrder::class)->where('payment_id', $this->paymentOf($own)->id)->count());
    }

    /**
     * A person whose first term, of 25.00 a month from a billing day, a card paid part of first, through the
     * test's plugin, the rest owed to be paid after it, ten days into the term. The card's charge is recorded
     * as the charge's worker leaves one that succeeded at the company for that part.
     *
     * @param  int  $paid  What the card paid of the term.
     * @param  bool  $restByCard  Whether a second charge of the saved card pays the rest at once after it.
     * @return array{person: Person, membership: Membership, plan: Plan, line: InvoiceLine, payment: ?Payment, start: string, last: string, today: string}
     */
    private function paidByCardFirst(int $paid, bool $restByCard = false): array
    {
        $own = $this->ownTerm(paidBy: 'none', days: 0);
        $reference = $this->provider->chargedElsewhere($paid, self::CURRENCY, CarbonImmutable::now());
        $charge = DB::transaction(function () use ($own, $paid, $reference): Charge {
            $charge = new Charge([
                'person_id' => $own['person']->id, 'plugin_id' => $this->plugin->recordId, 'payment_method_id' => null,
                'origin' => PaymentsChargeOrigin::InvoicePayment, 'origin_key' => null, 'state' => PaymentsChargeState::Succeeded,
                'amount' => $paid, 'currency' => self::CURRENCY, 'description' => 'Part of the first term', 'payer_present' => true,
                'ordered_at' => CarbonImmutable::now(), 'settled_at' => CarbonImmutable::now(), 'provider_reference' => $reference,
            ]);
            $charge->save();

            return $charge;
        });
        $payment = $this->ledger()->recordPayment(new NewPayment($own['person'], new Money($paid, self::CURRENCY), LedgerPaymentMethod::Plugin, $charge->public_id, $own['start'], [$own['line']], $this->plugin->id->value));
        $this->assertInstanceOf(Payment::class, $payment);
        if ($restByCard) {
            $this->payments->charge($this->stored(Invoice::class)->whereKey($own['line']->invoice_id)->sole());
            $this->work();
        }
        $today = MembershipTermDays::after($own['start'], 10);
        $this->onDay($today);

        return [...$own, 'payment' => $payment, 'today' => $today];
    }

    /**
     * What the void of the accept gave back of a term's line, by the payment it came from.
     *
     * @param  array{line: InvoiceLine}  $own  The term.
     * @return array<int, int>
     */
    private function creditsOfTheVoid(array $own): array
    {
        $given = [];
        foreach ($this->stored(Credit::class)->where('given_back_of_line_id', $own['line']->id)->orderBy('from_payment_id')->get() as $credit) {
            $given[(int) $credit->from_payment_id] = $credit->amount;
        }

        return $given;
    }

    /**
     * Assert an accept refused wrote nothing: the membership has not ended, nothing was voided, refunded
     * beyond what was there, or placed, and the invitation still waits.
     *
     * @param  array{person: Person, membership: Membership, line: InvoiceLine}  $own  The person's own term.
     * @param  array{id: string}  $invited  The invitation.
     */
    private function assertNothingWritten(array $own, array $invited): void
    {
        $this->assertNull($this->stored(Membership::class)->whereKey($own['membership']->id)->value('ends_on'), 'Their membership has not ended.');
        $this->assertSame(0, $this->stored(InvoiceAdjustment::class)->where('invoice_line_id', $own['line']->id)->count(), 'Nothing is voided.');
        $this->assertNull($this->app->make(HouseholdRepository::class)->findMember($own['person']), 'No place is given.');
        $this->assertNull($this->stored(MembershipInvitation::class)->where('public_id', $invited['id'])->value('accepted_at'));
    }

    /**
     * An invoice of a fee raised to a payer today.
     *
     * @param  Person  $payer  The payer.
     * @param  int  $amount  What it charges.
     */
    private function oneOffInvoice(Person $payer, int $amount): Invoice
    {
        $invoice = $this->ledger()->raise(new NewInvoice($payer, LedgerInvoiceType::ByHand, [
            new PricedLine(new DueItem(InvoiceLineType::Fee, $payer->public_id, 'A replaced part', new Money($amount, self::CURRENCY))),
        ], $this->fixture->day(0)));
        $this->assertInstanceOf(Invoice::class, $invoice);

        return $invoice;
    }
}
