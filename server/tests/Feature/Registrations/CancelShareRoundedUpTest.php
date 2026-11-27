<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Enums\Catalogue\Permission;
use App\Models\Events\Event;
use App\Models\Ledger\Credit;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\InvoiceLine;
use App\Models\Ledger\PaymentAllocation;
use App\Models\Ledger\RefundLine;
use App\Models\PaymentReports\RefundOrder;
use App\Models\PaymentReports\RefundOrderLine;
use App\Models\People\Person;
use App\Models\Registrations\Registration;
use App\Services\Ledger\Ledger;
use App\Services\Registrations\RegistrationReader;
use App\Support\EventGround\EventTermsSettings;
use App\Support\Memberships\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * The event's share of a cancel past its deadline is worked once for each payment or credit that paid, on
 * all that source has left of the registration's lines together, rounded up to the minor unit in the
 * member's favor, and divided among the lines so that the parts add up to it (docs/design.md EVT-7,
 * PAY-38): a seat of 25.01 and a materials fee of 10.01 at half give back 17.51, as one line of 35.02 does,
 * whether the person or an admin cancels; the refund order's lines add up to its amount and what is given
 * back of each line adds up to that line of the order. At a share of all, every line goes back whole. A
 * registration paid by a card and by credit gives back each source's own share. Payments; the clock stands
 * still.
 */
final class CancelShareRoundedUpTest extends RegistrationsTestCase
{
    /** The member's price of the seat, in minor units. */
    private const int SEAT = 2501;

    /** The materials fee, in minor units. */
    private const int FEE = 1001;

    /** The share a cancel past the deadline gives back, in whole percent. */
    private const int SHARE = 50;

    public function test_a_seat_and_a_fee_at_half_give_back_the_share_of_both_together_rounded_up(): void
    {
        $this->settings->set(EventTermsSettings::REFUND_AFTER_DEADLINE, self::SHARE);
        $person = $this->member();
        $registration = $this->registrations->registered($this->soonWithFee(self::SEAT, self::FEE), $person)->registrations[0];
        $this->work();
        [, $as] = $this->signedIn(person: $person);

        $this->cancel($registration, $as)->assertStatus(200)->assertJsonPath('givenBack.amount', 1751)->assertJsonPath('heldAsCredit', null);

        $this->assertOrderAddsUp($person, 1751, [self::SEAT, self::FEE]);
    }

    public function test_one_line_of_the_same_total_gives_back_the_same(): void
    {
        $this->settings->set(EventTermsSettings::REFUND_AFTER_DEADLINE, self::SHARE);
        $person = $this->member();
        $registration = $this->registrations->registered($this->soonWithFee(self::SEAT + self::FEE, 0), $person)->registrations[0];
        $this->work();
        [, $as] = $this->signedIn(person: $person);

        $this->cancel($registration, $as)->assertStatus(200)->assertJsonPath('givenBack.amount', 1751);

        $this->assertOrderAddsUp($person, 1751, [self::SEAT + self::FEE]);
    }

    public function test_an_admins_cancel_past_the_deadline_gives_back_the_same_share(): void
    {
        $this->settings->set(EventTermsSettings::REFUND_AFTER_DEADLINE, self::SHARE);
        $person = $this->member();
        $registration = $this->registrations->registered($this->soonWithFee(self::SEAT, self::FEE), $person)->registrations[0];
        $this->work();
        [, $admin] = $this->signedIn([Permission::EventsEventRegistrationCancel, Permission::MembersPersonView]);

        $this->cancel($registration, $admin)->assertStatus(200);

        $this->assertOrderAddsUp($person, 1751, [self::SEAT, self::FEE]);
    }

    public function test_a_share_of_all_gives_back_every_line_whole(): void
    {
        $this->settings->set(EventTermsSettings::REFUND_AFTER_DEADLINE, 100);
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
        $this->settings->set(EventTermsSettings::REFUND_AFTER_DEADLINE, self::SHARE);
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
        return $this->callOperationFromRead('POST', '/api/v1/eventRegistrations/'.$registration->public_id.'/cancel', [], $as);
    }

    /**
     * A class for everyone with a member's price and a materials fee that starts in ten hours, past its
     * cancel deadline.
     *
     * @param  int  $seat  The member's price, in minor units.
     * @param  int  $fee  The materials fee, in minor units; nothing for none.
     */
    private function soonWithFee(int $seat, int $fee): Event
    {
        $course = $this->ground->twoPriceCourse($this->money($seat), $this->money($seat), $this->money($fee));

        return $this->events->twoPriceClass($this->ground->area(), $this->category, $course, CarbonImmutable::now()->addHours(10)->startOfHour()->toDateTimeImmutable());
    }

    /**
     * A member registered for an event by an admin, owing its invoice, which spends their credit first.
     *
     * @param  Event  $event  The event, with a price.
     * @param  Person  $person  Who is registered.
     */
    private function owingRegistration(Event $event, Person $person): Registration
    {
        [, $admin] = $this->signedIn([Permission::EventsEventRegistrationCreate, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $this->callOperationFromRead('POST', '/api/v1/events/'.$event->public_id.'/registrations', ['personId' => $person->public_id, 'reason' => 'A sample reason.', 'withoutCharge' => false], [...$admin, 'Idempotency-Key' => 'admin-'.$this->unknownId()->value])
            ->assertStatus(201);

        return $this->stored(Registration::class)->where('event_id', $event->id)->where('person_id', $person->id)->sole();
    }
}
