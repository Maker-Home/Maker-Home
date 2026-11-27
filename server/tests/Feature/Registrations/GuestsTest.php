<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Contracts\People\PersonAges;
use App\Enums\Catalogue\Permission;
use App\Enums\EventGround\AgeLine;
use App\Enums\Events\EventAudience;
use App\Models\Courses\Course;
use App\Models\Events\Event;
use App\Models\Ledger\Invoice;
use App\Models\People\Person;
use App\Models\Purchases\Purchase;
use App\Models\Registrations\EventPurchase;
use App\Models\Registrations\Registration;
use App\Services\Courses\Courses;
use App\Services\Events\EventBook;
use App\Services\Registrations\EventPurchaseNotices;
use App\Support\Courses\CourseChange;
use App\Support\Courses\NewCourse;
use App\Support\Events\EventInput;
use App\Support\Events\MeetingInput;
use App\Support\Events\PricingLevelInput;
use App\Support\Events\SeatsTaken;
use App\Support\Refusal;
use Database\Fixtures\EventFixture;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Guests (docs/design.md R569, EVT-6): an event takes guests only where it is registered for here, has
 * nothing to pay, asks no agreement and lets every age come alone, and a guest is then never billed. A guest
 * takes a seat and is counted, is not named and has no record: one registration with its guests, and a
 * cancel frees every seat. More than the event takes is refused, and so are more than the seats left,
 * the people and the guests together. A guest counts as a seat toward every bound on seats held from one
 * address.
 */
final class GuestsTest extends EventPurchasesTestCase
{
    public function test_a_guest_limit_is_refused_on_an_event_with_a_price_the_agreement_or_an_age_line_and_a_price_while_it_stands(): void
    {
        $book = $this->app->make(EventBook::class);

        foreach ([
            'pricingLevels.0.memberPrice' => $this->input(2, memberPrice: 500),
            'agreementsAsked' => $this->input(2, agreementsAsked: true),
            'whoCanCome.ageLines' => $this->input(2, ageLines: [['fromAge' => 0, 'line' => AgeLine::WithGuardian]]),
        ] as $field => $input) {
            $made = $book->create($input, null, EventFixture::area($this->ground->area()), [$this->meeting()]);
            $this->assertInstanceOf(Refusal::class, $made, $field);
            $this->assertSame('guestsNotAllowed', $made->code->value);
            $this->assertArrayHasKey($field, $made->fields);
            $this->assertArrayHasKey('guestLimit', $made->fields);
        }
        $event = $this->guestEvent(2);
        $priced = $book->change($event, new EventInput(['pricingLevels'], pricingLevels: [new PricingLevelInput(null, null, null, $this->money(500), null, null, null)]));
        $this->assertInstanceOf(Event::class, $priced, 'A change that does not send the guest limit is not judged for guests.');
        $this->callOperation('GET', '/api/v1/events/'.$event->public_id)->assertStatus(200)->assertJsonPath('guestLimit', 0);
        $asked = $book->change($priced, new EventInput(['guestLimit'], guestLimit: 2));
        $this->assertInstanceOf(Refusal::class, $asked);
        $this->assertSame('guestsNotAllowed', $asked->code->value);
        $this->assertArrayHasKey('pricingLevels.0.memberPrice', $asked->fields);
    }

