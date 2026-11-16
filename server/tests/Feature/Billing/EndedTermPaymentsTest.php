<?php

declare(strict_types=1);

namespace Tests\Feature\Billing;

use App\Contracts\Memberships\Memberships;
use App\Enums\Catalogue\Permission;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Ledger\LedgerInvoiceType;
use App\Enums\Payments\PaymentsChargeState;
use App\Enums\Payments\PaymentsDropReason;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\Payment;
use App\Models\Memberships\Membership;
use App\Models\Payments\Charge;
use App\Models\People\Person;
use App\Services\Billing\MembershipTermPaid;
use App\Services\Ledger\PaidLineHandlers;
use App\Support\Ledger\DueItem;
use App\Support\Ledger\LineTerm;
use App\Support\Ledger\NewInvoice;
use App\Support\Ledger\PricedLine;
use App\Support\Memberships\Money;
use App\Support\Memberships\NewMembership;
use Tests\Feature\Checkouts\CheckoutsTestCase;

/**
 * A term is paid only while what it is for has not ended (docs/design.md PAY-6, PAY-29): a lapsed
 * member's old invoice is refused by the saved method, at a checkout as it starts and as cash recorded
 * by an admin, each as `termEnded`, and nothing is charged; a checkout begun before the membership lapsed
 * is refused as it completes after; a charge ordered before the lapse and sent after it is dropped unsent; and a membership in good standing, or pending its first term, still pays.
 */
final class EndedTermPaymentsTest extends CheckoutsTestCase
{
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->app->make(PaidLineHandlers::class)->register(InvoiceLineType::MembershipTerm, fn (): MembershipTermPaid => $this->app->make(MembershipTermPaid::class));
    }

    public function test_a_lapsed_member_s_old_invoice_is_refused_by_saved_method_checkout_and_cash_and_nothing_is_charged(): void
    {
        $plugin = $this->fakePlugin();
        $membership = $this->fixture->lapsed();
        $holder = $this->holderOf($membership);
        $this->savedFake($holder, $plugin);
        $invoice = $this->termInvoice($holder, $membership, -29, 0);
        [, $as] = $this->signedIn(person: $holder);

        $this->callOperation('POST', '/api/v1/invoices/'.$invoice->public_id.'/savedMethodCharges', null, [...$as, 'Idempotency-Key' => 'pay-'.$this->unknownId()->value])
            ->assertStatus(409)->assertJsonPath('error.code', 'termEnded')
            ->assertJsonPath('error.message', 'What this was for has ended, so it is not paid now. To come back, start a new term.');
        $this->start($invoice, $plugin, $as)->assertStatus(409)->assertJsonPath('error.code', 'termEnded');
        [, $desk] = $this->signedIn([Permission::MoneyPaymentRecordOutside, Permission::MembersPersonView]);
        $this->callOperation('POST', '/api/v1/invoices/'.$invoice->public_id.'/outsidePayments', ['amount' => ['amount' => 2500, 'currency' => self::CURRENCY], 'method' => 'cash', 'receivedOn' => $this->ledgerRows->day(0)], [...$desk, 'Idempotency-Key' => 'cash-'.$this->unknownId()->value])
            ->assertStatus(409)->assertJsonPath('error.code', 'termEnded');

        $this->work();
        $this->assertSame(0, $this->stored(Charge::class)->where('person_id', $holder->id)->whereNot('state', PaymentsChargeState::Dropped->value)->count(), 'Nothing is charged.');
        $this->assertSame([], $this->company->taken);
        $this->assertSame(0, $this->stored(Payment::class)->where('payer_person_id', $holder->id)->count(), 'Nothing is recorded.');
    }

    public function test_a_checkout_begun_before_the_membership_lapsed_is_refused_as_it_completes_after(): void
    {
        $plugin = $this->fakePlugin();
        $membership = $this->fixture->inGoodStanding();
        $holder = $this->holderOf($membership);
        [, $as] = $this->signedIn(person: $holder);
        $started = $this->start($this->termInvoice($holder, $membership, 21, 50), $plugin, $as)->assertStatus(201);

        $this->travel(80)->days();

        $this->complete((string) $started->json('checkout.id'), (string) $started->json('secret'))->assertStatus(409)->assertJsonPath('error.code', 'termEnded');
        $this->work();
        $this->assertSame([], $this->company->taken);
    }

    public function test_a_charge_ordered_before_the_membership_lapsed_and_sent_after_it_is_dropped_unsent(): void
    {
        $plugin = $this->fakePlugin();
        $membership = $this->fixture->inGoodStanding();
        $holder = $this->holderOf($membership);
        $this->savedFake($holder, $plugin);
        $charge = $this->payments->charge($this->termInvoice($holder, $membership, 21, 50));

        $this->travel(80)->days();
        $this->work();

        $dropped = $this->stored(Charge::class)->whereKey($charge->id)->sole();
        $this->assertSame([PaymentsChargeState::Dropped, PaymentsDropReason::TermEnded->value], [$dropped->state, $dropped->detail]);
        $this->assertSame([], $this->company->taken);
    }

    public function test_a_member_in_good_standing_and_a_membership_pending_its_first_term_still_pay(): void
    {
        $plugin = $this->fakePlugin();
        $good = $this->fixture->inGoodStanding();
        $holder = $this->holderOf($good);
        $this->savedFake($holder, $plugin);
        [, $as] = $this->signedIn(person: $holder);
        $this->callOperation('POST', '/api/v1/invoices/'.$this->termInvoice($holder, $good, -10, 20)->public_id.'/savedMethodCharges', null, [...$as, 'Idempotency-Key' => 'pay-'.$this->unknownId()->value])->assertStatus(202);

        $joiner = $this->people->person();
        $this->savedFake($joiner, $plugin);
        $pending = $this->app->make(Memberships::class)->open(new NewMembership($joiner, $this->fixture->plan()));
        $this->assertInstanceOf(Membership::class, $pending);
        [, $joining] = $this->signedIn(person: $joiner);
        $this->callOperation('POST', '/api/v1/invoices/'.$this->termInvoice($joiner, $pending, -2, 27)->public_id.'/savedMethodCharges', null, [...$joining, 'Idempotency-Key' => 'pay-'.$this->unknownId()->value])->assertStatus(202);

        $this->work();
        $this->assertSame(2, $this->stored(Charge::class)->whereIn('person_id', [$holder->id, $joiner->id])->where('state', PaymentsChargeState::Succeeded->value)->count());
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
