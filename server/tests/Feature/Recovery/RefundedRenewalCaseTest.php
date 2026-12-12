<?php

declare(strict_types=1);

namespace Tests\Feature\Recovery;

use App\Enums\Catalogue\TaskListKey;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Ledger\LedgerInvoiceType;
use App\Enums\Memberships\MembershipStatus;
use App\Enums\PaymentReports\PaymentReportsRefundState;
use App\Enums\Payments\PaymentsChargeState;
use App\Enums\Recovery\RecoveryCause;
use App\Jobs\Billing\OpenUnpaidInvoiceCases;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\Payment;
use App\Models\Memberships\Membership;
use App\Models\PaymentReports\RefundOrder;
use App\Models\Payments\Charge;
use App\Models\People\Person;
use App\Models\Recovery\RecoveryCase;
use App\Services\Ledger\LedgerReader;
use App\Services\Memberships\MembershipStatusService;
use App\Services\PaymentReports\RefundOrders;
use App\Services\Payments\PaymentMethods;
use App\Support\ActedBy;
use App\Support\Ledger\DueItem;
use App\Support\Ledger\LineTerm;
use App\Support\Ledger\NewInvoice;
use App\Support\Ledger\PricedLine;
use App\Support\Tasks\TaskListDeclarations;
use Carbon\CarbonImmutable;
use Tests\Support\FakeActorContext;

/**
 * A renewal whose charge succeeded and whose term's handler threw (docs/design.md PAY-24, PAY-22): the
 * payment is kept as a credit awaiting a decision and refunded at once, and the term still owes. Once the
 * money has gone back, the term is followed up as a renewal by invoice not paid: the day after, one case
 * opens under `invoiceNotPaid`, once, and nothing is charged a second time. While the refund is under way,
 * or after it failed and the credit waits for the treasurer, no case opens and nobody is asked to pay again;
 * once the treasurer refunds it, the next daily run opens the case.
 */
final class RefundedRenewalCaseTest extends RecoveryTestCase
{
    public function test_a_renewal_refunded_at_once_opens_its_unpaid_case_the_next_day_once_and_is_charged_once(): void
    {
        ['membership' => $membership, 'payer' => $payer, 'payment' => $payment] = $this->renewalWithHeldPayment('succeeded');
        $this->assertSame(PaymentReportsRefundState::Succeeded, $this->stored(RefundOrder::class)->where('payment_id', $payment->id)->sole()->state, 'Refunded at once.');

        $this->runJob();
        $onTheDueDay = $this->casesOf($membership);
        $this->travel(1)->days();
        $this->runJob();
        $this->runJob();
        $this->runSteps();
        $dayAfter = $this->getStatus($membership);
        $this->travel(30)->days();
        $this->runJob();
        $monthAfter = $this->getStatus($membership);

        $this->assertSame([], $onTheDueDay, 'Nothing opens on the due day.');
        $this->openedOnce($membership, $payer);
        $this->assertSame([MembershipStatus::Grace, MembershipStatus::Lapsed], [$dayAfter, $monthAfter], 'In grace the day after, lapsed a month after, as for any renewal not paid.');
    }

    public function test_no_case_opens_while_the_refund_made_at_once_is_under_way(): void
    {
        ['membership' => $membership, 'payment' => $payment] = $this->renewalWithHeldPayment('pending');
        $this->assertSame(PaymentReportsRefundState::Pending, $this->stored(RefundOrder::class)->where('payment_id', $payment->id)->sole()->state);

        $this->travel(1)->days();
        $this->runJob();

        $this->assertSame([], $this->casesOf($membership), 'The money is still on its way back, so nobody is asked to pay again.');
    }

    public function test_a_refund_that_failed_waits_for_the_treasurer_and_the_case_opens_at_the_next_run_after_the_treasurer_refunds_it(): void
    {
        ['membership' => $membership, 'payer' => $payer, 'payment' => $payment, 'charge' => $charge] = $this->renewalWithHeldPayment('neverWorks');
        $this->assertSame(PaymentReportsRefundState::Failed, $this->stored(RefundOrder::class)->where('payment_id', $payment->id)->sole()->state);

        $this->travel(1)->days();
        $this->runJob();
        $this->assertSame([], $this->casesOf($membership), 'The money is held, so nobody is asked to pay again.');
        $taskList = $this->app->make(TaskListDeclarations::class)->find(TaskListKey::PaymentsWithNoMember);
        $this->assertNotNull($taskList);
        $this->assertNotNull($taskList->reader()->find($payment->publicId()), 'It waits in the treasurer\'s list.');

        $this->provider->refundsEnd[$charge->public_id] = 'succeeded';
        $treasurer = ActedBy::person($this->people->person());
        $orders = $this->app->make(RefundOrders::class);
        $order = $orders->order($payment, $this->ledgerRows->money(2500), null, 'The term could not be completed.', $treasurer);
        $this->assertInstanceOf(RefundOrder::class, $order);
        $this->assertInstanceOf(RefundOrder::class, $orders->confirm($order, $treasurer));
        $this->work();
        $this->travel(1)->days();
        $this->runJob();
        $this->runJob();

        $this->openedOnce($membership, $payer);
    }