    public function test_the_operations_take_and_refuse_a_guest_limit_and_the_event_reads_it(): void
    {
        [, $as] = $this->signedIn([Permission::EventsEventCancel, Permission::EventsEventCreate, Permission::EventsEventEdit, Permission::EventsEventPublish, Permission::EventsEventRepeat, Permission::EventsEventAreaView, Permission::EventsEventChangeRequestListView, Permission::EventsEventPublisherEdit, Permission::EventsEventView, Permission::EventsEventPublisherView]);
        $event = $this->guestEvent(0);

        $this->callOperationFromRead('PATCH', '/api/v1/events/'.$event->public_id, ['guestLimit' => 3], $as)->assertStatus(200);
        $this->callOperation('GET', '/api/v1/events/'.$event->public_id)->assertStatus(200)->assertJsonPath('guestLimit', 3);
        $this->callOperationFromRead('PATCH', '/api/v1/events/'.$event->public_id, ['guestLimit' => 9], $as)->assertStatus(400)->assertJsonPath('error.code', 'malformed');
        $this->callOperationFromRead('PATCH', '/api/v1/events/'.$event->public_id, ['agreementsAsked' => true], $as)->assertStatus(200);
        $this->callOperation('GET', '/api/v1/events/'.$event->public_id)->assertStatus(200)->assertJsonPath('guestLimit', 0);
        $this->callOperationFromRead('PATCH', '/api/v1/events/'.$event->public_id, ['note' => 'Bring a friend another time.'], $as)->assertStatus(200);
        $this->callOperationFromRead('PATCH', '/api/v1/events/'.$event->public_id, ['guestLimit' => 3], $as)->assertStatus(422)
            ->assertJsonPath('error.code', 'guestsNotAllowed')->assertJsonPath('error.fields.agreementsAsked', 'Guests come only to an event that does not ask the agreements of its place.');
        $this->callOperationFromRead('PATCH', '/api/v1/events/'.$event->public_id, ['agreementsAsked' => false], $as)->assertStatus(200);
        $this->callOperation('GET', '/api/v1/events/'.$event->public_id)->assertStatus(200)->assertJsonPath('guestLimit', 3);
    }

    public function test_a_class_whose_course_later_asks_the_agreement_reads_no_guests_and_its_guests_registered_stay(): void
    {
        $course = $this->freeCourse();
        $facts = $this->app->make(Courses::class)->find($course->public_id);
        $this->assertNotNull($facts);
        $class = $this->app->make(EventBook::class)->create(new EventInput(['courseId', 'guestLimit'], courseId: $course->public_id, guestLimit: 2), null, EventFixture::area($this->ground->area()), [$this->meeting()]);
        $this->assertInstanceOf(Event::class, $class);
        $published = $this->app->make(EventFixture::class)->publish($class);
        $this->assertInstanceOf(Event::class, $published);
        $this->callOperation('GET', '/api/v1/events/'.$class->public_id)->assertJsonPath('guestLimit', 2);
        $member = $this->member();
        [, $as] = $this->signedIn(person: $member);
        $this->register($member, $class, ['guestCount' => 2], $as)->assertStatus(201);

        $changed = $this->app->make(Courses::class)->change($course, new CourseChange(null, null, null, false, null, false, null, null, null, true, null));

        $this->assertNotInstanceOf(Refusal::class, $changed, 'A course\'s later change is not refused.');
        $this->callOperation('GET', '/api/v1/events/'.$class->public_id)->assertJsonPath('guestLimit', 0);
        $this->assertSame(2, $this->stored(Registration::class)->where('event_id', $class->id)->sole()->guest_count, 'The guests registered stay.');
        $other = $this->member();
        [, $asOther] = $this->signedIn(person: $other);
        $this->register($other, $class, ['guestCount' => 1], $asOther)->assertStatus(422)->assertJsonPath('error.code', 'guestsNotAllowed');
        $book = $this->app->make(EventBook::class);
        $noted = $book->change($published, new EventInput(['note'], note: 'Bring closed shoes.'));
        $this->assertInstanceOf(Event::class, $noted, 'A change of the class that does not send the guest limit is taken.');
        $asked = $book->change($noted, new EventInput(['guestLimit'], guestLimit: 2));
        $this->assertInstanceOf(Refusal::class, $asked, 'One that asks for guests while the course asks what its place requires is not.');
        $this->assertSame('guestsNotAllowed', $asked->code->value);
        $this->assertArrayHasKey('agreementsAsked', $asked->fields);

        $this->assertNotInstanceOf(Refusal::class, $this->app->make(Courses::class)->change($course, new CourseChange(null, null, null, false, null, false, null, null, null, false, null)));
        $this->callOperation('GET', '/api/v1/events/'.$class->public_id)->assertJsonPath('guestLimit', 2);
    }

