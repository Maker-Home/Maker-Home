<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Contracts\Access\AccessRegistrations;
use App\Contracts\Capabilities\PaymentReport;
use App\Contracts\Capabilities\PaymentReports;
use App\Enums\Access\AccessCredentialType;
use App\Enums\Access\AccessReason;
use App\Enums\Integrations\PaymentDisputeState;
use App\Enums\Integrations\PaymentReportType;
use App\Enums\Ledger\LedgerAdjustmentType;
use App\Enums\PaymentReports\PaymentReportsRefundState;
use App\Models\Areas\Area;
use App\Models\Events\Event;
use App\Models\Ledger\Credit;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\InvoiceAdjustment;
use App\Models\Ledger\InvoiceLine;
use App\Models\Ledger\Payment;
use App\Models\PaymentReports\RefundOrder;
use App\Models\Payments\Charge;
use App\Models\People\Person;
use App\Models\Registrations\ClassPass;
use App\Models\Registrations\Registration;
use App\Services\Access\AccessDecision;
use App\Services\Events\EventBook;
use App\Services\Ledger\Ledger;
use App\Services\PaymentReports\RefundOrders;
use App\Services\Registrations\ClassPasses;
use App\Services\Registrations\RegistrationAddressConfirmations;
use App\Services\Registrations\RegistrationReader;
use App\Services\Registrations\Registrations;
use App\Support\Access\AccessAnswer;
use App\Support\Access\AccessQuestion;
use App\Support\Access\RegistrationAccess;
use App\Support\ActedBy;
use App\Support\EventGround\EventAccess;
use App\Support\Events\SeatsTaken;
use App\Support\Memberships\Money;
use App\Support\Refusal;
use Database\Fixtures\PersonFixture;
use Database\Fixtures\RegistrationFixture;
use Database\Fixtures\SignedAgreementFixture;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;

/**
 * A registration refunded whole lets nobody in (docs/design.md EVT-35, EVT-36, ACC-2, P5, P6): a seat
 * bought and paid at the test's plugin, refunded through an order on its payment, lets its pass and its
 * person's badge in while the refund is on its way, and neither once it succeeded; a part refund stops
 * nothing, and so does a refund that failed; a dispute lost counts as a refund; a seat voided whole into
 * credit, whether a payment or credit paid it, is given back as well, and a seat waived or free never is;
 * two seats on one payment are each worked out by their own lines; the registration stays confirmed and
 * its seat taken; and the registrations' reader works out whether each is refunded in the same number of
 * statements, pinned, for one registration and for three. The clock is stopped.
 */
final class RefundedRegistrationAccessTest extends EventPurchasesTestCase
{
    /** The price of a nonmember's seat, in minor units. */
    private const int PRICE = 4000;

    /**
     * The statements a person's registrations near a moment are read in, refunds worked out among them:
     * the registrations, their events, the areas and the tools the events open, their meetings, the areas each meeting names, the
     * registrations' lines and what each line comes to, who teaches the classes in two, and the check-ins.
     */
    private const int STATEMENTS = 11;

