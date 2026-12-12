<?php

declare(strict_types=1);

namespace Tests\Feature\Memberships;

use App\Contracts\Memberships\MembershipRepository;
use App\Contracts\People\HouseholdRepository;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Ledger\LedgerExternalMethod;
use App\Enums\Ledger\LedgerInvoiceType;
use App\Enums\Memberships\PlanTerm;
use App\Enums\Payments\PaymentsChargeState;
use App\Models\Ledger\Credit;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\InvoiceLine;
use App\Models\Ledger\Payment;
use App\Models\Memberships\Membership;
use App\Models\Memberships\Plan;
use App\Models\Payments\Charge;
use App\Models\People\Person;
use App\Services\Memberships\PlanService;
use App\Support\ActedBy;
use App\Support\Billing\BillingDay;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Ledger\DueItem;
use App\Support\Ledger\LineTax;
use App\Support\Ledger\LineTerm;
use App\Support\Ledger\NewInvoice;
use App\Support\Ledger\PricedLine;
use App\Support\Memberships\Money;
use App\Support\Memberships\NewMembership;
use App\Support\Memberships\NewPlan;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Billing\BillingTestCase;
use Tests\Feature\Billing\MembershipTermDays;

/**
 * A member whose present term a saved card paid through the fake payment plugin, ten days into it, with a
 * cheaper plan to move down to now (docs/design.md PAY-41): what the tests of the refund of a move down made
 * now start from.
 *
 * @phpstan-require-extends BillingTestCase
 */
trait TermsPaidThroughAPlugin
{
    /**
     * A member on a plan of 25.00 a month whose first term, from a billing day, a saved card paid through
     * the fake plugin, ten days into it, with a cheaper plan to move to. Part of the term may be paid from
     * credit first, the card paying the rest.
     *
     * @param  string  $refunds  How a refund of the card's charge ends at the company.
     * @param  ?InstalledPlugin  $plugin  The plugin the card is saved with; the test's own when null.
     * @param  int  $to  The cheaper plan's price.
     * @param  int  $fromCredit  What of the term is paid from credit given first.
     * @param  int  $fromCash  What of the term is paid in cash an admin recorded first.
     * @return array{payer: Person, membership: Membership, from: Plan, to: Plan, start: string, last: string, today: string, line: InvoiceLine, payment: Payment}
     */
    protected function paidThroughPlugin(string $refunds = 'succeeded', ?InstalledPlugin $plugin = null, int $to = 1500, int $fromCredit = 0, int $fromCash = 0): array
    {
        $start = $this->billingToday();
        $payer = $this->payer(null);
        $this->savedFake($payer, $plugin ?? $this->plugin);
        [$membership, $from, $toPlan, $invoice, $last] = $this->firstTermInvoice($payer, $start, $to);
        if ($fromCredit > 0) {
            $this->assertInstanceOf(Credit::class, $this->ledger()->giveCredit($payer, new Money($fromCredit, self::CURRENCY), 'A credit given.'));
            $this->assertSame($fromCredit, $this->ledger()->spendCredit($invoice));
        }
        if ($fromCash > 0) {
            $this->assertInstanceOf(Payment::class, $this->ledger()->recordExternalPayment($invoice, new Money($fromCash, self::CURRENCY), LedgerExternalMethod::Cash, $start, null, ActedBy::system()));
        }
        $charge = $this->payments->charge($invoice);
        $this->provider->refundsEnd[$charge->public_id] = $refunds;
        $this->work();
        $this->assertSame(PaymentsChargeState::Succeeded, $this->stored(Charge::class)->whereKey($charge->id)->sole()->state);

        return $this->onTenthDay($payer, $membership, $from, $toPlan, $start, $last, $invoice, $this->stored(Payment::class)->where('reference', $charge->public_id)->sole());
    }

