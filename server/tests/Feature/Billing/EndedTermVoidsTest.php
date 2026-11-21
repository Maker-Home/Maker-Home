<?php

declare(strict_types=1);

namespace Tests\Feature\Billing;

use App\Contracts\Ledger\ChargesUnderWay;
use App\Contracts\Memberships\Memberships;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Ledger\LedgerAdjustmentType;
use App\Enums\Ledger\LedgerInvoiceState;
use App\Enums\Ledger\LedgerInvoiceType;
use App\Jobs\Billing\VoidEndedTerms;
use App\Models\Checkouts\Checkout;
use App\Models\Ledger\Credit;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\InvoiceAdjustment;
use App\Models\Ledger\InvoiceLine;
use App\Models\Memberships\Membership;
use App\Models\People\Person;
use App\Services\Billing\EndedTerms;
use App\Services\Billing\EndedTermVoids;
use App\Services\Ledger\LedgerReader;
use App\Support\ActedBy;
use App\Support\Ledger\DueItem;
use App\Support\Ledger\LineTerm;
use App\Support\Ledger\NewInvoice;
use App\Support\Ledger\PricedLine;
use App\Support\Memberships\Money;
use App\Support\Scheduling\SchedulableJobs;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Checkouts\CheckoutsTestCase;
use Tests\Support\FakeActorContext;

/**
 * A term that ended unpaid (docs/design.md PAY-29, MEM-9, D269). An unpaid term of a canceled membership
 * has ended, and has ended for good only once the membership's own standing is ended; a term that starts
 * after the membership's last day has ended; a checkout of an ended term is refused as it starts. The
 * hourly job voids what is left of each term ended for good, once, by a void of its own: the invoice stays
 * and reads void, what was paid of it comes back as credit and no handler runs; a term still running, or
 * one a charge not yet settled pays, is left as it is.
 */
final class EndedTermVoidsTest extends CheckoutsTestCase
{
    public function test_a_checkout_of_an_ended_term_is_refused_as_it_starts_and_nothing_is_begun(): void
    {
        $plugin = $this->fakePlugin();
        $membership = $this->fixture->lapsed();
        $holder = $this->holderOf($membership);
        [, $as] = $this->signedIn(person: $holder);

        $this->start($this->termInvoice($holder, $membership, -29, 0), $plugin, $as)
            ->assertStatus(409)->assertJsonPath('error.code', 'termEnded')
            ->assertJsonPath('error.message', 'What this was for has ended, so it is not paid now. To come back, start a new term.');

        $this->assertSame(0, $this->stored(Checkout::class)->where('person_id', $holder->id)->count());
        $this->assertSame([], $this->company->taken);
    }

    public function test_an_unpaid_term_of_a_canceled_membership_has_ended_and_ends_for_good_once_the_membership_has(): void
    {
        $plugin = $this->fakePlugin();
        $membership = $this->fixture->inGoodStanding();
        $holder = $this->holderOf($membership);
        $this->savedFake($holder, $plugin);
        $paid = $this->termInvoice($holder, $membership, -10, 20);
        $this->ledgerRows->pay($paid, 2500);
        $next = $this->termInvoice($holder, $membership, 21, 50);
        $terms = $this->app->make(EndedTerms::class);
        $this->assertFalse($terms->hasEnded($this->lineOf($next)), 'Before the cancel, the next term is paid as any other.');

        $this->cancel($membership);

        $this->assertTrue($terms->hasEnded($this->lineOf($next)), 'Nothing more is charged.');
        $this->assertFalse($terms->hasEndedForGood($this->lineOf($next)), 'The cancel can still be undone.');
        $this->assertFalse($terms->hasEnded($this->lineOf($paid)), 'A term paid in full has not ended.');
        [, $as] = $this->signedIn(person: $holder);
        $this->callOperationFromRead('POST', '/api/v1/invoices/'.$next->public_id.'/savedMethodCharges', null, [...$as, 'Idempotency-Key' => 'pay-'.$this->unknownId()->value])
            ->assertStatus(409)->assertJsonPath('error.code', 'termEnded');
        $this->runVoids();
        $this->assertSame(LedgerInvoiceState::Open, $this->app->make(LedgerReader::class)->view($next)->state(), 'The job leaves a term a cancel could still give back.');

        $this->travel(80)->days();
        $this->assertTrue($terms->hasEndedForGood($this->lineOf($next)));
        $this->runVoids();
        $this->assertSame(LedgerInvoiceState::Void, $this->app->make(LedgerReader::class)->view($next)->state());
    }

