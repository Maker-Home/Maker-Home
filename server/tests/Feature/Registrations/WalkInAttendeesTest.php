<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Contracts\People\GuardianshipRepository;
use App\Models\Ledger\Invoice;
use App\Models\Payments\Charge;
use App\Models\People\Person;
use App\Models\Purchases\Purchase;
use App\Models\Registrations\Registration;
use App\Support\Refusal;
use PHPUnit\Framework\Attributes\Group;

/**
 * A person and the people they register with one walk-in code (docs/design.md EVT-40, AGE-6, W-127):
 * a guardian signed in registers themselves and the children on their record with one code, past a full class, on one
 * invoice and one charge of the amount the page showed, and a visitor buys seats for themselves and the
 * children they type in one purchase. The amount shown for one seat when a child is named is refused
 * `priceChanged` and nothing is charged. While a guardian's charge settles, the code's read is theirs, and
 * once used the list of a session's codes names every registration made with it.
 *
 * Its tests that take seconds are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
#[Group('slow')]
final class WalkInAttendeesTest extends WalkInsTestCase
{
    public function test_a_guardian_and_two_children_take_three_seats_of_a_full_class_with_one_code_and_one_charge(): void
    {
        $session = $this->openClass(seats: 1);
        $this->registrations->registered($session, $this->member());
        $teacher = $this->people->withSignIn();
        $this->teach($session, [$teacher]);
        $code = $this->code($session, $teacher);
        [$guardian, $children] = $this->guardianOf(2);
        $attendeeIds = array_map(static fn (Person $child): string => $child->public_id, $children);
        $shown = $this->shownTotal($session, $guardian, $attendeeIds);
        $this->assertArrayHasKey('expectedTotal', $shown, 'The party is priced before the press.');

        $made = $this->registerWith($guardian, $session, $code, ['attendeeIds' => $attendeeIds, ...$shown]);

        $this->answered($made, 201, 'a guardian and two children with one code');
        $this->assertCount(3, (array) $made->json('registrations'));
        $this->assertSame(1, $this->stored(Invoice::class)->where('payer_person_id', $guardian->id)->count(), 'One invoice.');
        $charge = $this->stored(Charge::class)->where('person_id', $guardian->id)->sole();
        $this->assertInstanceOf(Charge::class, $charge);
        $this->assertSame($shown['expectedTotal']['amount'], $charge->amount, 'The amount the page showed, and no other.');
        $this->work();
        $this->assertSame('used', $this->statusOf($code));
        $this->assertSame(0, $this->owedBy($guardian), 'Paid before the roster, nothing owed.');
        $listed = $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id.'/walkInCodes', headers: $this->signedIn(person: $teacher)[1])->assertStatus(200);
        $this->assertSame((array) $made->json('registrations.*.id'), array_column((array) $listed->json('items.0.registrations'), 'id'), 'Every registration made with the code, in the order made.');
    }

    public function test_a_visitor_and_two_typed_children_buy_three_seats_with_one_code(): void
    {
        $session = $this->openClass(seats: 1);
        $this->registrations->registered($session, $this->member());
        $code = $this->code($session);
        $born = now()->subYears(9)->format('Y-m-d');

        $opened = $this->buyWith($session, $code, more: ['children' => [['name' => 'Sample Child One', 'dateOfBirth' => $born], ['name' => 'Sample Child Two', 'dateOfBirth' => $born]]]);

        $this->answered($opened, 201, 'a visitor and two typed children with one code');
        $this->assertSame('paying', $this->statusOf($code));
        $this->pay((string) $opened->json('purchase.id'), (string) $opened->json('secret'));
        $registrations = $this->stored(Registration::class)->where('purchase_id', $this->purchaseOf($opened)->id)->get();
        $this->assertCount(3, $registrations, 'One purchase seats three.');
        foreach ($registrations as $registration) {
            $this->assertInstanceOf(Registration::class, $registration);
            $this->assertNotNull($registration->confirmed_at);
        }
        $this->assertSame(1, $this->stored(Purchase::class)->where('subject_reference', $session->public_id)->whereNotNull('completed_at')->count());
        $this->assertSame('used', $this->statusOf($code));
    }

    public function test_the_amount_for_one_seat_with_a_child_named_is_refused_and_nothing_is_charged(): void
    {
        $session = $this->openClass(seats: 3);
        $code = $this->code($session);
        [$guardian, $children] = $this->guardianOf(1);
        $oneSeat = $this->callOperation('GET', '/api/v1/walkInCodes/'.$code['id'].'?secret='.urlencode($code['secret']), headers: $this->signedIn(person: $guardian)[1])->assertStatus(200)->json('amountDue');
        $this->assertIsArray($oneSeat);

        $refused = $this->registerWith($guardian, $session, $code, ['attendeeIds' => [$children[0]->public_id], 'expectedTotal' => $oneSeat]);

        $this->answered($refused, 409, 'the amount of one seat for two');
        $this->assertSame('priceChanged', $refused->json('error.code'));
        $this->assertSame(0, $this->stored(Charge::class)->where('person_id', $guardian->id)->count(), 'Nothing is charged.');
        $this->assertSame(0, $this->stored(Registration::class)->where('session_id', $session->id)->count());
        $this->assertSame('open', $this->statusOf($code));
    }

    public function test_while_a_guardians_charge_for_a_child_settles_the_codes_read_is_theirs(): void
    {
        $session = $this->openClass(seats: 3);
        $code = $this->code($session);
        [$guardian, $children] = $this->guardianOf(1, 'pending');
        $attendeeIds = [$children[0]->public_id];
        $this->registerWith($guardian, $session, $code, ['attendeeIds' => $attendeeIds, ...$this->shownTotal($session, $guardian, $attendeeIds)])->assertStatus(201);
        $this->work();

        $read = $this->callOperation('GET', '/api/v1/walkInCodes/'.$code['id'].'?secret='.urlencode($code['secret']), headers: $this->signedIn(person: $guardian)[1])->assertStatus(200);

        $this->assertSame('paying', $read->json('status'));
        $this->assertSame($session->public_id, $read->json('session.id'), 'The guardian pays for every seat, so the code is theirs.');
        $other = $this->callOperation('GET', '/api/v1/walkInCodes/'.$code['id'].'?secret='.urlencode($code['secret']), headers: $this->signedIn(person: $this->member())[1])->assertStatus(200);
        $this->assertArrayNotHasKey('event', (array) $other->json(), 'Not anyone else\'s.');
    }

    /**
     * A member with a saved method and some children on their record.
     *
     * @param  int  $count  How many children.
     * @param  string  $word  How their charges end.
     * @return array{0: Person, 1: list<Person>}
     */
    private function guardianOf(int $count, string $word = 'succeeded'): array
    {
        $guardian = $this->member($word);
        $children = [];
        foreach (range(1, $count) as $place) {
            $child = $this->people->person(8 + $place);
            $this->assertNotInstanceOf(Refusal::class, $this->app->make(GuardianshipRepository::class)->add($guardian, $child));
            $children[] = $child;
        }

        return [$guardian, $children];
    }
}