    /**
     * A household's membership on a plan of 25.00 a month for four, held by the household's other adult,
     * whose first term the household's payer then paid through the fake plugin, the holder its payer since,
     * ten days into the term, with a cheaper plan for four to move to: the former payer is neither the
     * membership's holder nor its payer now.
     *
     * @return array{payer: Person, membership: Membership, from: Plan, to: Plan, start: string, last: string, today: string, line: InvoiceLine, payment: Payment, former: Person}
     */
    protected function householdTermPaidByFormerPayer(): array
    {
        $start = $this->billingToday();
        ['household' => $household, 'payer' => $former, 'adult' => $present] = $this->people->household();
        $this->savedFake($former, $this->plugin);
        $this->savedFake($present, $this->plugin);
        $from = $this->planForFour(2500);
        $to = $this->planForFour(1500);
        $last = MembershipTermDays::lastOf(new BillingDay($start), $start);
        $membership = $this->app->make(MembershipRepository::class)->create(new NewMembership($present, $from, $former, $household));
        $this->assertInstanceOf(Membership::class, $membership);
        $invoice = $this->ledger()->raise(new NewInvoice($former, LedgerInvoiceType::Joining, [
            new PricedLine(new DueItem(InvoiceLineType::MembershipTerm, $membership->public_id, 'First term', new Money(2500, self::CURRENCY), new LineTerm($start, $last))),
        ], $start));
        $this->assertInstanceOf(Invoice::class, $invoice);
        $charge = $this->payments->charge($invoice);
        $this->work();
        $this->assertSame(PaymentsChargeState::Succeeded, $this->stored(Charge::class)->whereKey($charge->id)->sole()->state);
        $this->assertTrue(DB::transaction(fn (): mixed => $this->app->make(HouseholdRepository::class)->changePayer($household, $present)));

        return [...$this->onTenthDay($present, $membership, $from, $to, $start, $last, $invoice, $this->stored(Payment::class)->where('reference', $charge->public_id)->sole()), 'former' => $former];
    }

    /**
     * A monthly plan for four people sold online.
     *
     * @param  int  $price  Its price.
     */
    protected function planForFour(int $price): Plan
    {
        $plan = $this->app->make(PlanService::class)->create(new NewPlan(
            name: 'Plan for four '.$this->ids->next()->value,
            price: new Money($price, self::CURRENCY),
            term: PlanTerm::Monthly,
            peopleCovered: 4,
            gracePeriodSeconds: 7 * Plan::SECONDS_A_DAY,
            needsApproval: false,
            publicCanBuy: true,
        ));
        $this->assertInstanceOf(Plan::class, $plan);

        return $plan;
    }

    /**
     * Open a membership on a plan of 25.00 a month and raise its first term from a day, with a cheaper plan.
     *
     * @param  Person  $payer  The payer.
     * @param  string  $start  The term's first day, a billing day.
     * @param  int  $to  The cheaper plan's price.
     * @param  list<LineTax>  $taxes  The taxes on the term, none by default.
     * @return array{0: Membership, 1: Plan, 2: Plan, 3: Invoice, 4: string}
     */
    protected function firstTermInvoice(Person $payer, string $start, int $to, array $taxes = []): array
    {
        $from = $this->planOf(PlanTerm::Monthly, 2500);
        $toPlan = $this->planOf(PlanTerm::Monthly, $to);
        $last = MembershipTermDays::lastOf(new BillingDay($start), $start);
        $membership = $this->app->make(MembershipRepository::class)->create(new NewMembership($payer, $from));
        $this->assertInstanceOf(Membership::class, $membership);
        $invoice = $this->ledger()->raise(new NewInvoice($payer, LedgerInvoiceType::Joining, [
            new PricedLine(new DueItem(InvoiceLineType::MembershipTerm, $membership->public_id, 'First term', new Money(2500, self::CURRENCY), new LineTerm($start, $last)), [], $taxes),
        ], $start));
        $this->assertInstanceOf(Invoice::class, $invoice);

        return [$membership, $from, $toPlan, $invoice, $last];
    }

    /**
     * Move to the tenth day of the term and answer what a test needs of it.
     *
     * @param  Person  $payer  The payer.
     * @param  Membership  $membership  The membership.
     * @param  Plan  $from  Its plan.
     * @param  Plan  $to  The cheaper plan.
     * @param  string  $start  The term's first day.
     * @param  string  $last  Its last day.
     * @param  Invoice  $invoice  The term's invoice.
     * @param  Payment  $payment  The payment that paid it.
     * @return array{payer: Person, membership: Membership, from: Plan, to: Plan, start: string, last: string, today: string, line: InvoiceLine, payment: Payment}
     */
    protected function onTenthDay(Person $payer, Membership $membership, Plan $from, Plan $to, string $start, string $last, Invoice $invoice, Payment $payment): array
    {
        $today = MembershipTermDays::after($start, 10);
        $this->onDay($today);

        return ['payer' => $payer, 'membership' => $membership, 'from' => $from, 'to' => $to, 'start' => $start, 'last' => $last, 'today' => $today, 'line' => $this->stored(InvoiceLine::class)->where('invoice_id', $invoice->id)->sole(), 'payment' => $payment];
    }
}