    public function test_a_member_with_two_guests_takes_three_seats_on_one_registration_with_no_invoice_and_a_cancel_frees_three(): void
    {
        $event = $this->guestEvent(2, seats: 5);
        $member = $this->member();
        [, $as] = $this->signedIn(person: $member);

        $made = $this->register($member, $event, ['guestCount' => 2], $as)->assertStatus(201)->assertJsonPath('registrations.0.guestCount', 2);

        $this->assertSame(1, $this->stored(Registration::class)->where('event_id', $event->id)->count());
        $this->assertSame(0, $this->stored(Invoice::class)->where('payer_person_id', $member->id)->count());
        $this->assertSame([$event->id => 3], $this->app->make(SeatsTaken::class)->of([$event->id]));
        $this->callOperation('GET', '/api/v1/events/'.$event->public_id.'/registrations', headers: $this->signedIn([Permission::EventsEventPurchaseView, Permission::EventsEventRegistrationView, Permission::EventsEventWaitlistEntryView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::EventsEventRosterView])[1])->assertJsonPath('items.0.guestCount', 2);
        $this->callOperationFromRead('POST', '/api/v1/eventRegistrations/'.$made->json('registrations.0.id').'/cancel', [], $as)->assertStatus(200);
        $this->assertSame([$event->id => 0], $this->app->make(SeatsTaken::class)->of([$event->id]));
    }

    public function test_a_nonmember_with_two_guests_holds_three_seats_and_completing_registers_them_with_their_guests(): void
    {
        $event = $this->guestEvent(2, seats: 5);

        $body = $this->nonmember(['guestCount' => 2]);
        $started = $this->buy($event, $body)->assertStatus(201)->assertJsonPath('purchase.quantity', 3);
        $this->assertSame([$event->id => 3], $this->app->make(SeatsTaken::class)->of([$event->id]), 'The hold takes three seats.');
        $this->callOperationFromRead('POST', '/api/v1/purchases/'.$started->json('purchase.id').'/complete', ['secret' => (string) $started->json('secret')], ['Idempotency-Key' => 'done-'.$this->unknownId()->value])->assertStatus(200);

        $purchase = $this->purchase((string) $started->json('purchase.id'));
        $registration = $this->stored(Registration::class)->where('purchase_id', $purchase->id)->sole();
        $this->assertSame(2, $registration->guest_count);
        $this->assertNull($purchase->invoice_id, 'No invoice.');
        $this->assertSame([$event->id => 3], $this->app->make(SeatsTaken::class)->of([$event->id]));
        $this->assertSame(1, $this->runConfirmations((string) $started->json('purchase.id')));
        $sent = $this->notifier->to(EventPurchaseNotices::CONFIRMED, (string) $body['email']);
        $this->assertStringContainsString('you and 2 people you are bringing', implode(' ', $sent[0]->values()));
    }

    public function test_one_guest_too_many_is_refused_and_so_are_more_people_and_guests_than_the_seats_left(): void
    {
        $event = $this->guestEvent(2, seats: 3);
        $member = $this->member();
        [, $as] = $this->signedIn(person: $member);

        $this->register($member, $event, ['guestCount' => 3], $as)->assertStatus(422)->assertJsonPath('error.code', 'guestsNotAllowed')
            ->assertJsonPath('error.fields.guestCount', 'Each person may bring up to 2 guests to this event.');
        $this->buy($event, $this->nonmember(['guestCount' => 3]))->assertStatus(422)->assertJsonPath('error.code', 'guestsNotAllowed');
        $this->registrations->registered($event, $this->member());
        $this->register($member, $event, ['guestCount' => 2], $as)->assertStatus(409)->assertJsonPath('error.code', 'eventFull');
        $this->register($member, $event, ['guestCount' => 1], $as)->assertStatus(201);
    }

    public function test_guests_of_a_buyer_who_does_not_attend_and_more_than_nine_seats_are_malformed(): void
    {
        $event = $this->guestEvent(8, seats: 20);
        $today = $this->app->make(PersonAges::class)->today();
        $children = array_map(static fn (int $place): array => ['name' => 'Sample Child '.$place, 'dateOfBirth' => $today->modify('-10 years')->format('Y-m-d')], range(1, 2));

        $this->buy($event, $this->nonmember(['guestCount' => 1, 'attends' => false, 'dateOfBirth' => $today->modify('-40 years')->format('Y-m-d'), 'children' => $children]))
            ->assertStatus(400)->assertJsonPath('error.code', 'malformed')->assertJsonPath('error.fields.guestCount', 'Guests come with a buyer who attends.');
        $this->buy($event, $this->nonmember(['guestCount' => 8, 'dateOfBirth' => $today->modify('-40 years')->format('Y-m-d'), 'children' => $children]))
            ->assertStatus(400)->assertJsonPath('error.code', 'malformed');
        $this->buy($event, $this->nonmember(['guestCount' => -1]))->assertStatus(400);
    }