    public function test_a_term_that_starts_after_its_membership_s_last_day_has_ended_for_good(): void
    {
        $admin = $this->people->person();
        $membership = $this->app->make(Memberships::class)->assign($this->people->person(), $this->fixture->plan(), 'Sample assignment.', $this->ledgerRows->day(10), ActedBy::person($admin));
        $this->assertInstanceOf(Membership::class, $membership);
        $holder = $this->holderOf($membership);
        $terms = $this->app->make(EndedTerms::class);

        $after = $this->lineOf($this->termInvoice($holder, $membership, 11, 40));
        $inside = $this->lineOf($this->termInvoice($holder, $membership, 0, 10));

        $this->assertSame([true, true], [$terms->hasEnded($after), $terms->hasEndedForGood($after)]);
        $this->assertSame([false, false], [$terms->hasEnded($inside), $terms->hasEndedForGood($inside)]);
    }

    public function test_the_job_voids_what_is_left_of_a_lapsed_term_once_and_leaves_a_running_one(): void
    {
        $lapsed = $this->fixture->lapsed();
        $old = $this->termInvoice($this->holderOf($lapsed), $lapsed, -29, 0);
        $good = $this->fixture->inGoodStanding();
        $running = $this->termInvoice($this->holderOf($good), $good, -10, 20);

        $this->runVoids();
        $this->runVoids();

        $reader = $this->app->make(LedgerReader::class);
        $this->assertSame([LedgerInvoiceState::Void, 0], [$reader->view($old)->state(), $reader->view($old)->owed()]);
        $voids = $this->stored(InvoiceAdjustment::class)->where('invoice_line_id', $this->lineOf($old)->id)->get();
        $this->assertSame([[LedgerAdjustmentType::Void, 2500, EndedTermVoids::REASON]], $voids->map(static fn (InvoiceAdjustment $row): array => [$row->type, $row->amount, $row->reason])->all(), 'One void of what was left, the second run none.');
        $this->assertSame(1, $this->stored(Invoice::class)->whereKey($old->id)->count(), 'The invoice stays on the ledger.');
        $this->assertSame(0, $this->stored(Credit::class)->where('payer_person_id', $this->holderOf($lapsed)->id)->count(), 'Nothing was paid, so nothing comes back.');
        $this->assertSame(LedgerInvoiceState::Open, $reader->view($running)->state());
    }

    public function test_a_lapsed_term_part_paid_is_voided_whole_its_payment_comes_back_as_credit_and_no_handler_runs(): void
    {
        $handler = $this->handlerOf(InvoiceLineType::MembershipTerm);
        $lapsed = $this->fixture->lapsed();
        $holder = $this->holderOf($lapsed);
        $old = $this->termInvoice($holder, $lapsed, -29, 0);
        $this->ledgerRows->pay($old, 1000);

        $this->runVoids();

        $reader = $this->app->make(LedgerReader::class);
        $this->assertSame(LedgerInvoiceState::Void, $reader->view($old)->state());
        $this->assertSame([1000], $this->stored(Credit::class)->where('payer_person_id', $holder->id)->pluck('amount')->all(), 'The 1000 paid comes back to who paid it.');
        $this->assertSame(0, $reader->balance($holder)->owed->amount);
        $this->assertSame([], $handler->paid, 'No part of the term is recorded as paid.');
    }

    public function test_a_term_paid_between_the_job_s_first_reading_and_its_void_is_left_paid(): void
    {
        $lapsed = $this->fixture->lapsed();
        $holder = $this->holderOf($lapsed);
        $old = $this->termInvoice($holder, $lapsed, -29, 0);
        $paidMeanwhile = false;
        $this->app->instance(ChargesUnderWay::class, new class(function () use ($old, &$paidMeanwhile): void {
            if (! $paidMeanwhile) {
                $paidMeanwhile = true;
                $this->ledgerRows->pay($old);
            }
        }) implements ChargesUnderWay
        {

            /**
             * @param  \Closure(): void  $meanwhile  What happens the first time it is asked.
             */
            public function __construct(private \Closure $meanwhile) {}

            /**
             * Pay the line the first time it is asked, as a payment that lands just after the job read it, and
             * answer that no charge is on its way.
             *
             * @param  list<InvoiceLine>  $lines  The lines.
             */
            #[\Override]
            public function paysAnyOf(array $lines): bool
            {
                ($this->meanwhile)();

                return false;
            }

            /**
             * No charge is asked of here.
             *
             * @param  string  $chargeId  The charge's public id.
             * @param  int  $payerKey  The payer's row key.
             * @param  InvoiceLine  $line  The line.
             */
            #[\Override]
            public function orderedFor(string $chargeId, int $payerKey, InvoiceLine $line): bool
            {
                return false;
            }
        });
        $this->app->forgetInstance(EndedTermVoids::class);

        $this->runVoids();

        $this->assertTrue($paidMeanwhile);
        $figures = $this->app->make(LedgerReader::class)->figures([$this->lineOf($old)->id])[$this->lineOf($old)->id];
        $this->assertSame([true, false], [$figures->paidInFull, $figures->void], 'The term paid a moment before is not voided.');
        $this->assertSame(0, $this->stored(InvoiceAdjustment::class)->where('invoice_line_id', $this->lineOf($old)->id)->count());
        $this->assertSame(0, $this->stored(Credit::class)->where('payer_person_id', $holder->id)->count(), 'Nothing comes back, since nothing was voided.');
    }

