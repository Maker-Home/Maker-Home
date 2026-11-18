<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Enums\Events\EventAudience;
use App\Models\Events\Event;
use App\Models\People\Person;
use App\Services\Events\EventBook;
use App\Support\Events\EventInput;
use App\Support\Events\MeetingInput;
use Database\Fixtures\EventFixture;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Response;

/**
 * What the read of an event walk-in code gives of its event (docs/design.md EVT-40, EVT-2, EVT-3): while
 * the code is the caller's to use, `open`, or being paid for or used by their own purchase or registration,
 * the event whole, an event for members included, and what its one seat costs them, the seat and the
 * materials fee together, which is what the purchase then totals and the saved method is then charged
 * before tax; neither for a code that has ended or is another person's, nor for a wrong secret. The
 * read costs the same statements however many people teach the event.
 *
 * Its tests that take seconds are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
final class EventWalkInCodeReadTest extends EventWalkInsTestCase
{
    #[Group('slow')]
    public function test_an_open_code_gives_the_event_whole_and_the_price_of_its_seat_to_each_caller(): void
    {
        $everyone = $this->openClass(member: 2500, nonmember: 4000);
        $members = $this->membersClass(price: 3000);
        $callers = ['a visitor' => [], 'a member' => $this->signedIn(person: $this->member())[1], 'a person signed in who is no member' => $this->signedIn(person: $this->nonmemberWithCard())[1]];
        $prices = [
            'for everyone' => [$everyone, ['a visitor' => 4000, 'a member' => 2500, 'a person signed in who is no member' => 4000]],
            'for members' => [$members, ['a visitor' => 3000, 'a member' => 3000, 'a person signed in who is no member' => 3000]],
        ];

        foreach ($prices as $which => [$event, $expected]) {
            $code = $this->code($event);
            foreach ($callers as $who => $as) {
                $read = $this->readAs($code, $as);
                $this->assertWhole($read, $event, "{$which}, {$who}");
                $this->assertSame(['amount' => $expected[$who], 'currency' => self::CURRENCY], $read->json('price'), "{$which}, {$who}");
            }
        }
        $this->assertNull($this->readAs($this->code($this->openClass(nonmember: 0, member: 0)), [])->assertJsonPath('event.id', fn (string $id): bool => $id !== '')->json('price'), 'A free seat costs nothing.');
    }

    #[Group('slow')]
    public function test_the_price_with_a_materials_fee_is_what_the_purchase_totals_and_the_saved_method_is_charged(): void
    {
        $lapsedMembership = $this->fixture->lapsed();
        $lapsed = $this->stored(Person::class)->whereKey($lapsedMembership->person_id)->sole();
        $this->savedFake($lapsed, $this->plugin, 'succeeded');
        $this->signWaiver($lapsed);
        $everyone = $this->pricedEvent(EventAudience::Everyone, 2500, 4000, 700);
        $members = $this->pricedEvent(EventAudience::Members, 3000, null, 700);
        $freeWithFee = $this->pricedEvent(EventAudience::Everyone, 0, 0, 900);
        $free = $this->pricedEvent(EventAudience::Everyone, 0, 0, null);
        $cases = [
            'a visitor' => [$everyone, null, 4700],
            'a member' => [$everyone, $this->member(), 3200],
            'a lapsed member' => [$everyone, $lapsed, 4700],
            'a visitor at an event for members with no nonmember\'s price' => [$members, null, 3700],
            'a visitor at a free seat with a fee' => [$freeWithFee, null, 900],
            'a member at a free seat with a fee' => [$freeWithFee, $this->member(), 900],
            'a visitor at a free seat with none' => [$free, null, null],
            'a member at a free seat with none' => [$free, $this->member(), null],
        ];

        foreach ($cases as $who => [$event, $person, $expected]) {
            $as = $person === null ? [] : $this->signedIn(person: $person)[1];
            $price = $this->readAs($this->code($event), $as)->json('price');
            $this->assertSame($expected === null ? null : ['amount' => $expected, 'currency' => self::CURRENCY], $price, "{$who}: the read");
            $opened = $this->answered($this->buyWith($event, $this->code($event), $person), 201, "{$who}: the purchase");
            $this->assertSame($expected ?? 0, $opened->json('purchase.price.beforeTax.amount'), "{$who}: the purchase totals it");
            if ($person !== null) {
                $this->assertSame($expected, $this->answered($this->registerWith($person, $event, $this->code($event)), 201, "{$who}: the saved method")->json('charge.amount.amount'), "{$who}: the saved method is charged it, with no tax set");
            }
        }
    }

    #[Group('slow')]
    public function test_a_code_ended_or_another_persons_gives_neither_and_the_callers_own_gives_both(): void
    {
        $event = $this->openClass(seats: 5);
        $teacher = $this->people->withSignIn();
        $this->teach($event, [$teacher]);
        $member = $this->member();
        $as = $this->signedIn(person: $member)[1];

        $ended = $this->code($event, $teacher);
        $this->code($event, $teacher);
        $this->assertNeither($this->readAs($ended, $as), 'ended', 'ended');

        $paying = $this->code($event, $teacher);
        $this->answered($this->buyWith($event, $paying, $member), 201, 'the member by another card');
        $this->assertWhole($this->readAs($paying, $as), $event, 'paying by their own purchase');
        $this->assertNeither($this->readAs($paying, []), 'paying', 'paying, to a visitor');
        $this->assertNeither($this->readAs($paying, $this->signedIn(person: $this->member())[1]), 'paying', 'paying, to another member');

        $used = $this->code($event, $teacher);
        $this->answered($this->registerWith($member, $event, $used), 201, 'the member by saved method');
        $this->assertWhole($this->readAs($used, $as), $event, 'paying by their own registration');
        $this->work();
        $this->assertWhole($this->readAs($used, $as), $event, 'used by their own registration');
        $this->assertNeither($this->readAs($used, []), 'used', 'used, to a visitor');

        $open = $this->code($event, $teacher);
        $wrong = $this->callOperation('GET', '/api/v1/eventWalkInCodes/'.$open['id'].'?secret=not-'.urlencode($open['secret']), headers: $as)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->assertArrayNotHasKey('event', (array) $wrong->json());
        $this->assertArrayNotHasKey('price', (array) $wrong->json());
    }

    public function test_the_read_costs_the_same_statements_however_many_teach_the_event(): void
    {
        $member = $this->member();
        $as = $this->signedIn(person: $member)[1];
        $costs = [];
        foreach ([1, 3] as $count) {
            $event = $this->openClass(seats: 5);
            $teachers = [];
            for ($at = 0; $at < $count; $at++) {
                $teachers[] = $this->people->withSignIn();
            }
            $this->teach($event, $teachers);
            $code = $this->code($event, $teachers[0]);
            $this->assertWhole($this->readAs($code, $as), $event, "{$count} teaching");
            DB::flushQueryLog();
            DB::enableQueryLog();
            try {
                $this->assertWhole($this->readAs($code, $as), $event, "{$count} teaching");
                $costs[$count] = count(DB::getQueryLog());
            } finally {
                DB::disableQueryLog();
                DB::flushQueryLog();
            }
        }
        $this->assertSame($costs[1], $costs[3]);
    }

    /**
     * An event made through the part, published, starting ten days from now, with ten seats.
     *
     * @param  EventAudience  $audience  Who can come.
     * @param  int  $member  The member's price, in minor units.
     * @param  ?int  $nonmember  The nonmember's price; null for none stated.
     * @param  ?int  $fee  The materials fee; null for none.
     */
    private function pricedEvent(EventAudience $audience, int $member, ?int $nonmember, ?int $fee): Event
    {
        $start = $this->at(10);
        $book = $this->app->make(EventBook::class);
        $event = $book->create(new EventInput(
            sent: ['title', 'categoryIds', 'whoCanCome', 'seats', 'prices.member', 'prices.nonmember', 'prices.materialsFee'],
            title: 'Sample priced event',
            categoryIds: [$this->category->id],
            audience: $audience,
            seats: 10,
            memberPrice: $this->money($member),
            nonmemberPrice: $nonmember === null ? null : $this->money($nonmember),
            materialsFee: $fee === null ? null : $this->money($fee),
        ), null, EventFixture::area($this->ground->area()), [new MeetingInput(null, $start, $start->modify('+2 hours'))]);
        $this->assertInstanceOf(Event::class, $event);
        $published = $book->publish($event);
        $this->assertInstanceOf(Event::class, $published);

        return $published;
    }

    /**
     * Read a code with its secret, as a caller.
     *
     * @param  array{id: string, secret: string}  $code  The code.
     * @param  array<string, string>  $as  The caller's headers; none for a visitor.
     * @return TestResponse<Response>
     */
    private function readAs(array $code, array $as): TestResponse
    {
        return $this->callOperation('GET', '/api/v1/eventWalkInCodes/'.$code['id'].'?secret='.urlencode($code['secret']), headers: $as)->assertStatus(200);
    }

    /**
     * Hold a read to the event given whole.
     *
     * @param  TestResponse<Response>  $read  The read's answer.
     * @param  Event  $event  The event.
     * @param  string  $what  What was read.
     */
    private function assertWhole(TestResponse $read, Event $event, string $what): void
    {
        $this->assertSame($event->public_id, $read->json('event.id'), $what);
        $this->assertIsArray($read->json('event.prices'), "{$what}: the event is given whole.");
    }

    /**
     * Hold a read to neither the event nor the price.
     *
     * @param  TestResponse<Response>  $read  The read's answer.
     * @param  string  $status  The code's status.
     * @param  string  $what  What was read.
     */
    private function assertNeither(TestResponse $read, string $status, string $what): void
    {
        $this->assertSame($status, $read->json('status'), $what);
        $this->assertArrayNotHasKey('event', (array) $read->json(), $what);
        $this->assertArrayNotHasKey('price', (array) $read->json(), $what);
    }
}
