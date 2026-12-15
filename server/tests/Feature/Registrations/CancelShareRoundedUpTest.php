<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Contracts\Pricing\PriceQuotes;
use App\Enums\Catalogue\Permission;
use App\Enums\Ledger\InvoiceLineType;
use App\Models\Ledger\Credit;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\InvoiceLine;
use App\Models\Ledger\Payment;
use App\Models\Ledger\PaymentAllocation;
use App\Models\Ledger\Refund;
use App\Models\Ledger\RefundLine;
use App\Models\PaymentReports\RefundOrder;
use App\Models\PaymentReports\RefundOrderLine;
use App\Models\People\Person;
use App\Models\Pricing\TaxClass;
use App\Models\Registrations\Registration;
use App\Models\Sessions\Session;
use App\Services\Ledger\Ledger;
use App\Services\Pricing\PricingQuotes;
use App\Services\Pricing\TaxTable;
use App\Services\Registrations\RegistrationReader;
use App\Services\Registrations\Registrations;
use App\Support\Ledger\NewRefund;
use App\Support\Ledger\RefundPart;
use App\Support\Memberships\Money;
use App\Support\Refusal;
use App\Support\Sessions\SessionTermsSettings;
use Carbon\CarbonImmutable;
use Database\Fixtures\PricingFixture;
use Database\Fixtures\RegistrationFixture;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * The session's share of a cancel past its deadline is worked once for each payment or credit that paid, on
 * all that source has left of the registration's lines together, rounded up to the minor unit in the
 * member's favor, and divided among the lines so that the parts add up to it (docs/design.md EVT-7,
 * PAY-38): a seat of 25.01 and a materials fee of 10.01 at half give back 17.51, as one line of 35.02 does,
 * whether the person or an admin cancels; the refund order's lines add up to its amount and what is given
 * back of each line adds up to that line of the order. At a share of all, every line goes back whole. A
 * registration paid by a card and by credit gives back each source's own share. Payments; the clock stands
 * still. The type of line a test puts in a tax class is put back in the class it was in before, so that no
 * test run after it finds a seat taxed.
 */
final class CancelShareRoundedUpTest extends RegistrationsTestCase
{
    /** The member's price of the seat, in minor units. */
    private const int SEAT = 2501;

    /** The materials fee, in minor units. */
    private const int FEE = 1001;

    /** The share a cancel past the deadline gives back, in whole percent. */
    private const int SHARE = 50;

