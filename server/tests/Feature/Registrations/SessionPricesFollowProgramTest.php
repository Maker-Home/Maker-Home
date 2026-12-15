<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Models\Ledger\InvoiceLine;
use App\Models\Registrations\Registration;
use App\Models\Sessions\Session;
use App\Services\Programs\Programs;
use App\Services\Registrations\WaitlistLinks;
use App\Services\Registrations\WaitlistNotices;
use App\Support\Memberships\Money;
use App\Support\Programs\ProgramChange;
use App\Support\Refusal;
use App\Support\Sessions\PricingLevelInput;
use App\Support\Sessions\ProgramDetails;

/**
 * What a program's change of price or seats does to the people of its classes on the calendar
 * (docs/design.md EVT-1, EVT-5, EVT-6, EVT-31, P7): a person registered keeps their seat and what they
 * paid, and the next pays the program's price as it is then; a purchase holding a seat pays the price it
 * opened with; an offer from the waitlist carries no price, so whoever takes it pays the price as it stands
 * then; and seats lowered below what a class has taken leave it full, take nothing from anyone, refuse the
 * next and offer no seat until the taken fall below the limit.
 */
final class SessionPricesFollowProgramTest extends WaitlistTestCase
{
    public function test_a_person_registered_keeps_what_they_paid_and_the_next_pays_the_programs_price_as_it_is_then(): void
    {
        $session = $this->membersClass(seats: 3, price: 2500);
        $first = $this->registrations->registered($session, $this->member());
        $this->work();

        $this->changeProgram($session, memberPrice: $this->money(9900));

        $kept = $this->stored(Registration::class)->whereKey($first->registrations[0]->id)->sole();
        $this->assertSame(2500, $kept->price_amount);
        $this->assertNotNull($kept->confirmed_at);
        $this->assertSame([2500], $this->stored(InvoiceLine::class)->where('invoice_id', $kept->invoice_id)->orderBy('position')->pluck('amount')->map(static fn (mixed $amount): int => (int) $amount)->all(), 'What was paid never changes.');
        $next = $this->registrations->registered($session, $this->member());
        $this->assertSame(9900, $next->registrations[0]->price_amount);
        $this->assertSame(9900, $next->charge?->amount);
    }

    public function test_a_purchase_holding_a_seat_pays_the_price_it_opened_with_and_the_next_pays_the_new_one(): void
    {
        $session = $this->twoPriceClass(member: 3000, nonmember: 4500, materials: 800);
        $open = $this->buy($session, $this->nonmember())->assertStatus(201)->assertJsonPath('purchase.price.total.amount', 5300);

        $this->changeProgram($session, nonmemberPrice: $this->money(6000), materialsFee: $this->money(100));
        $this->buy($session, $this->nonmember())->assertStatus(201)->assertJsonPath('purchase.price.total.amount', 6100);
        $this->pay((string) $open->json('purchase.id'), (string) $open->json('secret'));

        $registration = $this->stored(Registration::class)->where('session_id', $session->id)->whereNotNull('confirmed_at')->sole();
        $this->assertSame(4500, $registration->price_amount);
        $this->assertSame([4500, 800], $this->stored(InvoiceLine::class)->where('invoice_id', $registration->invoice_id)->orderBy('position')->pluck('amount')->map(static fn (mixed $amount): int => (int) $amount)->all());
    }

    public function test_an_offer_taken_after_the_program_changed_pays_the_price_as_it_stands_then(): void
    {
        $session = $this->twoPriceClass(member: 3000, nonmember: 4500, materials: 800);
        $this->changeProgram($session, seats: 1);
        $registration = $this->registrations->registered($session, $this->member())->registrations[0];
        $this->work();
        $id = (string) $this->join($session, $this->visitor())->assertStatus(201)->json('id');
        $this->cancelOne($registration);
        $this->offerSeats();
        $entry = $this->entry($id);
        $this->assertNotNull($entry->offer_expires_at);
        $this->sendNotices();
        $token = $this->exchanged($this->secretIn(implode(' ', $this->notifier->to(WaitlistNotices::OFFERED, (string) $entry->address)[0]->values()), WaitlistLinks::PATH));

        $this->changeProgram($session, nonmemberPrice: $this->money(5000), materialsFee: null);

        $this->callOperation('POST', '/api/v1/sessionWaitlistEntries/'.$id.'/purchases', ['name' => 'Sample Waiting'], [...$token, 'Idempotency-Key' => 'take-'.$this->unknownId()->value])
            ->assertStatus(201)->assertJsonPath('purchase.price.total.amount', 5000);
    }

    public function test_seats_lowered_below_what_a_class_has_taken_leave_it_full_take_nothing_and_offer_nothing_until_a_seat_is_under_the_limit(): void
    {
        $session = $this->twoPriceClass(member: 3000, nonmember: 4500, materials: 800);
        $this->changeProgram($session, seats: 3);
        $made = [];
        foreach ([1, 2, 3] as $seat) {
            $made[] = $this->registrations->registered($session, $this->member())->registrations[0];
        }
        $this->work();

        $this->changeProgram($session, seats: 1);

        $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id)->assertStatus(200)
            ->assertJsonPath('seats.limit', 1)->assertJsonPath('seats.left', 0)->assertJsonPath('seats.status', 'full');
        $this->assertSame(3, $this->stored(Registration::class)->where('session_id', $session->id)->whereNull('canceled_at')->count(), 'Nobody loses a seat.');
        $this->buy($session, $this->nonmember())->assertStatus(409)->assertJsonPath('error.code', 'sessionFull');
        $waiting = (string) $this->join($session, $this->visitor())->assertStatus(201)->json('id');
        $this->cancelOne($made[0]);
        $this->offerSeats();
        $this->assertNull($this->entry($waiting)->offer_expires_at, 'Two taken of one: no seat to offer.');
        $this->cancelOne($made[1]);
        $this->cancelOne($made[2]);
        $this->offerSeats();
        $this->assertNotNull($this->entry($waiting)->offer_expires_at, 'Under the limit again, the seat is offered.');
    }

    /**
     * Change a class's program through the programs part: each value given, the rest left.
     *
     * @param  Session  $session  The class.
     * @param  ?Money  $memberPrice  A new member's price; null to leave it.
     * @param  Money|false|null  $nonmemberPrice  A new nonmember's price; false to leave it.
     * @param  Money|false|null  $materialsFee  A new materials fee, null for none; false to leave it.
     * @param  ?int  $seats  New seats; null to leave them.
     */
    private function changeProgram(Session $session, ?Money $memberPrice = null, Money|false|null $nonmemberPrice = false, Money|false|null $materialsFee = false, ?int $seats = null): ProgramDetails
    {
        $programs = $this->app->make(Programs::class);
        $program = $programs->getByKeys([(int) $session->program_id])[(int) $session->program_id] ?? null;
        $record = $program === null ? null : $programs->record($program->id);
        $this->assertNotNull($record);
        $first = $program?->pricingLevels[0] ?? null;
        $level = new PricingLevelInput($first?->id, $first?->name, $first?->description, $memberPrice ?? $first?->memberPrice, $nonmemberPrice === false ? $first?->nonmemberPrice : $nonmemberPrice, $materialsFee === false ? $first?->materialsFee : $materialsFee, $first?->limit);
        $changed = $programs->change($record, new ProgramChange(null, null, [$level], false, null, $seats !== null, $seats, null));
        $this->assertNotInstanceOf(Refusal::class, $changed);

        return $programs->find($record->public_id) ?? throw new \LogicException('The program is not on record.');
    }
}