    public function test_guests_count_as_seats_toward_the_seats_one_address_holds(): void
    {
        $event = $this->guestEvent(8, seats: 20);
        $this->buy($event, $this->nonmember(['guestCount' => 8]))->assertStatus(201);

        $this->buy($event, $this->nonmember())->assertStatus(429)->assertJsonPath('error.code', 'overLimit');
        $this->assertSame(9, (int) $this->stored(Purchase::class)->whereNull('canceled_at')->whereIn('id', $this->stored(EventPurchase::class)->where('event_id', $event->id)->pluck('purchase_id'))->sum('quantity'));
    }

    public function test_one_address_is_given_one_registration_with_all_its_guests_where_that_is_more_than_the_free_seats(): void
    {
        $event = $this->guestEvent(6, seats: 20);

        $this->buy($event, $this->nonmember(['guestCount' => 6]))->assertStatus(201);
        $this->buy($event, $this->nonmember())->assertStatus(429)->assertJsonPath('error.code', 'overLimit');
    }

    /**
     * A free event for everyone that asks no agreement and takes guests, published, ten days from now.
     *
     * @param  int  $guestLimit  How many guests one registration may bring.
     * @param  int  $seats  Its seats.
     */
    private function guestEvent(int $guestLimit, int $seats = 10): Event
    {
        $book = $this->app->make(EventBook::class);
        $event = $book->create($this->input($guestLimit, $seats), null, EventFixture::area($this->ground->area()), [$this->meeting()]);
        $this->assertInstanceOf(Event::class, $event);
        $published = $book->publish($event);
        $this->assertInstanceOf(Event::class, $published);

        return $published;
    }

    /**
     * The facts of a free event for everyone that asks no agreement, with some changed.
     *
     * @param  int  $guestLimit  How many guests one registration may bring.
     * @param  int  $seats  Its seats.
     * @param  int  $memberPrice  A member's price, in minor units.
     * @param  bool  $agreementsAsked  Whether it asks the agreements of its place.
     * @param  list<array{fromAge: int, line: AgeLine}>  $ageLines  Its age lines.
     */
    private function input(int $guestLimit, int $seats = 10, int $memberPrice = 0, bool $agreementsAsked = false, array $ageLines = []): EventInput
    {
        return new EventInput(
            pricingLevels: [new PricingLevelInput(null, null, null, $this->money($memberPrice), $this->money(0), null, null)],
            sent: ['title', 'categoryIds', 'whoCanCome', 'seats', 'pricingLevels', 'agreementsAsked', 'guestLimit'],
            title: 'Sample open night',
            categoryIds: [$this->category->id],
            audience: EventAudience::Everyone,
            seats: $seats,
            agreementsAsked: $agreementsAsked,
            ageLines: $ageLines,
            guestLimit: $guestLimit,
        );
    }

    /**
     * A meeting ten days from now, two hours long.
     */
    private function meeting(): MeetingInput
    {
        $start = $this->at(10);

        return new MeetingInput(null, $start, $start->modify('+2 hours'));
    }

    /**
     * A free course for everyone that asks no agreement.
     */
    private function freeCourse(): Course
    {
        $made = $this->app->make(Courses::class)->create(new NewCourse('Sample open course '.bin2hex(random_bytes(3)), 'Text.', [new PricingLevelInput(null, null, null, $this->money(0), $this->money(0), null, null)], 7200, 10, [], EventAudience::Everyone, false, [$this->category->id]));
        $this->assertInstanceOf(Course::class, $made);

        return $made;
    }

    /**
     * Register a person for an event through the operation.
     *
     * @param  Person  $person  The person.
     * @param  Event  $event  The event.
     * @param  array<string, mixed>  $more  More of the body.
     * @param  array<string, string>  $headers  Who calls.
     * @return TestResponse<Response>
     */
    private function register(Person $person, Event $event, array $more, array $headers): TestResponse
    {
        return $this->callOperationFromRead('POST', '/api/v1/people/'.$person->public_id.'/eventRegistrations', ['eventId' => $event->public_id, ...$more], [...$headers, 'Idempotency-Key' => 'register-'.$this->unknownId()->value]);
    }
}
