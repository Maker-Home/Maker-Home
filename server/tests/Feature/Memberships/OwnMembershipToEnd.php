<?php

declare(strict_types=1);

namespace Tests\Feature\Memberships;

use App\Contracts\Memberships\MembershipRepository;
use App\Contracts\People\SignInAddressRepository;
use App\Contracts\SignIn\SinglePurposeLinkRepository;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Ledger\LedgerExternalMethod;
use App\Enums\Ledger\LedgerInvoiceType;
use App\Enums\Memberships\PlanTerm;
use App\Enums\Payments\PaymentsChargeState;
use App\Enums\SignIn\SinglePurposeLinkType;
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
use App\Support\Ledger\DueItem;
use App\Support\Ledger\LineTax;
use App\Support\Ledger\LineTerm;
use App\Support\Ledger\NewInvoice;
use App\Support\Ledger\PriceAdjustment;
use App\Support\Ledger\PricedLine;
use App\Support\Memberships\Money;
use App\Support\Memberships\NewMembership;
use App\Support\Memberships\NewPlan;
use App\Support\Pricing\Millionths;
use App\Support\Refusal;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Billing\BillingTestCase;
use Tests\Feature\Billing\MembershipTermDays;

/**
 * A person who pays for a membership of their own, its first term paid here as a test asks, invited to another
 * payer's family plan at the address they sign in with (docs/design.md MEM-2, PAY-38): what the tests of
 * ending it as they accept start from, with the unused part worked out as PAY-38 says, and the invitation's
 * read and answer by its link.
 *
 * @phpstan-require-extends BillingTestCase
 */
trait OwnMembershipToEnd
{
    /**
     * A person who pays for a membership of their own, its first term raised from a billing day and paid as
     * asked, some days into the term.
     *
     * @param  int  $price  The plan's price.
     * @param  PlanTerm  $length  Monthly or yearly.
     * @param  list<LineTax>  $taxes  The taxes on the term.
     * @param  string  $paidBy  `card` through the fake plugin, `hand` as cash an admin recorded, or `none`.
     * @param  int  $codeOff  What a code took off the term's price.
     * @param  string  $refunds  How a refund of the card's charge ends at the company.
     * @param  int  $days  How many days into the term it is.
     * @param  int  $creditFirst  What of the term the person's own credit, given them before, paid first.
     * @param  int  $lineOff  What a line that gives back, on the term's invoice, paid of the term.
     * @return array{person: Person, membership: Membership, plan: Plan, line: InvoiceLine, payment: ?Payment, start: string, last: string, today: string}
     */
    protected function ownTerm(int $price = 2500, PlanTerm $length = PlanTerm::Monthly, array $taxes = [], string $paidBy = 'card', int $codeOff = 0, string $refunds = 'succeeded', int $days = 10, int $creditFirst = 0, int $lineOff = 0): array
    {
        $start = $this->billingToday();
        $person = $this->payer(null);
        $this->savedFake($person, $this->plugin);
        $plan = $this->app->make(PlanService::class)->create(new NewPlan(
            name: 'Own Plan '.$this->ids->next()->value,
            price: new Money($price, self::CURRENCY),
            term: $length,
            peopleCovered: 1,
            gracePeriodSeconds: 7 * Plan::SECONDS_A_DAY,
            needsApproval: false,
            publicCanBuy: true,
        ));
        $this->assertInstanceOf(Plan::class, $plan);
        $last = $length === PlanTerm::Monthly ? MembershipTermDays::lastOf(new BillingDay($start), $start) : MembershipTermDays::lastOfYear(new BillingDay($start), $start);
        $membership = $this->app->make(MembershipRepository::class)->create(new NewMembership($person, $plan));
        $this->assertInstanceOf(Membership::class, $membership);
        $code = $codeOff > 0 ? [new PriceAdjustment(new Money(-$codeOff, self::CURRENCY), 'A sample code.', 'sampleRule')] : [];
        $givesBack = $lineOff > 0 ? [new PricedLine(new DueItem(InvoiceLineType::PlanChangeCredit, $membership->public_id, 'Unused days', new Money(-$lineOff, self::CURRENCY)))] : [];
        if ($creditFirst > 0) {
            $this->assertInstanceOf(Credit::class, $this->ledger()->giveCredit($person, new Money($creditFirst, self::CURRENCY), 'Given before.'));
        }
        $invoice = $this->ledger()->raise(new NewInvoice($person, LedgerInvoiceType::Joining, [
            new PricedLine(new DueItem(InvoiceLineType::MembershipTerm, $membership->public_id, 'First term', new Money($price, self::CURRENCY), new LineTerm($start, $last)), $code, $taxes),
            ...$givesBack,
        ], $start));
        $this->assertInstanceOf(Invoice::class, $invoice);
        if ($creditFirst > 0) {
            $this->assertSame($creditFirst, $this->ledger()->spendCredit($invoice));
        }
        $payment = null;
        if ($paidBy === 'card') {
            $charge = $this->payments->charge($invoice);
            $this->provider->refundsEnd[$charge->public_id] = $refunds;
            $this->work();
            $this->assertSame(PaymentsChargeState::Succeeded, $this->stored(Charge::class)->whereKey($charge->id)->sole()->state);
            $payment = $this->stored(Payment::class)->where('reference', $charge->public_id)->sole();
        } elseif ($paidBy === 'hand') {
            $payment = $this->ledger()->recordExternalPayment($invoice, new Money($price - $codeOff - $lineOff - $creditFirst, self::CURRENCY), LedgerExternalMethod::Cash, $start, null, ActedBy::system());
            $this->assertInstanceOf(Payment::class, $payment);
        }
        $today = MembershipTermDays::after($start, $days);
        $this->onDay($today);

        return ['person' => $person, 'membership' => $membership, 'plan' => $plan, 'line' => $this->stored(InvoiceLine::class)->where('invoice_id', $invoice->id)->where('type', InvoiceLineType::MembershipTerm->value)->sole(), 'payment' => $payment, 'start' => $start, 'last' => $last, 'today' => $today];
    }

