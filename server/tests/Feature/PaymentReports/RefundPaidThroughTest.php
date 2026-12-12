<?php

declare(strict_types=1);

namespace Tests\Feature\PaymentReports;

use App\Contracts\Memberships\MembershipRepository;
use App\Contracts\Memberships\MembershipStatuses;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Ledger\LedgerInvoiceType;
use App\Enums\Memberships\MembershipStatus;
use App\Enums\PaymentReports\PaymentReportsRefundState;
use App\Enums\Payments\PaymentsChargeState;
use App\Models\Ledger\Payment;
use App\Models\Memberships\Membership;
use App\Models\PaymentReports\RefundOrder;
use App\Models\Payments\Charge;
use App\Services\Billing\MembershipTermPaid;
use App\Services\Ledger\PaidLineHandlers;
use App\Support\ActedBy;
use App\Support\Ledger\DueItem;
use App\Support\Ledger\LineTerm;
use App\Support\Ledger\NewInvoice;
use App\Support\Ledger\PricedLine;
use App\Support\Memberships\Money;
use App\Support\Memberships\NewMembership;
use App\Support\Refusal;
use Psr\Clock\ClockInterface;

/**
 * Whether a refund of dues moves the member's paid-through day back (docs/design.md PAY-10, MEM-6, D223,
 * R164, R567): the order takes the admin's answer, no where it is left out, shows it when it is read, and
 * takes a yes only for the whole of a term's dues. With a yes, once the money went back, the term no longer
 * counts toward the paid-through day, and standing follows; with a no, or while the refund waits, is under
 * way, pends or failed, nothing moves.
 */