    /**
     * A member in good standing whose renewal was charged on their card and succeeded while the handler of
     * its term threw, so the payment was kept as a credit awaiting a decision and refunded at once, ending
     * at the company as the test says.
     *
     * @param  string  $refunds  How the refund made at once ends at the company.
     * @return array{membership: Membership, payer: Person, payment: Payment, charge: Charge}
     */
    private function renewalWithHeldPayment(string $refunds): array
    {
        $membership = $this->fixture->inGoodStanding();
        $payer = $this->stored(Person::class)->whereKey($membership->person_id)->firstOrFail();
        $method = $this->savedFake($payer, $this->plugin, 'succeeded');
        $this->provider->methodRefundsEnd[$this->app->make(PaymentMethods::class)->tokenOf($method)] = $refunds;
        $this->travel(20)->days();
        $invoice = $this->ledger()->raise(new NewInvoice($payer, LedgerInvoiceType::Renewal, [
            new PricedLine(new DueItem(InvoiceLineType::MembershipTerm, $membership->public_id, 'A term', $this->ledgerRows->money(2500), new LineTerm($this->ledgerRows->day(1), $this->ledgerRows->day(30)))),
        ], $this->ledgerRows->day(0)));
        $this->assertInstanceOf(Invoice::class, $invoice);
        $this->handlerOf(InvoiceLineType::MembershipTerm)->throws = true;
        $charge = $this->payments->charge($invoice);
        $this->work();
        $this->assertSame(PaymentsChargeState::Succeeded, $this->stored(Charge::class)->whereKey($charge->id)->sole()->state);
        $this->assertSame(2500, $this->app->make(LedgerReader::class)->view($invoice)->owed());

        return ['membership' => $membership, 'payer' => $payer, 'payment' => $this->stored(Payment::class)->where('reference', $charge->public_id)->sole(), 'charge' => $charge];
    }

    /**
     * Assert one case of an unpaid invoice opened for the membership, for its payer, and that nothing was
     * charged a second time.
     *
     * @param  Membership  $membership  The membership.
     * @param  Person  $payer  Its payer.
     */
    private function openedOnce(Membership $membership, Person $payer): void
    {
        $cases = $this->casesOf($membership);
        $this->assertCount(1, $cases, 'One case opens, once.');
        $this->assertSame([RecoveryCause::InvoiceNotPaid, null, $payer->id], [$cases[0]->cause, $cases[0]->failed_charge_id, $cases[0]->payer_person_id]);
        $this->assertSame(1, $this->stored(Charge::class)->where('person_id', $payer->id)->count(), 'Nothing is charged a second time.');
    }

    /**
     * Run the daily job, as the scheduler does.
     */
    private function runJob(): void
    {
        $this->actors->actingAs(FakeActorContext::job(OpenUnpaidInvoiceCases::key()), fn (): mixed => $this->app->call([new OpenUnpaidInvoiceCases, 'handle']));
    }

    /**
     * A membership's standing now.
     *
     * @param  Membership  $membership  The membership.
     */
    private function getStatus(Membership $membership): MembershipStatus
    {
        return $this->app->make(MembershipStatusService::class)->getMembershipStatusesAt([$membership], CarbonImmutable::now()->toDateTimeImmutable())[$membership->id];
    }

    /**
     * The cases of a membership, the oldest first.
     *
     * @param  Membership  $membership  The membership.
     * @return list<RecoveryCase>
     */
    private function casesOf(Membership $membership): array
    {
        return array_values($this->stored(RecoveryCase::class)->where('type', InvoiceLineType::MembershipTerm->value)->where('for_record', $membership->public_id)->orderBy('id')->get()->all());
    }
}
