<?php

declare(strict_types=1);

namespace Tests\Feature\Recovery;

use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Ledger\LedgerInvoiceType;
use App\Enums\Ledger\LedgerOutsideMethod;
use App\Enums\Ledger\LedgerPaymentMethod;
use App\Enums\Recovery\RecoveryCaseStanding;
use App\Enums\Recovery\RecoveryCause;
use App\Jobs\Billing\OpenUnpaidInvoiceCases;
use App\Jobs\Billing\VoidEndedTerms;
use App\Models\Ledger\CreditRelease;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\Payment;
use App\Models\Memberships\Membership;
use App\Models\Payments\Charge;
use App\Models\People\Person;
use App\Models\Recovery\RecoveryCase;
use App\Models\Recovery\RecoveryClosure;
use App\Services\Billing\RenewalsByInvoice;
use App\Services\Ledger\LedgerReader;
use App\Services\Notifications\SequenceStepSends;
use App\Services\Recovery\RecoveryClosures;
use App\Services\Recovery\RecoveryNotices;
use App\Support\ActedBy;
use App\Support\Ledger\DueItem;
use App\Support\Ledger\LineTerm;
use App\Support\Ledger\NewInvoice;
use App\Support\Ledger\NewPayment;
use App\Support\Ledger\PricedLine;
use Database\Fixtures\MembershipFixture;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\FakeActorContext;

