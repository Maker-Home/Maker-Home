<?php

declare(strict_types=1);

namespace Tests\Feature\EventChangeRequests;

use App\Models\EventChangeRequests\EventChangeRequest;
use App\Models\Events\Event;
use App\Models\People\Person;
use App\Services\Events\EventInstructors;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Registrations\WaitlistTestCase;

/**
 * Who is signed up for a class beyond its registrations (docs/design.md EVT-11, EVT-6, EVT-31): the
 * critical test set of who may cancel a class without an admin. A place on its waiting list that has not
 * ended, and a purchase of a seat open with a charge not settled, each make an instructor's request wait for
 * an admin; a place that has ended, with the only registration canceled, leaves nobody signed up, and the
 * cancel is made at once.
 */
final class EventChangeWithPlacesAndPurchasesTest extends WaitlistTestCase
{
    public function test_a_place_on_the_waiting_list_makes_a_request_wait_and_one_ended_does_not(): void
    {
        [$waiting, [$registration]] = $this->fullClass();
        $this->join($waiting, $this->visitor())->assertStatus(201);
        $this->cancelOne($registration);
        $teacher = $this->teacherOf($waiting);

        $this->askCancel($waiting, $teacher)->assertStatus(201)->assertJsonPath('state', 'pending')->assertJsonPath('automatic', false);
        $this->assertNull($this->stored(Event::class)->whereKey($waiting->id)->sole()->canceled_at);

        [$left, [$only]] = $this->fullClass();
        [, $asMember] = $this->signedIn(person: $this->member());
        $place = (string) $this->join($left, [], $asMember)->assertStatus(201)->json('id');
        $this->callOperation('DELETE', '/api/v1/eventWaitlistEntries/'.$place, headers: $asMember)->assertStatus(200)->assertJsonPath('state', 'left');
        $this->cancelOne($only);

        $this->askCancel($left, $this->teacherOf($left))->assertStatus(201)->assertJsonPath('state', 'approved')->assertJsonPath('automatic', true);
        $this->assertNotNull($this->stored(Event::class)->whereKey($left->id)->sole()->canceled_at);
    }

    public function test_a_purchase_of_a_seat_with_a_charge_not_settled_makes_a_request_wait(): void
    {
        $event = $this->openClass(seats: 2);
        $started = $this->buy($event, $this->nonmember())->assertStatus(201);
        $this->pay((string) $started->json('purchase.id'), (string) $started->json('secret'), 'pending');
        $teacher = $this->teacherOf($event);

        $id = (string) $this->askCancel($event, $teacher)->assertStatus(201)->assertJsonPath('state', 'pending')->json('id');

        $this->assertNull($this->stored(Event::class)->whereKey($event->id)->sole()->canceled_at);
        $this->assertSame('pending', $this->stored(EventChangeRequest::class)->where('public_id', $id)->sole()->state->value);
    }

    /**
     * A person who teaches an event, made its instructor.
     *
     * @param  Event  $event  The event.
     */
    private function teacherOf(Event $event): Person
    {
        $teacher = $this->people->withSignIn();
        $this->assertTrue($this->app->make(EventInstructors::class)->set($event, [$teacher]));

        return $teacher;
    }

    /**
     * Ask, as an instructor, for an event to be canceled.
     *
     * @param  Event  $event  The event.
     * @param  Person  $teacher  Its instructor.
     * @return TestResponse<Response>
     */
    private function askCancel(Event $event, Person $teacher): TestResponse
    {
        return $this->callOperation('POST', '/api/v1/events/'.$event->public_id.'/changeRequests', ['type' => 'cancel', 'reason' => 'I have to be away.'], $this->signedIn(person: $teacher)[1]);
    }
}