    /** @var list<string> The statements the test has seen, as they were sent. */
    private array $statements = [];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeSecond();
        DB::listen(function (QueryExecuted $query): void {
            $this->statements[] = $query->sql;
        });
    }

    public function test_a_whole_refund_on_the_payment_stops_the_pass_and_the_badge_once_it_succeeded_and_the_seat_stays(): void
    {
        [$event, $registration, $person, $place] = $this->boughtSeat();
        $admin = $this->app->make(PersonFixture::class)->person();
        $seats = $this->app->make(SeatsTaken::class)->of([$event->id]);
        $this->assertTrue($this->askPass($registration, $person, $place)->allowed);
        $this->assertTrue($this->askBadge($person, $place)->allowed);

        $order = $this->app->make(RefundOrders::class)->order($this->paymentOf($registration), new Money(self::PRICE, $registration->price_currency), null, 'Given back in full.', ActedBy::person($admin));
        $this->assertInstanceOf(RefundOrder::class, $order);
        $this->assertInstanceOf(RefundOrder::class, $this->app->make(RefundOrders::class)->confirm($order, ActedBy::person($admin)));

        $this->assertFalse($this->read($registration)->refunded, 'A refund on its way is not on the ledger.');
        $this->assertTrue($this->askPass($registration, $person, $place)->allowed, 'Confirmed and not yet gone back, it stops nothing.');
        $this->assertTrue($this->askBadge($person, $place)->allowed);

        $this->work();

        $this->assertSame(PaymentReportsRefundState::Succeeded, $this->stored(RefundOrder::class)->whereKey($order->id)->sole()->state);
        $this->assertTrue($this->read($registration)->refunded);
        $this->assertEquals(AccessAnswer::registrationRefunded(), $this->askPass($registration, $person, $place), 'Everything paid went back.');
        $this->assertSame([AccessReason::NoMembership], $this->askBadge($person, $place)->reasons, 'The badge is left with the membership\'s reason.');
        $kept = $this->stored(Registration::class)->whereKey($registration->id)->sole();
        $this->assertSame([true, null], [$kept->confirmed_at !== null, $kept->canceled_at], 'It stays confirmed until an admin cancels it.');
        $this->assertSame($seats, $this->app->make(SeatsTaken::class)->of([$event->id]), 'Its seat stays taken.');
    }

    public function test_a_part_refund_on_the_payment_lets_the_pass_and_the_badge_in(): void
    {
        [, $registration, $person, $place] = $this->boughtSeat();
        $admin = $this->app->make(PersonFixture::class)->person();
        $order = $this->app->make(RefundOrders::class)->order($this->paymentOf($registration), new Money(self::PRICE - 1, $registration->price_currency), null, 'Given back in part.', ActedBy::person($admin));
        $this->assertInstanceOf(RefundOrder::class, $order);
        $this->assertInstanceOf(RefundOrder::class, $this->app->make(RefundOrders::class)->confirm($order, ActedBy::person($admin)));
        $this->work();

        $this->assertSame(PaymentReportsRefundState::Succeeded, $this->stored(RefundOrder::class)->whereKey($order->id)->sole()->state);
        $this->assertFalse($this->read($registration)->refunded);
        $this->assertTrue($this->askPass($registration, $person, $place)->allowed, 'Short of the whole by the least amount, it stops nothing.');
        $this->assertTrue($this->askBadge($person, $place)->allowed);
    }

    public function test_a_free_registration_is_never_refunded(): void
    {
        [, $registration, $person, $place] = $this->boughtSeat(0);

        $this->assertFalse($this->read($registration)->refunded);
        $this->assertTrue($this->askPass($registration, $person, $place)->allowed);
    }

    public function test_a_paid_seat_voided_whole_into_credit_stops_the_pass(): void
    {
        [, $registration, $person, $place] = $this->boughtSeat();
        $this->assertTrue($this->askPass($registration, $person, $place)->allowed);

        $this->voidSeat($registration);

        $this->assertTrue($this->read($registration)->refunded, 'What paid it went back as credit.');
        $this->assertEquals(AccessAnswer::registrationRefunded(), $this->askPass($registration, $person, $place));
    }

    public function test_a_seat_paid_by_credit_and_voided_whole_stops_the_pass(): void
    {
        $person = $this->app->make(PersonFixture::class)->person();
        $this->assertInstanceOf(Credit::class, $this->app->make(Ledger::class)->giveCredit($person, new Money(self::PRICE, $this->currency()), 'A sample credit.'));
        [$registration, $place] = $this->adminSeat($person);
        $invoice = $this->stored(Invoice::class)->whereKey($registration->invoice_id)->sole();
        $this->assertInstanceOf(Invoice::class, $invoice);
        if ($registration->confirmed_at === null) {
            $this->assertSame(self::PRICE, DB::transaction(fn (): int|Refusal => $this->app->make(Ledger::class)->spendCredit($invoice)));
        }
        $registration = $this->confirmedWithPass($registration);
        $this->assertTrue($this->askPass($registration, $person, $place)->allowed, 'Paid by credit, it lets in.');

        $this->voidSeat($registration);

        $this->assertTrue($this->read($registration)->refunded);
        $this->assertEquals(AccessAnswer::registrationRefunded(), $this->askPass($registration, $person, $place));
    }

    public function test_a_seat_waived_whole_is_never_refunded(): void
    {
        $person = $this->app->make(PersonFixture::class)->person();
        [$registration, $place] = $this->adminSeat($person);
        $invoice = $this->stored(Invoice::class)->whereKey($registration->invoice_id)->sole();
        $this->assertInstanceOf(Invoice::class, $invoice);
        $this->assertInstanceOf(InvoiceAdjustment::class, DB::transaction(fn (): InvoiceAdjustment|Refusal => $this->app->make(Ledger::class)->adjust($invoice, $this->seatLine($registration), LedgerAdjustmentType::Waive, self::PRICE, 'Waived.', ActedBy::person($this->app->make(PersonFixture::class)->person()))));
        $registration = $this->confirmedWithPass($registration);

        $this->assertFalse($this->read($registration)->refunded, 'Nothing was paid, so nothing went back.');
        $this->assertTrue($this->askPass($registration, $person, $place)->allowed);
    }

    public function test_two_seats_on_one_payment_are_each_worked_out_by_their_own_lines(): void
    {
        $event = $this->openClass(seats: 5, nonmember: self::PRICE, member: 0);
        $born = new \DateTimeImmutable('today');
        $started = $this->buy($event, $this->nonmember(['dateOfBirth' => $born->modify('-40 years')->format('Y-m-d'), 'children' => [['name' => 'Sample Child', 'dateOfBirth' => $born->modify('-10 years')->format('Y-m-d')]]]))->assertStatus(201);
        $id = (string) $started->json('purchase.id');
        $this->pay($id, (string) $started->json('secret'));
        [$parent, $child] = array_values($this->stored(Registration::class)->where('purchase_id', $this->purchase($id)->id)->orderBy('id')->get()->all());
        $this->assertInstanceOf(Registration::class, $parent);
        $this->assertInstanceOf(Registration::class, $child);
        $this->assertSame($this->paymentOf($parent)->id, $this->paymentOf($child)->id, 'One payment paid both.');
        $admin = $this->app->make(PersonFixture::class)->person();
        $line = $this->seatLine($child);
        $order = $this->app->make(RefundOrders::class)->order($this->paymentOf($child), new Money(self::PRICE, $child->price_currency), [['lineId' => $line->public_id, 'amount' => self::PRICE]], 'The child\'s seat given back.', ActedBy::person($admin));
        $this->assertInstanceOf(RefundOrder::class, $order);
        $this->assertInstanceOf(RefundOrder::class, $this->app->make(RefundOrders::class)->confirm($order, ActedBy::person($admin)));
        $this->work();

        $this->assertSame(PaymentReportsRefundState::Succeeded, $this->stored(RefundOrder::class)->whereKey($order->id)->sole()->state);
        $this->assertTrue($this->read($child)->refunded, 'The child\'s seat went back whole.');
        $this->assertFalse($this->read($parent)->refunded, 'The parent\'s seat is still paid.');
    }

    public function test_a_dispute_lost_counts_as_a_refund(): void
    {
        [, $registration, $person, $place] = $this->boughtSeat();
        $payment = $this->paymentOf($registration);
        $charge = $this->stored(Charge::class)->where('public_id', $payment->reference)->sole();
        $this->assertInstanceOf(Charge::class, $charge);
        $reference = (string) $charge->company_reference;

        DB::transaction(function () use ($reference, $payment): void {
            $this->app->make(PaymentReports::class)->record($this->plugin, new PaymentReport(PaymentReportType::Dispute, str_replace('fake-ch-', 'fake-dp-', $reference), new \DateTimeImmutable('-1 hour'), chargeCompanyReference: $reference, amount: new Money(self::PRICE, $payment->currency), disputeStatus: PaymentDisputeState::Lost));
        });

        $this->assertTrue($this->read($registration)->refunded);
        $this->assertEquals(AccessAnswer::registrationRefunded(), $this->askPass($registration, $person, $place));
    }

    public function test_a_refund_that_failed_stops_nothing(): void
    {
        [, $registration, $person, $place] = $this->boughtSeat();
        $payment = $this->paymentOf($registration);
        $this->company->refundsEnd[$payment->reference] = 'neverWorks';
        $admin = $this->app->make(PersonFixture::class)->person();
        $order = $this->app->make(RefundOrders::class)->order($payment, new Money(self::PRICE, $payment->currency), null, 'Given back in full.', ActedBy::person($admin));
        $this->assertInstanceOf(RefundOrder::class, $order);
        $this->assertInstanceOf(RefundOrder::class, $this->app->make(RefundOrders::class)->confirm($order, ActedBy::person($admin)));
        $this->work();
        $this->travel(5)->minutes();
        $this->work();

        $this->assertSame(PaymentReportsRefundState::Failed, $this->stored(RefundOrder::class)->whereKey($order->id)->sole()->state);
        $this->assertFalse($this->read($registration)->refunded);
        $this->assertTrue($this->askPass($registration, $person, $place)->allowed);
    }

    public function test_whether_each_is_refunded_is_read_in_the_same_statements_for_one_registration_and_for_three(): void
    {
        $one = $this->member();
        $three = $this->member();
        $classes = [$this->membersClass(seats: 5), $this->membersClass(seats: 5), $this->membersClass(seats: 5)];
        $this->registrations->registered($classes[0], $one);
        $made = array_map(fn (Event $class): Registration => $this->registrations->registered($class, $three)->registrations[0], $classes);
        $this->work();
        $admin = $this->app->make(PersonFixture::class)->person();
        $order = $this->app->make(RefundOrders::class)->order($this->paymentOf($made[1]), new Money(2500, $made[1]->price_currency), null, 'Given back in full.', ActedBy::person($admin));
        $this->assertInstanceOf(RefundOrder::class, $order);
        $this->assertInstanceOf(RefundOrder::class, $this->app->make(RefundOrders::class)->confirm($order, ActedBy::person($admin)));
        $this->work();
        $reader = $this->app->make(AccessRegistrations::class);
        $at = $this->at(10);

        $read = [];
        $forOne = $this->statementsOf(static function () use ($reader, $one, $at): void {
            $reader->confirmedAround($one, $at);
        });
        $forThree = $this->statementsOf(static function () use ($reader, $three, $at, &$read): void {
            $read = $reader->confirmedAround($three, $at);
        });

        $this->assertCount(self::STATEMENTS, $forOne, 'One registration: '.implode("\n", $forOne));
        $this->assertCount(self::STATEMENTS, $forThree, 'Three registrations, one of them refunded whole: '.implode("\n", $forThree));
        $this->assertSame([$made[0]->id => false, $made[1]->id => true, $made[2]->id => false], array_combine(
            array_map(static fn (RegistrationAccess $registration): int => $registration->registrationKey, $read),
            array_map(static fn (RegistrationAccess $registration): bool => $registration->refunded, $read),
        ));
    }

    /**
     * A seat of a class for anyone bought by a nonmember signed out and paid at the test's plugin, its
     * confirmation sent with its pass and its address proven by the press, its person current in the
     * agreement, and its class opening a new area.
     *
     * @param  int  $price  The nonmember's price, in minor units.
     * @return array{0: Event, 1: Registration, 2: Person, 3: Area}
     */
    private function boughtSeat(int $price = self::PRICE): array
    {
        $event = $this->openClass(seats: 5, nonmember: $price, member: 0);
        $started = $this->buy($event, $this->nonmember())->assertStatus(201);
        $id = (string) $started->json('purchase.id');
        if ($price > 0) {
            $this->pay($id, (string) $started->json('secret'));
        } else {
            $this->callOperationFromRead('POST', '/api/v1/purchases/'.$id.'/complete', ['secret' => (string) $started->json('secret')], ['Idempotency-Key' => 'complete-'.$this->unknownId()->value])->assertStatus(200);
        }
        $this->assertSame(1, $this->runConfirmations($id));
        $registration = $this->stored(Registration::class)->where('purchase_id', $this->purchase($id)->id)->sole();
        $this->assertInstanceOf(Registration::class, $registration);
        $this->assertNotNull($registration->confirmed_at);
        $this->assertTrue(DB::transaction(fn (): bool => $this->app->make(Registrations::class)->markAddressConfirmed($registration)));
        $person = $this->stored(Person::class)->whereKey($registration->person_id)->sole();
        $this->assertInstanceOf(Person::class, $person);
        $this->app->make(SignedAgreementFixture::class)->current($person);
        $this->signAgreement($person);

        return [$event, $registration, $person, $this->opened($event)];
    }

    /**
     * A nonmember's seat of a class for anyone, registered by an admin with its invoice left to pay, its
     * person current in the agreement and its class opening a new area.
     *
     * @param  Person  $person  Who is registered.
     * @return array{0: Registration, 1: Area}
     */
    private function adminSeat(Person $person): array
    {
        $event = $this->openClass(seats: 5, nonmember: self::PRICE, member: 0);
        $registration = $this->app->make(RegistrationFixture::class)->byAdmin($event, $person, $this->app->make(PersonFixture::class)->person(), withoutCharge: false);
        $this->app->make(SignedAgreementFixture::class)->current($person);
        $this->signAgreement($person);

        return [$this->stored(Registration::class)->whereKey($registration->id)->sole(), $this->opened($event)];
    }

    /**
     * A registration once confirmed, its address proven by the press and its pass issued.
     *
     * @param  Registration  $registration  The registration, of a nonmember.
     */
    private function confirmedWithPass(Registration $registration): Registration
    {
        $stored = $this->stored(Registration::class)->whereKey($registration->id)->sole();
        $this->assertInstanceOf(Registration::class, $stored);
        $this->assertNotNull($stored->confirmed_at, 'Nothing is owed, so it is confirmed.');
        $this->app->make(RegistrationAddressConfirmations::class)->press($stored);
        $this->app->make(ClassPasses::class)->issue($stored);

        return $stored;
    }

    /**
     * Give a class access to a new area, and the area.
     *
     * @param  Event  $event  The class.
     */
    private function opened(Event $event): Area
    {
        $area = $this->ground->area();
        $this->assertInstanceOf(Event::class, $this->app->make(EventBook::class)->setAccess($event, new EventAccess([$area->key], [], 900, 900, false)));
        $place = $this->stored(Area::class)->whereKey($area->key)->sole();
        $this->assertInstanceOf(Area::class, $place);

        return $place;
    }

    /**
     * A registration's seat line.
     *
     * @param  Registration  $registration  The registration.
     */
    private function seatLine(Registration $registration): InvoiceLine
    {
        $line = $this->app->make(RegistrationReader::class)->linesOf($registration)[0] ?? null;
        $this->assertInstanceOf(InvoiceLine::class, $line);

        return $line;
    }

    /**
     * Void a registration's seat line whole, as an admin does, what paid it going back as credit.
     *
     * @param  Registration  $registration  The registration, its seat paid.
     */
    private function voidSeat(Registration $registration): void
    {
        $invoice = $this->stored(Invoice::class)->whereKey($registration->invoice_id)->sole();
        $this->assertInstanceOf(Invoice::class, $invoice);
        $void = DB::transaction(fn (): InvoiceAdjustment|Refusal => $this->app->make(Ledger::class)->adjust($invoice, $this->seatLine($registration), LedgerAdjustmentType::Void, self::PRICE, 'Voided.', ActedBy::person($this->app->make(PersonFixture::class)->person())));
        $this->assertInstanceOf(InvoiceAdjustment::class, $void);
    }

    /**
     * The organization's currency, as a seat is priced in it.
     */
    private function currency(): string
    {
        return $this->money(1)->currency;
    }

    /**
     * Ask the decider about a registration's pass at a place, at its class's start.
     *
     * @param  Registration  $registration  The registration.
     * @param  Person  $person  Its person.
     * @param  Area  $place  Where.
     */
    private function askPass(Registration $registration, Person $person, Area $place): AccessAnswer
    {
        $pass = $this->stored(ClassPass::class)->where('event_registration_id', $registration->id)->whereNull('replaced_at')->sole();
        $this->assertInstanceOf(ClassPass::class, $pass);

        return $this->app->make(AccessDecision::class)->decide(new AccessQuestion($person, $this->at(10), true, null, AccessCredentialType::ClassPass, $pass->id, $place));
    }

    /**
     * Ask the decider about a person's badge at a place, at the class's start.
     *
     * @param  Person  $person  The person.
     * @param  Area  $place  Where.
     */
    private function askBadge(Person $person, Area $place): AccessAnswer
    {
        return $this->app->make(AccessDecision::class)->decide(new AccessQuestion($person, $this->at(10), true, null, AccessCredentialType::Badge, 1, $place));
    }

    /**
     * A registration as the access part reads it, through the person's registrations at its class's start.
     *
     * @param  Registration  $registration  The registration.
     */
    private function read(Registration $registration): RegistrationAccess
    {
        $person = $this->stored(Person::class)->whereKey($registration->person_id)->sole();
        $this->assertInstanceOf(Person::class, $person);
        foreach ($this->app->make(AccessRegistrations::class)->confirmedAround($person, $this->at(10)) as $read) {
            if ($read->registrationKey === $registration->id) {
                return $read;
            }
        }
        $this->fail('The registration is read.');
    }

    /**
     * The one payment that paid a registration's lines.
     *
     * @param  Registration  $registration  The registration, paid.
     */
    private function paymentOf(Registration $registration): Payment
    {
        $payment = $this->stored(Payment::class)->whereIn('id', DB::table('payment_allocations')->select('payment_id')
            ->whereIn('invoice_line_id', DB::table('invoice_lines')->select('id')->where('invoice_id', $registration->invoice_id)->where('for_record', $registration->public_id)))->sole();
        $this->assertInstanceOf(Payment::class, $payment);

        return $payment;
    }

    /**
     * The statements a call sends, in order.
     *
     * @param  \Closure(): void  $call  The call.
     * @return list<string>
     */
    private function statementsOf(\Closure $call): array
    {
        $before = count($this->statements);
        $call();

        return array_slice($this->statements, $before);
    }
}
