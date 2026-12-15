<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Enums\Catalogue\Permission;
use App\Models\Ledger\Credit;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\PaymentAllocation;
use App\Models\PaymentReports\RefundOrder;
use App\Models\Payments\Charge;
use App\Models\People\Person;
use App\Models\Registrations\Registration;
use App\Models\Sessions\Session;
use App\Services\Ledger\Ledger;
use App\Services\Ledger\LedgerReader;
use App\Services\Registrations\RegistrationReader;
use App\Support\Memberships\Money;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Credit a payer may spend comes off a registration (docs/design.md PAY-32, EVT-7), the clock stopped: a
 * person's own registration spends it first and charges the saved method the rest; one it covers is confirmed
 * at once with no charge; an admin's registration lowers the invoice it leaves to pay; a charge that fails
 * gives the credit back; and a person's own cancel of a seat paid part by credit gives the card's part back to
 * the card and the credit's part back as credit. The price quote a member's page draws says what of their
 * credit comes off and what the card is charged, and a registration that sends that amount is held to it:
 * another amount is refused with nothing written. Payments, so each case has its test.
 */
final class RegistrationCreditTest extends RegistrationsTestCase
{
    /** The member's price of the class, in minor units. */
    private const int PRICE = 2500;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
    }

    public function test_a_registration_spends_the_credit_first_and_charges_the_rest(): void
    {
        $person = $this->member();
        $this->given($person, 1000);

        $made = $this->registrations->registered($this->membersClass(price: self::PRICE), $person);

        $this->assertSame(self::PRICE - 1000, $made->charge?->amount, 'The method is charged the rest.');
        $this->assertSame(0, $this->reader()->spendableTotal($person));
        $this->work();
        $this->assertNotNull($this->stored(Registration::class)->whereKey($made->registrations[0]->id)->sole()->confirmed_at);
    }

    public function test_a_registration_the_credit_covers_is_confirmed_at_once_with_no_charge(): void
    {
        $person = $this->member();
        $this->given($person, 3000);

        $made = $this->registrations->registered($this->membersClass(price: self::PRICE), $person);

        $this->assertNull($made->charge);
        $this->assertSame(0, $this->stored(Charge::class)->where('person_id', $person->id)->count());
        $this->assertNotNull($this->stored(Registration::class)->whereKey($made->registrations[0]->id)->sole()->confirmed_at, 'Confirmed as its line is paid.');
        $this->assertSame(500, $this->reader()->spendableTotal($person));
    }

    public function test_an_admins_registration_lowers_the_invoice_it_leaves_to_pay(): void
    {
        $session = $this->membersClass(price: self::PRICE);
        $person = $this->member(null);
        $this->given($person, 1000);
        [, $admin] = $this->signedIn([Permission::EventsSessionPurchaseDelete, Permission::EventsRegistrationCreate, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::EventsRegistrationCancel]);

        $this->callOperationFromRead('POST', '/api/v1/sessions/'.$session->public_id.'/registrations', ['personId' => $person->public_id, 'reason' => 'A sample reason.', 'withoutCharge' => false], [...$admin, 'Idempotency-Key' => 'admin-'.$this->unknownId()->value])
            ->assertStatus(201)->assertJsonPath('registrations.0.state', 'awaitingPayment')->assertJsonPath('charge', null);

        $registration = $this->stored(Registration::class)->where('session_id', $session->id)->where('person_id', $person->id)->sole();
        $this->assertSame(self::PRICE - 1000, $this->reader()->view($this->stored(Invoice::class)->whereKey($registration->invoice_id)->sole())->owed());
        $this->assertSame(0, $this->reader()->spendableTotal($person));
    }

    public function test_a_registration_whose_charge_fails_gives_the_credit_back(): void
    {
        $person = $this->member('neverWorks');
        $this->given($person, 1000);

        $made = $this->registrations->registered($this->membersClass(price: self::PRICE), $person);
        $this->work();

        $this->assertNotNull($this->stored(Registration::class)->whereKey($made->registrations[0]->id)->sole()->canceled_at);
        $this->assertSame(1000, $this->reader()->spendableTotal($person), 'The credit spent comes back.');
    }

    public function test_an_own_cancel_of_a_seat_paid_part_by_credit_gives_the_cards_part_to_the_card_and_the_credits_as_credit(): void
    {
        $person = $this->member();
        $credit = $this->given($person, 1000);
        $made = $this->registrations->registered($this->membersClass(price: self::PRICE), $person);
        $this->work();
        $registration = $made->registrations[0];
        $line = $this->app->make(RegistrationReader::class)->linesOf($registration)[0];
        $this->assertSame(1000, (int) $this->stored(PaymentAllocation::class)->where('invoice_line_id', $line->id)->where('credit_id', $credit->id)->sum('amount'));
        [, $as] = $this->signedIn(person: $person);

        $this->callOperationFromRead('POST', '/api/v1/registrations/'.$registration->public_id.'/cancel', [], $as)->assertStatus(200)
            ->assertJsonPath('registration.state', 'canceled')->assertJsonPath('heldAsCredit.amount', 1000);

        $order = $this->stored(RefundOrder::class)->where('person_id', $person->id)->sole();
        $this->assertSame(self::PRICE - 1000, $order->amount, 'The card\'s part goes back to the card.');
        $back = $this->stored(Credit::class)->where('given_back_of_line_id', $line->id)->sole();
        $this->assertSame([1000, null, $person->id], [$back->amount, $back->from_payment_id, $back->payer_person_id], 'The credit\'s part comes back as credit to spend.');
        $this->assertSame(1000, $this->reader()->spendableTotal($person));
    }

    public function test_the_quote_says_what_comes_off_and_the_registration_is_held_to_the_amount_it_gave(): void
    {
        $session = $this->membersClass(price: self::PRICE);
        $person = $this->member();
        $this->given($person, 1000);
        [, $as] = $this->signedIn(person: $person);

        $quote = $this->callOperationFromRead('POST', '/api/v1/quotePrice', ['type' => 'classSeat', 'thingId' => $session->public_id], $as)->assertStatus(200)
            ->assertJsonPath('total.amount', self::PRICE)->assertJsonPath('creditApplied.amount', 1000)->assertJsonPath('amountDue.amount', self::PRICE - 1000);
        $this->callOperationFromRead('POST', '/api/v1/quotePrice', ['type' => 'classSeat', 'thingId' => $session->public_id])->assertStatus(200)
            ->assertJsonPath('creditApplied.amount', 0)->assertJsonPath('amountDue.amount', self::PRICE);

        $this->register($person, $session, self::PRICE, $as)->assertStatus(409)->assertJsonPath('error.code', 'priceChanged')->assertJsonPath('error.total.amount', self::PRICE - 1000);
        $this->assertSame([0, 0, 1000], [$this->stored(Registration::class)->where('session_id', $session->id)->count(), $this->stored(Charge::class)->where('person_id', $person->id)->count(), $this->reader()->spendableTotal($person)], 'Nothing is written.');

        $this->register($person, $session, (int) $quote->json('amountDue.amount'), $as)->assertStatus(201)->assertJsonPath('charge.amount.amount', self::PRICE - 1000);
        $this->assertSame(0, $this->reader()->spendableTotal($person));
    }

    public function test_a_registration_the_credit_covers_is_held_to_nothing_shown(): void
    {
        $session = $this->membersClass(price: self::PRICE);
        $person = $this->member();
        $this->given($person, 3000);
        [, $as] = $this->signedIn(person: $person);

        $this->register($person, $session, 0, $as)->assertStatus(201)->assertJsonPath('charge', null);

        $this->assertSame(500, $this->reader()->spendableTotal($person));
    }

    public function test_a_registration_with_anything_to_pay_that_sends_no_amount_shown_is_refused_with_nothing_written(): void
    {
        $session = $this->membersClass(price: self::PRICE);
        $person = $this->member();
        $this->given($person, 1000);
        [, $as] = $this->signedIn(person: $person);
        $unshown = fn (): TestResponse => $this->callOperationFromRead('POST', '/api/v1/people/'.$person->public_id.'/registrations', ['sessionId' => $session->public_id], [...$as, 'Idempotency-Key' => 'register-'.$this->unknownId()->value]);

        $unshown()->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')->assertJsonStructure(['error' => ['fields' => ['expectedTotal']]]);
        $this->assertSame([0, 0, 1000], [$this->stored(Registration::class)->where('session_id', $session->id)->count(), $this->stored(Charge::class)->where('person_id', $person->id)->count(), $this->reader()->spendableTotal($person)], 'Nothing is written, charged or spent.');

        $this->given($person, 2000);
        $unshown()->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
        $this->assertSame(3000, $this->reader()->spendableTotal($person), 'Credit that would pay it all is not spent unshown either.');
    }

    /**
     * Register a person for a session through the operation, sending the amount they were shown.
     *
     * @param  Person  $person  The person.
     * @param  Session  $session  The session.
     * @param  int  $shown  The amount shown, in minor units.
     * @param  array<string, string>  $as  Who calls.
     * @return TestResponse<Response>
     */
    private function register(Person $person, Session $session, int $shown, array $as): TestResponse
    {
        return $this->callOperationFromRead('POST', '/api/v1/people/'.$person->public_id.'/registrations', ['sessionId' => $session->public_id, 'expectedTotal' => ['amount' => $shown, 'currency' => self::CURRENCY]], [...$as, 'Idempotency-Key' => 'register-'.$this->unknownId()->value]);
    }

    /**
     * Give a person credit to spend.
     *
     * @param  Person  $person  The person.
     * @param  int  $amount  How much, in minor units.
     */
    private function given(Person $person, int $amount): Credit
    {
        $credit = DB::transaction(fn (): mixed => $this->app->make(Ledger::class)->giveCredit($person, new Money($amount, self::CURRENCY), 'A sample credit.'));
        $this->assertInstanceOf(Credit::class, $credit);

        return $credit;
    }

    /**
     * The ledger's reader.
     */
    private function reader(): LedgerReader
    {
        return $this->app->make(LedgerReader::class);
    }
}