    /**
     * What is left of a term from today, worked out here as PAY-38 says: the price before tax times the
     * share of the term's days still to come, rounded up, with the tax on that, rounded half up.
     *
     * @param  array{start: string, last: string, today: string}  $own  The term.
     * @param  int  $beforeTax  What the term's line stands at before tax.
     * @param  int  $rate  The tax rate, in millionths.
     */
    protected function unusedOf(array $own, int $beforeTax, int $rate): int
    {
        $days = (int) (new \DateTimeImmutable($own['start']))->diff(new \DateTimeImmutable($own['last']))->days + 1;
        $left = (int) (new \DateTimeImmutable($own['today']))->diff(new \DateTimeImmutable($own['last']))->days + 1;
        $part = intdiv($beforeTax * $left + $days - 1, $days);

        return $part + Millionths::shareOf(new Money($part, self::CURRENCY), $rate)->amount;
    }

    /**
     * Invite a person to another payer's family plan at an address they sign in with, and exchange the
     * invitation's link for its token.
     *
     * @param  Person  $person  The person invited.
     * @return array{id: string, link: array<string, string>, payer: Person, as: array<string, string>, family: Membership, person: Person}
     */
    protected function invited(Person $person): array
    {
        $signIns = $this->app->make(SignInAddressRepository::class);
        $email = $signIns->findForPerson($person)?->value;
        if ($email === null) {
            $email = 'invited-'.strtolower($this->ids->next()->value).'@example.org';
            $signIns->setFirstAddress($person, $email);
        }
        $family = $this->fixture->inGoodStanding($this->fixture->plan(4), $this->people->withSignIn());
        $payer = $this->stored(Person::class)->whereKey($family->person_id)->sole();
        [, $as] = $this->signedIn(person: $payer);
        $added = $this->callOperationFromRead('POST', '/api/v1/memberships/'.$family->public_id.'/people', ['legalName' => 'Robin Example', 'ageBand' => 18, 'email' => $email], $as)->assertStatus(200);
        $id = (string) $added->json('invitations.0.id');

        return ['id' => $id, 'link' => $this->linkOf($id), 'payer' => $payer, 'as' => $as, 'family' => $family, 'person' => $person];
    }

    /**
     * The headers of an invitation's link's token, exchanged through the operation now.
     *
     * @param  string  $id  The invitation's public id.
     * @return array<string, string>
     */
    protected function linkOf(string $id): array
    {
        $secret = $this->app->make(SinglePurposeLinkRepository::class)->issue(SinglePurposeLinkType::MembershipInvitation, $id);
        if ($secret instanceof Refusal) {
            $this->fail('The link was refused: '.$secret->devMessage);
        }

        return ['Authorization' => 'Bearer '.$this->callOperationFromRead('POST', '/api/v1/linkSessions', ['secret' => $secret])->assertStatus(201)->json('token')];
    }

    /**
     * Read the invitation by its link.
     *
     * @param  array{id: string, link: array<string, string>}  $invited  The invitation.
     * @return TestResponse<Response>
     */
    protected function read(array $invited): TestResponse
    {
        return $this->callOperation('GET', '/api/v1/membershipInvitations/'.$invited['id'], headers: $invited['link']);
    }

    /**
     * Accept the invitation by its link with the person's date of birth and a refund.
     *
     * @param  array{id: string, link: array<string, string>, person: Person}  $invited  The invitation.
     * @param  ?int  $refund  The refund sent; null for none.
     * @return TestResponse<Response>
     */
    protected function accept(array $invited, ?int $refund): TestResponse
    {
        $body = ['dateOfBirth' => (string) $invited['person']->date_of_birth];

        return $this->callOperationFromRead('POST', '/api/v1/membershipInvitations/'.$invited['id'].'/accept', $refund === null ? $body : [...$body, 'refundAmount' => ['amount' => $refund, 'currency' => self::CURRENCY]], $invited['link']);
    }

    /**
     * Decline the invitation by its link, sending a body.
     *
     * @param  array{id: string, link: array<string, string>}  $invited  The invitation.
     * @param  ?array<string, mixed>  $body  The body sent; null for none.
     * @return TestResponse<Response>
     */
    protected function decline(array $invited, ?array $body = null): TestResponse
    {
        return $this->callOperationFromRead('POST', '/api/v1/membershipInvitations/'.$invited['id'].'/decline', $body, $invited['link']);
    }

    /**
     * The payment that paid a term, which one paid by card or by hand has.
     *
     * @param  array{payment: ?Payment}  $own  The term.
     */
    protected function paymentOf(array $own): Payment
    {
        $this->assertInstanceOf(Payment::class, $own['payment']);

        return $own['payment'];
    }
}