    public function test_a_term_that_a_charge_not_yet_settled_pays_waits_for_the_charge(): void
    {
        $plugin = $this->fakePlugin();
        $membership = $this->fixture->inGoodStanding();
        $holder = $this->holderOf($membership);
        $this->savedFake($holder, $plugin);
        $invoice = $this->termInvoice($holder, $membership, 21, 50);
        $this->payments->charge($invoice);
        $this->travel(80)->days();

        $this->runVoids();
        $this->assertSame(LedgerInvoiceState::Open, $this->app->make(LedgerReader::class)->view($invoice)->state(), 'The charge may still take the money.');

        $this->work();
        $this->runVoids();
        $this->assertSame(LedgerInvoiceState::Void, $this->app->make(LedgerReader::class)->view($invoice)->state(), 'Once the charge was dropped, the term is voided.');
    }

    public function test_the_job_is_registered_and_runs_every_hour(): void
    {
        $this->assertContains(VoidEndedTerms::class, $this->app->make(SchedulableJobs::class)->all());
        $expressions = [];
        foreach ($this->app->make(Schedule::class)->events() as $event) {
            if ($event->description === VoidEndedTerms::key()) {
                $expressions[] = $event->expression;
            }
        }
        $this->assertSame(['0 * * * *'], $expressions);
        $this->assertSame([], VoidEndedTerms::parameters());
    }

    /**
     * Run the job that voids ended terms, as the scheduler does.
     */
    private function runVoids(): void
    {
        $this->actors->actingAs(FakeActorContext::job(VoidEndedTerms::key()), fn (): mixed => $this->app->call([new VoidEndedTerms, 'handle']));
    }

    /**
     * Cancel a membership as its payer would. Canceling is built by another part, which writes the same
     * column through the same audited save.
     *
     * @param  Membership  $membership  The membership.
     */
    private function cancel(Membership $membership): void
    {
        DB::transaction(static function () use ($membership): void {
            $membership->fill(['canceled_at' => CarbonImmutable::now()]);
            $membership->save();
        });
    }

    /**
     * Who holds and pays for a membership of one person.
     *
     * @param  Membership  $membership  The membership.
     */
    private function holderOf(Membership $membership): Person
    {
        return $this->stored(Person::class)->whereKey($membership->payer_person_id)->sole();
    }

    /**
     * The one line of an invoice of one term.
     *
     * @param  Invoice  $invoice  The invoice.
     */
    private function lineOf(Invoice $invoice): InvoiceLine
    {
        return $this->linesOf($invoice)[0];
    }

    /**
     * An invoice of one term of a membership, unpaid, its days counted from today.
     *
     * @param  Person  $payer  Who pays.
     * @param  Membership  $membership  The membership.
     * @param  int  $from  The term's first day, in days from today.
     * @param  int  $through  Its last day, in days from today.
     */
    private function termInvoice(Person $payer, Membership $membership, int $from, int $through): Invoice
    {
        $invoice = $this->ledger()->raise(new NewInvoice($payer, LedgerInvoiceType::Renewal, [
            new PricedLine(new DueItem(InvoiceLineType::MembershipTerm, $membership->public_id, 'A term', new Money(2500, self::CURRENCY), new LineTerm($this->ledgerRows->day($from), $this->ledgerRows->day($through)))),
        ], $this->ledgerRows->day(min($from, 0))));
        $this->assertInstanceOf(Invoice::class, $invoice);

        return $invoice;
    }
}