    /** The class a seat was in before the test, if any. */
    private ?TaxClass $seatClass = null;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->seatClass = $this->app->make(TaxTable::class)->typeClasses()[InvoiceLineType::ClassSeat->value] ?? null;
    }

    #[\Override]
    protected function tearDown(): void
    {
        $class = $this->seatClass;
        $this->assertNotInstanceOf(Refusal::class, $this->app->make(TaxTable::class)->putTypeInClass(InvoiceLineType::ClassSeat, $class, $class?->taxed === true ? PricingFixture::ADVICE : null));
        parent::tearDown();
    }

    public function test_a_seat_and_a_fee_at_half_give_back_the_share_of_both_together_rounded_up(): void
    {
        $this->settings->set(SessionTermsSettings::CANCELLATION_FEE_PERCENT, 100 - self::SHARE);
        $person = $this->member();
        $registration = $this->registrations->registered($this->soonWithFee(self::SEAT, self::FEE), $person)->registrations[0];
        $this->work();
        [, $as] = $this->signedIn(person: $person);

        $this->cancel($registration, $as)->assertStatus(200)->assertJsonPath('givenBack.amount', 1751)->assertJsonPath('heldAsCredit', null);

        $this->assertOrderAddsUp($person, 1751, [self::SEAT, self::FEE]);
    }

    public function test_one_line_of_the_same_total_gives_back_the_same(): void
    {
        $this->settings->set(SessionTermsSettings::CANCELLATION_FEE_PERCENT, 100 - self::SHARE);
        $person = $this->member();
        $registration = $this->registrations->registered($this->soonWithFee(self::SEAT + self::FEE, 0), $person)->registrations[0];
        $this->work();
        [, $as] = $this->signedIn(person: $person);

        $this->cancel($registration, $as)->assertStatus(200)->assertJsonPath('givenBack.amount', 1751);

        $this->assertOrderAddsUp($person, 1751, [self::SEAT + self::FEE]);
    }

    public function test_an_admins_cancel_past_the_deadline_gives_back_the_same_share(): void
    {
        $this->settings->set(SessionTermsSettings::CANCELLATION_FEE_PERCENT, 100 - self::SHARE);
        $person = $this->member();
        $registration = $this->registrations->registered($this->soonWithFee(self::SEAT, self::FEE), $person)->registrations[0];
        $this->work();
        [, $admin] = $this->signedIn([Permission::EventsRegistrationCancel, Permission::MembersPersonView]);

        $this->cancel($registration, $admin)->assertStatus(200);

        $this->assertOrderAddsUp($person, 1751, [self::SEAT, self::FEE]);
    }

    public function test_a_share_of_all_gives_back_every_line_whole(): void
    {
        $this->settings->set(SessionTermsSettings::CANCELLATION_FEE_PERCENT, 0);
        $person = $this->member();
        $registration = $this->registrations->registered($this->soonWithFee(self::SEAT, self::FEE), $person)->registrations[0];
        $this->work();
        [, $as] = $this->signedIn(person: $person);

        $this->cancel($registration, $as)->assertStatus(200)->assertJsonPath('givenBack.amount', self::SEAT + self::FEE);

        $this->assertOrderAddsUp($person, self::SEAT + self::FEE, [self::SEAT, self::FEE]);
        $order = $this->stored(RefundOrder::class)->where('person_id', $person->id)->sole();
        $this->assertSame([self::SEAT, self::FEE], $this->stored(RefundOrderLine::class)->where('refund_order_id', $order->id)->orderBy('position')->pluck('amount')->all(), 'Each line whole.');
    }

    public function test_a_registration_paid_by_a_card_and_by_credit_gives_back_each_sources_own_share(): void
    {
        $this->settings->set(SessionTermsSettings::CANCELLATION_FEE_PERCENT, 100 - self::SHARE);
        $person = $this->member();
        $given = DB::transaction(fn (): mixed => $this->app->make(Ledger::class)->giveCredit($person, new Money(1001, self::CURRENCY), 'A sample credit.'));
        $this->assertInstanceOf(Credit::class, $given);
        // The admin's registration spends the credit; the card pays the rest.
        $registration = $this->owingRegistration($this->soonWithFee(self::SEAT, self::FEE), $person);
        [, $as] = $this->signedIn(person: $person);
        $invoice = $this->stored(Invoice::class)->whereKey($registration->invoice_id)->sole();
        $this->payInvoiceFromRead($invoice->public_id, [...$as, 'Idempotency-Key' => 'pay-'.$this->unknownId()->value])->assertStatus(202);
        $this->work();
        $lineKeys = array_map(static fn (InvoiceLine $line): int => $line->id, $this->app->make(RegistrationReader::class)->linesOf($registration));
        $allocations = $this->stored(PaymentAllocation::class)->whereIn('invoice_line_id', $lineKeys)->get();
        $byCard = $allocations->whereNotNull('payment_id')->pluck('amount')->all();
        $byCredit = $allocations->whereNull('payment_id')->whereNotNull('credit_id')->pluck('amount')->all();
        $this->assertSame(self::SEAT + self::FEE - 1001, array_sum($byCard), 'The card paid the rest.');
        $this->assertSame(1001, array_sum($byCredit), 'The credit was spent.');
        $cardBack = intdiv(array_sum($byCard) * self::SHARE + 99, 100);
        $creditBack = intdiv(array_sum($byCredit) * self::SHARE + 99, 100);
        $rounded = static fn (array $parts): int => array_sum(array_map(static fn (int $part): int => intdiv($part * self::SHARE, 100), $parts));

        $this->cancel($registration, $as)->assertStatus(200)->assertJsonPath('givenBack.amount', $cardBack)->assertJsonPath('heldAsCredit.amount', $creditBack);

        $this->assertOrderAddsUp($person, $cardBack, null);
        $this->assertSame($creditBack, (int) $this->stored(Credit::class)->where('payer_person_id', $person->id)->whereNotNull('given_back_of_line_id')->sum('amount'));
        $this->assertLessThanOrEqual($rounded($byCard) + $rounded($byCredit) + 2, $cardBack + $creditBack, 'At most a unit a source above each line rounded down.');
    }

    public function test_equal_lines_give_the_unit_left_over_to_the_line_made_first(): void
    {
        $this->settings->set(SessionTermsSettings::CANCELLATION_FEE_PERCENT, 100 - self::SHARE);
        $person = $this->member();
        $registration = $this->registrations->registered($this->soonWithFee(self::FEE, self::FEE), $person)->registrations[0];
        $this->work();
        [, $as] = $this->signedIn(person: $person);

        $this->cancel($registration, $as)->assertStatus(200)->assertJsonPath('givenBack.amount', self::FEE);

        $order = $this->stored(RefundOrder::class)->where('person_id', $person->id)->sole();
        $this->assertSame([501, 500], $this->stored(RefundOrderLine::class)->where('refund_order_id', $order->id)->orderBy('invoice_line_id')->pluck('amount')->all(), 'Half of 10.01 twice is 5.00 and 5.00, and the unit over goes to the line of the lower row key.');
        $this->assertOrderAddsUp($person, self::FEE, [self::FEE, self::FEE]);
    }

    public function test_a_taxed_seat_refunded_in_part_by_hand_gives_back_its_share_of_what_is_left_its_tax_and_price_adding_up(): void
    {
        $this->settings->set(SessionTermsSettings::CANCELLATION_FEE_PERCENT, 100 - self::SHARE);
        // The price quote of the server, with its tax table, in place of the base's stand-in; 7.5 percent on the seat.
        $this->swap(PriceQuotes::class, $this->app->make(PricingQuotes::class));
        foreach ([Registrations::class, RegistrationFixture::class] as $holdsQuotes) {
            $this->app->forgetInstance($holdsQuotes);
        }
        $this->registrations = $this->app->make(RegistrationFixture::class);
        $this->app->make(PricingFixture::class)->taxClass(['Sample sales tax' => 75000], [InvoiceLineType::ClassSeat]);
        $person = $this->member();
        $registration = $this->registrations->registered($this->soonWithFee(self::SEAT, 0), $person)->registrations[0];
        $this->work();
        $seat = $this->app->make(RegistrationReader::class)->linesOf($registration)[0];
        $paid = $this->stored(PaymentAllocation::class)->where('invoice_line_id', $seat->id)->sole();
        $this->assertSame(self::SEAT + 188, $paid->amount, 'The seat and its tax of 7.5 percent, 1.88, were paid.');
        $payment = $this->stored(Payment::class)->whereKey($paid->payment_id)->sole();
        $byHand = DB::transaction(fn (): mixed => $this->app->make(Ledger::class)->refund(new NewRefund($payment, 'by-hand-'.$this->unknownId()->value, 'A sample part refund.', [new RefundPart($seat, 1001)])));
        $this->assertInstanceOf(Refund::class, $byHand);
        $left = self::SEAT + 188 - 1001;
        [, $as] = $this->signedIn(person: $person);

        $this->cancel($registration, $as)->assertStatus(200)->assertJsonPath('givenBack.amount', intdiv($left * self::SHARE + 99, 100));

        $order = $this->stored(RefundOrder::class)->where('person_id', $person->id)->sole();
        $line = $this->stored(RefundOrderLine::class)->where('refund_order_id', $order->id)->sole();
        $this->assertSame(intdiv($left * self::SHARE + 99, 100), $line->amount, 'The share of what was left of the seat, rounded up.');
        $this->assertLessThanOrEqual($left, $line->amount, 'No more than was left of the seat.');
        $this->work();
        $given = $this->stored(RefundLine::class)->where('invoice_line_id', $seat->id)->where('refund_id', '!=', $byHand->id)->get();
        $this->assertSame($line->amount, (int) $given->sum('amount'), 'Its tax and its price add up to the order\'s line.');
        $this->assertCount(2, $given, 'A row of the tax and a row of the price.');
        $total = self::SEAT + 188;
        $taxBack = intdiv((1001 + $line->amount) * 188 * 2 + $total, 2 * $total);
        $this->assertSame($taxBack, (int) $this->stored(RefundLine::class)->where('invoice_line_id', $seat->id)->whereNotNull('invoice_line_tax_id')->sum('amount'), 'The two refunds give back the tax\'s share of all they gave back, rounded half up.');
    }

    /**
     * The one refund order of a person adds up: its lines to its amount, and what is given back of each
     * line to that line of the order; no line of it gives back more than was paid of it.
     *
     * @param  Person  $person  Whose order.
     * @param  int  $amount  What it gives back in all, in minor units.
     * @param  ?list<int>  $paid  What was paid of each line, in order; null to leave that unchecked.
     */
    private function assertOrderAddsUp(Person $person, int $amount, ?array $paid): void
    {
        $order = $this->stored(RefundOrder::class)->where('person_id', $person->id)->sole();
        $this->assertSame($amount, $order->amount);
        $lines = $this->stored(RefundOrderLine::class)->where('refund_order_id', $order->id)->orderBy('position')->get();
        $this->assertSame($amount, (int) $lines->sum('amount'), 'The order\'s lines add up to its amount.');
        $this->work();
        foreach ($lines as $position => $line) {
            $given = (int) $this->stored(RefundLine::class)->where('invoice_line_id', $line->invoice_line_id)->sum('amount');
            $this->assertSame($line->amount, $given, 'What is given back of a line, its tax and price, adds up to it.');
            if ($paid !== null) {
                $this->assertLessThanOrEqual($paid[$position], $line->amount);
            }
        }
    }

    /**
     * Cancel a registration through the operation.
     *
     * @param  Registration  $registration  The registration.
     * @param  array<string, string>  $as  Who calls.
     * @return TestResponse<Response>
     */
    private function cancel(Registration $registration, array $as): TestResponse
    {
        return $this->callOperationFromRead('POST', '/api/v1/registrations/'.$registration->public_id.'/cancel', [], $as);
    }

    /**
     * A class for everyone with a member's price and a materials fee that starts in ten hours, past its
     * cancel deadline.
     *
     * @param  int  $seat  The member's price, in minor units.
     * @param  int  $fee  The materials fee, in minor units; nothing for none.
     */
    private function soonWithFee(int $seat, int $fee): Session
    {
        $program = $this->ground->twoPriceProgram($this->money($seat), $this->money($seat), $this->money($fee));

        return $this->sessions->twoPriceClass($this->ground->area(), $this->category, $program, CarbonImmutable::now()->addHours(10)->startOfHour()->toDateTimeImmutable());
    }

    /**
     * A member registered for a session by an admin, owing its invoice, which spends their credit first.
     *
     * @param  Session  $session  The session, with a price.
     * @param  Person  $person  Who is registered.
     */
    private function owingRegistration(Session $session, Person $person): Registration
    {
        [, $admin] = $this->signedIn([Permission::EventsRegistrationCreate, Permission::MembersPersonView, Permission::MembersPersonPhotoView]);
        $this->callOperationFromRead('POST', '/api/v1/sessions/'.$session->public_id.'/registrations', ['personId' => $person->public_id, 'reason' => 'A sample reason.', 'withoutCharge' => false], [...$admin, 'Idempotency-Key' => 'admin-'.$this->unknownId()->value])
            ->assertStatus(201);

        return $this->stored(Registration::class)->where('session_id', $session->id)->where('person_id', $person->id)->sole();
    }
}