final class RefundPaidThroughTest extends PaymentReportsTestCase
{
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->app->make(PaidLineHandlers::class)->register(InvoiceLineType::MembershipTerm, fn (): MembershipTermPaid => $this->app->make(MembershipTermPaid::class));
    }

    public function test_a_yes_on_the_whole_of_a_term_moves_the_paid_through_day_back_once_the_money_went_back(): void
    {
        $term = $this->paidTerm();
        [, $as] = $this->admin();
        $this->assertSame([$this->ledgerRows->day(25), MembershipStatus::Good], $this->getStatus($term['membership']));

        $ordered = $this->callOperationFromRead('POST', $this->orderPath($term['payment']), ['amount' => ['amount' => 2500, 'currency' => self::CURRENCY], 'reason' => 'Joined by mistake.', 'movesPaidThroughBack' => true], [...$as, ...$this->key()])
            ->assertStatus(201)->assertJsonPath('movesPaidThroughBack', true);
        $orderId = (string) $ordered->json('id');
        $this->assertSame([$this->ledgerRows->day(25), MembershipStatus::Good], $this->getStatus($term['membership']), 'Nothing moves at the order.');
        $this->callOperationFromRead('POST', '/api/v1/refundOrders/'.$orderId.'/confirm', null, [...$as, ...$this->key()])->assertStatus(202);
        $this->assertSame([$this->ledgerRows->day(25), MembershipStatus::Good], $this->getStatus($term['membership']), 'Nothing moves while the refund is under way.');
        $this->work();

        $this->callOperation('GET', '/api/v1/refundOrders/'.$orderId, headers: $as)->assertStatus(200)->assertJsonPath('state', 'succeeded')->assertJsonPath('movesPaidThroughBack', true);
        [$paidThrough, $standing] = $this->getStatus($term['membership']);
        $this->assertNull($paidThrough, 'The term given back no longer counts toward the paid-through day.');
        $this->assertNotSame(MembershipStatus::Good, $standing, 'Standing follows the paid-through day.');
    }

    public function test_a_no_or_an_answer_left_out_moves_nothing(): void
    {
        [, $as] = $this->admin();
        foreach (['no' => ['movesPaidThroughBack' => false], 'left out' => []] as $how => $answer) {
            $term = $this->paidTerm();
            $ordered = $this->callOperationFromRead('POST', $this->orderPath($term['payment']), ['amount' => ['amount' => 2500, 'currency' => self::CURRENCY], 'reason' => 'Back.', ...$answer], [...$as, ...$this->key()])
                ->assertStatus(201)->assertJsonPath('movesPaidThroughBack', false);
            $this->callOperationFromRead('POST', '/api/v1/refundOrders/'.$ordered->json('id').'/confirm', null, [...$as, ...$this->key()])->assertStatus(202);
            $this->work();

            $this->assertSame(PaymentReportsRefundState::Succeeded, $this->stored(RefundOrder::class)->where('public_id', (string) $ordered->json('id'))->sole()->state);
            $this->assertSame([$this->ledgerRows->day(25), MembershipStatus::Good], $this->getStatus($term['membership']), "An answer {$how} moves nothing.");
        }
    }

    public function test_a_yes_on_a_refund_that_fails_pends_or_is_never_confirmed_moves_nothing(): void
    {
        foreach (['failed' => 'neverWorks', 'pending' => 'pending'] as $how => $ends) {
            $term = $this->paidTerm($ends);
            $order = $this->orders()->order($term['payment'], new Money(2500, self::CURRENCY), null, 'Back.', ActedBy::person($this->admin()[0]), true);
            $this->assertNotInstanceOf(Refusal::class, $order);
            $this->assertNotInstanceOf(Refusal::class, $this->orders()->confirm($order, ActedBy::person($this->admin()[0])));
            $this->work();

            $this->assertSame($how, $this->fresh($order)->state->value);
            $this->assertSame([$this->ledgerRows->day(25), MembershipStatus::Good], $this->getStatus($term['membership']), "A refund that {$how} moves nothing.");
        }
        $term = $this->paidTerm();
        $waiting = $this->orders()->order($term['payment'], new Money(2500, self::CURRENCY), null, 'Back.', ActedBy::person($this->admin()[0]), true);
        $this->assertNotInstanceOf(Refusal::class, $waiting);
        $this->assertSame([$this->ledgerRows->day(25), MembershipStatus::Good], $this->getStatus($term['membership']), 'An order never confirmed moves nothing.');
    }

    public function test_a_yes_on_a_part_refund_or_on_a_payment_that_is_not_dues_is_refused_in_plain_words(): void
    {
        [, $as] = $this->admin();
        $term = $this->paidTerm();
        $fee = $this->paid([2500]);

        $this->callOperationFromRead('POST', $this->orderPath($term['payment']), ['amount' => ['amount' => 2499, 'currency' => self::CURRENCY], 'reason' => 'Part.', 'movesPaidThroughBack' => true], [...$as, ...$this->key()])
            ->assertStatus(422)->assertJsonPath('error.code', 'paidThroughStays')
            ->assertJsonPath('error.message', 'The paid-through day moves back only when the whole of a membership term\'s dues is refunded. Refund the whole term, or leave the day where it is.');
        $this->callOperationFromRead('POST', $this->orderPath($fee['payment']), ['amount' => ['amount' => 2500, 'currency' => self::CURRENCY], 'reason' => 'Not dues.', 'movesPaidThroughBack' => true], [...$as, ...$this->key()])
            ->assertStatus(422)->assertJsonPath('error.code', 'paidThroughStays');
        $this->callOperationFromRead('POST', $this->orderPath($term['payment']), ['amount' => ['amount' => 2500, 'currency' => self::CURRENCY], 'reason' => 'Odd.', 'movesPaidThroughBack' => 'yes'], [...$as, ...$this->key()])
            ->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');

        $this->assertSame(0, $this->stored(RefundOrder::class)->whereIn('payment_id', [$term['payment']->id, $fee['payment']->id])->count());
        $this->callOperationFromRead('POST', $this->orderPath($term['payment']), ['amount' => ['amount' => 2499, 'currency' => self::CURRENCY], 'reason' => 'Part.'], [...$as, ...$this->key()])->assertStatus(201);
    }

    /**
     * A member's first term, paid through a charge of a fake plugin that succeeded, from five days ago to
     * twenty-five days on.
     *
     * @param  string  $refunds  How a refund of the charge ends at the company.
     * @return array{membership: Membership, payment: Payment}
     */
    private function paidTerm(string $refunds = 'succeeded'): array
    {
        $plugin = $this->fakePlugin();
        $payer = $this->people->person(name: 'Term Payer');
        $method = $this->fakeMethod();
        $this->provider->methodRefundsEnd[$method->token] = $refunds;
        $this->payments->savedMethod($payer, $plugin, $method);
        $membership = $this->app->make(MembershipRepository::class)->create(new NewMembership($payer, $this->fixture->plan()));
        $this->assertInstanceOf(Membership::class, $membership);
        $from = $this->ledgerRows->day(-5);
        $invoice = $this->ledger()->raise(new NewInvoice($payer, LedgerInvoiceType::Joining, [
            new PricedLine(new DueItem(InvoiceLineType::MembershipTerm, $membership->public_id, 'First term', new Money(2500, self::CURRENCY), new LineTerm($from, $this->ledgerRows->day(25)))),
        ], $from));
        $this->assertNotInstanceOf(Refusal::class, $invoice);
        $charge = $this->payments->charge($invoice);
        $this->work();
        $this->assertSame(PaymentsChargeState::Succeeded, $this->stored(Charge::class)->whereKey($charge->id)->sole()->state);

        return ['membership' => $membership, 'payment' => $this->stored(Payment::class)->where('reference', $charge->public_id)->sole()];
    }

    /**
     * A membership's paid-through day and its standing now, as derived.
     *
     * @param  Membership  $membership  The membership.
     * @return array{0: ?string, 1: MembershipStatus}
     *
     * @phpstan-impure
     */
    private function getStatus(Membership $membership): array
    {
        $statuses = $this->app->make(MembershipStatuses::class);
        $stored = $this->stored(Membership::class)->whereKey($membership->id)->sole();

        return [$statuses->getDetailsByMembership([$stored])[$stored->id]->paidThrough(), $statuses->getMembershipStatusAt($stored, $this->app->make(ClockInterface::class)->now())];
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
}
