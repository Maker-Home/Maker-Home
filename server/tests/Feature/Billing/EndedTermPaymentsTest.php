<?php

declare(strict_types=1);

namespace Tests\Feature\Billing;

use App\Contracts\Memberships\Memberships;
use App\Enums\Catalogue\Permission;
use App\Enums\Items\ItemPriceTerm;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Ledger\LedgerInvoiceType;
use App\Enums\Ledger\LedgerPaymentMethod;
use App\Enums\Payments\PaymentsChargeState;
use App\Enums\Payments\PaymentsDropReason;
use App\Models\Ledger\CreditRelease;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\Payment;
use App\Models\Memberships\Membership;
use App\Models\Payments\Charge;
use App\Models\Payments\ChargeLine;
use App\Models\People\Person;
use App\Services\Billing\EndedTerms;
use App\Services\Billing\MembershipTermPaid;
use App\Services\Items\RecurringItems;
use App\Services\Ledger\LedgerReader;
use App\Services\Ledger\PaidLineHandlers;
use App\Support\ActedBy;
use App\Support\Ledger\DueItem;
use App\Support\Ledger\LineTerm;
use App\Support\Ledger\NewInvoice;
use App\Support\Ledger\NewPayment;
use App\Support\Ledger\PricedLine;
use App\Support\Memberships\Money;
use App\Support\Memberships\NewMembership;
use Database\Fixtures\ItemFixture;
use Database\Fixtures\RecurringItemFixture;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Checkouts\CheckoutsTestCase;