/**
 * A renewal by invoice that is not paid (docs/design.md PAY-8, PAY-13, PAY-22, PAY-28, PAY-29, D269): on
 * its due day nothing opens; the day after, one case opens for it under its own cause, naming no charge,
 * and runs the unpaid invoice's sequence with the case's link; it opens once, whatever runs after, and an
 * admin's closing is not undone by it; the invoice paid by check, or by credit the treasurer releases,
 * recovers the case; left unpaid, the final
 * notice goes and the case has ended once the term is voided; at no step is anything charged or asked of
 * the payment company; and a renewal that is not by invoice, or a bill raised by hand, opens none.
 *
 * Its tests that take seconds are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
final class RecoveryUnpaidInvoiceTest extends RecoveryTestCase
{
    public function test_a_case_opens_the_day_after_the_due_day_once_and_runs_the_unpaid_invoice_s_sequence(): void
    {
        ['payer' => $payer, 'membership' => $membership] = $this->renewedByInvoice();

        $this->runJob();
        $onTheDueDay = $this->casesOf($membership);
        $this->travel(1)->days();
        $this->runJob();
        $this->runJob();
        $this->runSteps();

        $this->assertSame([], $onTheDueDay, 'Nothing opens on the due day.');
        $cases = $this->casesOf($membership);
        $this->assertCount(1, $cases, 'One case opens, once.');
        $case = $cases[0];
        $this->assertSame([RecoveryCause::InvoiceNotPaid, null, $payer->id], [$case->cause, $case->failed_charge_id, $case->payer_person_id]);
        $this->assertSame(RecoveryCaseStanding::WaitingOnMember, $this->standing($case));
        $this->assertSame(['sent'], array_slice($this->app->make(SequenceStepSends::class)->statesOf(RecoveryNotices::INVOICE_NOT_PAID, $case->public_id), 0, 1), 'The unpaid invoice\'s own sequence runs.');
        $this->assertSame([], $this->app->make(SequenceStepSends::class)->statesOf(RecoveryNotices::DUES, $case->public_id), 'The dues\' sequence does not.');
        $sent = $this->sentTo(RecoveryNotices::PAYMENT_PROBLEM, $payer);
        $this->assertCount(1, $sent, 'The first message says the payment is still due.');
        $this->assertArrayHasKey('payLink', $sent[0]->secrets, 'It carries the case\'s link.');
        $this->assertSame(RecoveryNotices::whatToDo(RecoveryCause::InvoiceNotPaid, null), $sent[0]->parameters['whatToDo']);
        $this->assertSame([], $this->sentTo(RecoveryNotices::PAYMENT_FAILED, $payer), 'Nothing says a payment did not go through.');
    }

    #[Group('slow')]
    public function test_nothing_is_charged_or_asked_of_the_payment_company_at_any_step(): void
    {
        ['payer' => $payer, 'membership' => $membership] = $this->renewedByInvoice();
        $atProvider = [count($this->provider->charges), count($this->provider->methods), count($this->provider->checkouts)];

        for ($day = 1; $day <= 9; $day++) {
            $this->travel(1)->days();
            $this->runJob();
            $this->runRetries();
            $this->runSteps();
            $this->runMoments();
        }

        $this->assertCount(1, $this->casesOf($membership));
        $this->assertSame(0, $this->stored(Charge::class)->where('person_id', $payer->id)->count(), 'No charge is ordered, though a method that works is saved.');
        $this->assertSame($atProvider, [count($this->provider->charges), count($this->provider->methods), count($this->provider->checkouts)], 'The payment company is asked nothing.');
        $this->assertCount(3, $this->sentTo(RecoveryNotices::PAYMENT_PROBLEM, $payer), 'The sequence\'s three steps go, by email on the first day.');
    }

    public function test_the_invoice_paid_by_check_recovers_the_case_and_nothing_opens_again(): void
    {
        ['invoice' => $invoice, 'membership' => $membership] = $this->renewedByInvoice();
        $this->travel(1)->days();
        $this->runJob();
        $case = $this->casesOf($membership)[0];

        $paid = $this->ledger()->recordOutsidePayment($invoice, $this->ledgerRows->money(2500), LedgerOutsideMethod::Check, $this->ledgerRows->day(0), null, ActedBy::system());
        $this->travel(1)->days();
        $this->runJob();

        $this->assertInstanceOf(Payment::class, $paid);
        $this->assertSame(RecoveryCaseStanding::Recovered, $this->standing($case));
        $this->assertCount(1, $this->casesOf($membership));
    }

    public function test_credit_the_treasurer_releases_pays_the_term_at_once_and_recovers_the_case(): void
    {
        ['payer' => $payer, 'invoice' => $invoice, 'membership' => $membership] = $this->renewedByInvoice();
        $this->travel(1)->days();
        $this->runJob();
        $case = $this->casesOf($membership)[0];
        $held = $this->ledger()->recordAwaitingDecision(new NewPayment($payer, $this->ledgerRows->money(2500), LedgerPaymentMethod::Cash, 'outside.'.$this->unknownId()->value, $this->ledgerRows->day(0), []), 'What it paid for could not be given.');
        $this->assertInstanceOf(Payment::class, $held);

        $released = $this->ledger()->releaseCredit($held, 'The payer may spend it.', ActedBy::person($this->people->person()));

        $this->assertInstanceOf(CreditRelease::class, $released);
        $this->assertSame(0, $this->app->make(LedgerReader::class)->view($invoice)->owed(), 'The term is paid by the credit at once.');
        $this->assertSame(RecoveryCaseStanding::Recovered, $this->standing($case));
    }

    public function test_an_admin_s_closing_stands_and_the_term_is_not_followed_up_again(): void
    {
        ['membership' => $membership] = $this->renewedByInvoice();
        $this->travel(1)->days();
        $this->runJob();
        $case = $this->casesOf($membership)[0];

        $closed = DB::transaction(fn (): mixed => $this->app->make(RecoveryClosures::class)->close($case, ActedBy::person($this->people->person()), 'Paid in person, to be recorded.'));
        $this->travel(1)->days();
        $this->runJob();

        $this->assertInstanceOf(RecoveryClosure::class, $closed);
        $this->assertSame(RecoveryCaseStanding::Ended, $this->standing($case));
        $this->assertCount(1, $this->casesOf($membership), 'A line a case held opens none again.');
    }

    public function test_left_unpaid_the_final_notice_goes_and_the_case_has_ended_once_the_term_is_voided(): void
    {
        ['payer' => $payer, 'membership' => $membership] = $this->renewedByInvoice();
        $this->travel(1)->days();
        $this->runJob();
        $case = $this->casesOf($membership)[0];

        $this->travel(MembershipFixture::GRACE_DAYS - 2)->days();
        $this->runMoments();
        $finalNotices = count($this->sentTo(RecoveryNotices::FINAL_NOTICE, $payer));
        $this->travel(4)->days();
        $this->actors->actingAs(FakeActorContext::job(VoidEndedTerms::key()), fn (): mixed => $this->app->call([new VoidEndedTerms, 'handle']));
        $this->runMoments();
        $this->runJob();

        $this->assertSame(1, $finalNotices, 'The final notice goes before grace ends.');
        $this->assertSame(RecoveryCaseStanding::Ended, $this->standing($case));
        $this->assertCount(1, $this->casesOf($membership));
    }

    public function test_a_renewal_that_is_not_by_invoice_opens_none(): void
    {
        ['membership' => $membership, 'payer' => $payer] = $this->renewedByInvoice(false);
        $this->travel(2)->days();
        $this->runJob();

        $this->assertSame([], $this->casesOf($membership));
        $this->assertSame([], $this->sentTo(RecoveryNotices::PAYMENT_PROBLEM, $payer));
    }

    public function test_a_bill_raised_by_hand_for_a_term_opens_none(): void
    {
        ['membership' => $membership] = $this->renewedByInvoice(true, LedgerInvoiceType::ByHand);
        $this->travel(2)->days();
        $this->runJob();

        $this->assertSame([], $this->casesOf($membership));
    }

    /**
     * A member in good standing who renews by invoice and has a saved method that would be charged, moved
     * to their renewal day, with the renewal's invoice raised and due that day and not paid.
     *
     * @param  bool  $byInvoice  Whether the membership renews by invoice.
     * @param  LedgerInvoiceType  $type  What raised the invoice.
     * @return array{payer: Person, membership: Membership, invoice: Invoice}
     */
    private function renewedByInvoice(bool $byInvoice = true, LedgerInvoiceType $type = LedgerInvoiceType::Renewal): array
    {
        $membership = $this->fixture->inGoodStanding();
        $payer = $this->stored(Person::class)->whereKey($membership->person_id)->firstOrFail();
        $this->savedFake($payer, $this->plugin, 'succeeded');
        if ($byInvoice) {
            $this->app->make(RenewalsByInvoice::class)->change($membership, true);
        }
        $this->travel(20)->days();
        $invoice = $this->ledger()->raise(new NewInvoice($payer, $type, [
            new PricedLine(new DueItem(InvoiceLineType::MembershipTerm, $membership->public_id, 'A term', $this->ledgerRows->money(2500), new LineTerm($this->ledgerRows->day(1), $this->ledgerRows->day(30)))),
        ], $this->ledgerRows->day(0), reason: $type === LedgerInvoiceType::ByHand ? 'A bill raised by hand.' : null));
        $this->assertInstanceOf(Invoice::class, $invoice);

        return ['payer' => $payer, 'membership' => $membership, 'invoice' => $invoice];
    }

    /**
     * Run the daily job, as the scheduler does.
     */
    private function runJob(): void
    {
        $this->actors->actingAs(FakeActorContext::job(OpenUnpaidInvoiceCases::key()), fn (): mixed => $this->app->call([new OpenUnpaidInvoiceCases, 'handle']));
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