/**
 * A term is paid only while what it is for has not ended (docs/design.md PAY-6, PAY-29): a lapsed
 * member's old invoice is refused by the saved method, at a checkout as it starts and as cash recorded
 * by an admin, each as `termEnded`, and nothing is charged; an invoice with an ended line and a live one
 * is charged for the live one, the ended one left to its void; a checkout begun before the membership lapsed
 * is refused as it completes after; a charge ordered before the lapse and sent after it is dropped unsent; credit the treasurer releases
 * leaves a lapsed membership's line, and a line another system bills, owing; and a membership in good standing, or pending its first term, still pays.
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

        $this->payInvoiceFromRead($invoice->public_id, [...$as, 'Idempotency-Key' => 'pay-'.$this->unknownId()->value])
            ->assertStatus(409)->assertJsonPath('error.code', 'termEnded')
            ->assertJsonPath('error.message', 'What this was for has ended, so it is not paid now. To come back, start a new term.');
        $this->start($invoice, $plugin, $as)->assertStatus(409)->assertJsonPath('error.code', 'termEnded');
        [, $desk] = $this->signedIn([Permission::MoneyPaymentCreate, Permission::MoneyAccountView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $this->callOperationFromRead('POST', '/api/v1/invoices/'.$invoice->public_id.'/payments', ['amount' => ['amount' => 2500, 'currency' => self::CURRENCY], 'method' => 'cash', 'receivedOn' => $this->ledgerRows->day(0)], [...$desk, 'Idempotency-Key' => 'cash-'.$this->unknownId()->value])
            ->assertStatus(409)->assertJsonPath('error.code', 'termEnded');

        $this->work();
        $this->assertSame(0, $this->stored(Charge::class)->where('person_id', $holder->id)->whereNot('state', PaymentsChargeState::Dropped->value)->count(), 'Nothing is charged.');
        $this->assertSame([], $this->company->taken);
        $this->assertSame(0, $this->stored(Payment::class)->where('payer_person_id', $holder->id)->count(), 'Nothing is recorded.');
    }

    public function test_an_expired_tote_with_no_grace_is_not_paid_for_a_schedule_s_term_and_only_a_renewal_s_term_brings_it_back(): void
    {
        $plugin = $this->fakePlugin();
        $holder = $this->people->withSignIn();
        $this->fixture->inGoodStanding(holder: $holder);
        $this->savedFake($holder, $plugin);
        $items = $this->app->make(ItemFixture::class);
        $item = $items->item(monthly: 900, numbered: false);
        DB::transaction(static function () use ($item): void {
            $item->grace_period_seconds = 0;
            $item->save();
        });
        $holdings = $this->app->make(RecurringItemFixture::class);
        $tote = $this->app->make(RecurringItems::class)->switchToHere($holdings->brought($holder, $items->term($item, ItemPriceTerm::Monthly), null, -1));
        $line = fn (): array => [new PricedLine(new DueItem(InvoiceLineType::ItemTerm, $tote->public_id, 'A tote', new Money(900, self::CURRENCY), new LineTerm($this->ledgerRows->day(0), $this->ledgerRows->day(29))))];
        $scheduled = $this->ledger()->raise(new NewInvoice($holder, LedgerInvoiceType::Renewal, $line(), $this->ledgerRows->day(0), originKey: 'renewal:'.$this->unknownId()->value));
        $renewal = $this->ledger()->raise(new NewInvoice($holder, LedgerInvoiceType::PlanChange, $line(), $this->ledgerRows->day(0), originKey: RecurringItems::RENEWAL_ORIGIN_KEY_PREFIX.$this->unknownId()->value));
        $this->assertInstanceOf(Invoice::class, $scheduled);
        $this->assertInstanceOf(Invoice::class, $renewal);
        [, $as] = $this->signedIn(person: $holder);

        $this->payInvoiceFromRead($scheduled->public_id, [...$as, 'Idempotency-Key' => 'pay-'.$this->unknownId()->value])
            ->assertStatus(409)->assertJsonPath('error.code', 'termEnded');
        $this->start($scheduled, $plugin, $as)->assertStatus(409)->assertJsonPath('error.code', 'termEnded');
        [, $desk] = $this->signedIn([Permission::MoneyPaymentCreate, Permission::MoneyAccountView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $this->callOperationFromRead('POST', '/api/v1/invoices/'.$scheduled->public_id.'/payments', ['amount' => ['amount' => 900, 'currency' => self::CURRENCY], 'method' => 'cash', 'receivedOn' => $this->ledgerRows->day(0)], [...$desk, 'Idempotency-Key' => 'cash-'.$this->unknownId()->value])
            ->assertStatus(409)->assertJsonPath('error.code', 'termEnded');
        $ended = $this->app->make(EndedTerms::class);
        $this->assertTrue($ended->hasEndedForGood($this->linesOf($scheduled)[0]), 'A schedule\'s term of an expired tote is voided, though it begins after the tote\'s last paid day.');
        $this->assertFalse($ended->hasEnded($this->linesOf($renewal)[0]), 'A renewal\'s term, raised on the day it begins, brings it back.');

        $this->travelTo(now()->addDay());
        $this->assertFalse($ended->hasEnded($this->linesOf($renewal)[0]), 'Still paid when its charge is sent the next day.');
        $this->assertSame(0, $this->stored(Payment::class)->where('payer_person_id', $holder->id)->count(), 'Nothing is recorded for the schedule\'s term.');
    }

    public function test_an_invoice_with_a_lapsed_membership_s_line_and_a_live_tote_s_line_is_charged_for_the_tote_alone(): void
    {
        $plugin = $this->fakePlugin();
        $membership = $this->fixture->lapsed();
        $holder = $this->holderOf($membership);
        $this->savedFake($holder, $plugin);
        $tote = $this->app->make(RecurringItemFixture::class)->given($holder, $this->app->make(ItemFixture::class)->term($this->app->make(ItemFixture::class)->item(monthly: 900, numbered: false), ItemPriceTerm::Monthly), $this->people->person());
        $invoice = $this->ledger()->raise(new NewInvoice($holder, LedgerInvoiceType::Renewal, [
            new PricedLine(new DueItem(InvoiceLineType::MembershipTerm, $membership->public_id, 'A term', new Money(2500, self::CURRENCY), new LineTerm($this->ledgerRows->day(-29), $this->ledgerRows->day(0)))),
            new PricedLine(new DueItem(InvoiceLineType::ItemTerm, $tote->public_id, 'A tote', new Money(900, self::CURRENCY), new LineTerm($this->ledgerRows->day(0), $this->ledgerRows->day(29)))),
        ], $this->ledgerRows->day(-29)));
        $this->assertInstanceOf(Invoice::class, $invoice);
        [$termLine, $toteLine] = $this->linesOf($invoice);
        [, $as] = $this->signedIn(person: $holder);

        $charged = $this->payInvoiceFromRead($invoice->public_id, [...$as, 'Idempotency-Key' => 'pay-'.$this->unknownId()->value])
            ->assertStatus(202)->assertJsonPath('charge.amount.amount', 900);
        $charge = $this->stored(Charge::class)->where('public_id', $charged->json('charge.id'))->sole();
        $this->assertSame([$toteLine->id], $this->stored(ChargeLine::class)->where('charge_id', $charge->id)->pluck('invoice_line_id')->all(), 'The ended line is left out of the charge.');

        $this->work();

        $this->assertSame(PaymentsChargeState::Succeeded, $this->stored(Charge::class)->whereKey($charge->id)->sole()->state);
        $figures = $this->app->make(LedgerReader::class)->figures([$termLine->id, $toteLine->id]);
        $this->assertSame([2500, 0], [$figures[$termLine->id]->owed(), $figures[$toteLine->id]->owed()], 'The tote is paid; the ended term waits for its void.');
        $this->payInvoiceFromRead($invoice->public_id, [...$as, 'Idempotency-Key' => 'again-'.$this->unknownId()->value])
            ->assertStatus(409)->assertJsonPath('error.code', 'termEnded');
    }

    public function test_credit_released_leaves_a_lapsed_membership_s_line_owing_and_pays_a_live_one(): void
    {
        $membership = $this->fixture->lapsed();
        $holder = $this->holderOf($membership);
        $tote = $this->app->make(RecurringItemFixture::class)->given($holder, $this->app->make(ItemFixture::class)->term($this->app->make(ItemFixture::class)->item(monthly: 900, numbered: false), ItemPriceTerm::Monthly), $this->people->person());
        $invoice = $this->ledger()->raise(new NewInvoice($holder, LedgerInvoiceType::Renewal, [
            new PricedLine(new DueItem(InvoiceLineType::MembershipTerm, $membership->public_id, 'A term', new Money(2500, self::CURRENCY), new LineTerm($this->ledgerRows->day(-29), $this->ledgerRows->day(0)))),
            new PricedLine(new DueItem(InvoiceLineType::ItemTerm, $tote->public_id, 'A tote', new Money(900, self::CURRENCY), new LineTerm($this->ledgerRows->day(0), $this->ledgerRows->day(29)))),
        ], $this->ledgerRows->day(-29)));
        $this->assertInstanceOf(Invoice::class, $invoice);
        [$termLine, $toteLine] = $this->linesOf($invoice);

        $this->released($holder, 3000);

        $reader = $this->app->make(LedgerReader::class);
        $figures = $reader->figures([$termLine->id, $toteLine->id]);
        $this->assertSame([2500, 0, 2100], [$figures[$termLine->id]->owed(), $figures[$toteLine->id]->owed(), $reader->spendableTotal($holder)], 'The ended term is left to its void, the live tote is paid, and the rest stays to spend.');
    }

    public function test_credit_released_leaves_a_line_another_system_bills_owing(): void
    {
        $holder = $this->people->person();
        $items = $this->app->make(ItemFixture::class);
        $item = $items->item(monthly: 900, numbered: false);
        $tote = $this->app->make(RecurringItemFixture::class)->brought($holder, $items->term($item, ItemPriceTerm::Monthly), null);
        $invoice = $this->ledger()->raise(new NewInvoice($holder, LedgerInvoiceType::Renewal, [
            new PricedLine(new DueItem(InvoiceLineType::ItemTerm, $tote->public_id, 'A tote', new Money(900, self::CURRENCY), new LineTerm($this->ledgerRows->day(0), $this->ledgerRows->day(29)))),
        ], $this->ledgerRows->day(0)));
        $this->assertInstanceOf(Invoice::class, $invoice);

        $this->released($holder, 1000);

        $reader = $this->app->make(LedgerReader::class);
        $this->assertSame([900, 1000], [$reader->view($invoice)->owed(), $reader->spendableTotal($holder)], 'The source still bills the tote, so the credit stays to spend.');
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

    public function test_a_members_personal_token_pays_their_invoice_with_one_charge_made_under_the_token(): void
    {
        $plugin = $this->fakePlugin();
        $good = $this->fixture->inGoodStanding();
        $holder = $this->holderOf($good);
        $this->savedFake($holder, $plugin);
        [, $token, $tokenId] = $this->signedInWithPersonalToken(person: $holder);
        $invoice = $this->termInvoice($holder, $good, -10, 20);
        $headers = [...$token, 'Idempotency-Key' => 'pay-'.$this->unknownId()->value];

        $charged = $this->payInvoiceFromRead($invoice->public_id, $headers)->assertStatus(202);
        $this->payInvoiceFromRead($invoice->public_id, $headers)->assertStatus(202)->assertJsonPath('charge.id', $charged->json('charge.id'));

        $this->assertSame(1, $this->stored(Charge::class)->where('person_id', $holder->id)->count());
        $this->assertSame([$tokenId], $this->madeInSessions((string) $charged->json('charge.id')));
        $this->work();
        $this->assertSame(PaymentsChargeState::Succeeded, $this->stored(Charge::class)->where('public_id', $charged->json('charge.id'))->sole()->state);
    }

    public function test_a_member_in_good_standing_and_a_membership_pending_its_first_term_still_pay(): void
    {
        $plugin = $this->fakePlugin();
        $good = $this->fixture->inGoodStanding();
        $holder = $this->holderOf($good);
        $this->savedFake($holder, $plugin);
        [, $as] = $this->signedIn(person: $holder);
        $this->payInvoiceFromRead($this->termInvoice($holder, $good, -10, 20)->public_id, [...$as, 'Idempotency-Key' => 'pay-'.$this->unknownId()->value])->assertStatus(202);

        $joiner = $this->people->person();
        $this->savedFake($joiner, $plugin);
        $pending = $this->app->make(Memberships::class)->open(new NewMembership($joiner, $this->fixture->plan()));
        $this->assertInstanceOf(Membership::class, $pending);
        [, $joining] = $this->signedIn(person: $joiner);
        $this->payInvoiceFromRead($this->termInvoice($joiner, $pending, -2, 27)->public_id, [...$joining, 'Idempotency-Key' => 'pay-'.$this->unknownId()->value])->assertStatus(202);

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
     * Keep a payment of the payer's whole as credit awaiting a decision, and release it, as the treasurer does.
     *
     * @param  Person  $payer  The payer.
     * @param  int  $amount  How much, in minor units.
     */
    private function released(Person $payer, int $amount): void
    {
        $payment = $this->ledger()->recordAwaitingDecision(new NewPayment($payer, new Money($amount, self::CURRENCY), LedgerPaymentMethod::Cash, 'outside.'.$this->unknownId()->value, $this->ledgerRows->day(0), []), 'What it paid for could not be given.');
        $this->assertInstanceOf(Payment::class, $payment);
        $this->assertInstanceOf(CreditRelease::class, $this->ledger()->releaseCredit($payment, 'The payer may spend it.', ActedBy::person($this->people->person())));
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
