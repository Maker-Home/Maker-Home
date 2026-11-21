<?php

declare(strict_types=1);

namespace Tests\Feature\EventChangeRequests;

use App\Models\EventChangeRequests\EventChangeRequest;
use App\Models\Events\Event;
use App\Models\People\Person;
use App\Services\Events\EventInstructors;
use App\Services\Registrations\WaitlistLinks;
use App\Services\Registrations\WaitlistNotices;
use Carbon\CarbonImmutable;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Registrations\WaitlistTestCase;
use Tests\Support\Purchases\ShownPurchaseTotal;

/**
 * Who is signed up for a class beyond its registrations (docs/design.md EVT-11, EVT-6, EVT-31): the
 * critical test set of who may cancel a class without an admin. A place on its waiting list that has not
 * ended, and a seat held by an open purchase, paid for yet or not, each make an instructor's request wait
 * for an admin: a purchase being typed, a checkout begun, a charge that failed with the seat still held, a
 * free seat not yet completed, a seat taken from the waiting list by opening a purchase, and a charge not
 * settled. A place that has ended, with the only registration canceled, and a hold that has run out leave
 * nobody signed up, and the cancel is made at once.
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
        $this->callOperationFromRead('DELETE', '/api/v1/eventWaitlistEntries/'.$place, headers: $asMember)->assertStatus(200)->assertJsonPath('state', 'left');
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

    public function test_a_seat_held_by_an_open_purchase_makes_a_request_wait_in_each_way_it_is_held_and_not_once_the_hold_has_run_out(): void
    {
        $typing = $this->openClass(seats: 2);
        $this->buy($typing, $this->nonmember())->assertStatus(201);

        $checkout = $this->openClass(seats: 2);
        $started = $this->buy($checkout, $this->nonmember())->assertStatus(201);
        $this->callOperationFromRead('POST', '/api/v1/purchases/'.$started->json('purchase.id').'/checkouts', ['secret' => (string) $started->json('secret'), 'pluginId' => $this->plugin->id->value, 'expectedTotal' => ShownPurchaseTotal::of($this->app, $started->json('purchase.id'))], ['Idempotency-Key' => 'pay-'.$this->unknownId()->value])->assertStatus(201);

        $failed = $this->openClass(seats: 2);
        $declined = $this->buy($failed, $this->nonmember())->assertStatus(201);
        $this->pay((string) $declined->json('purchase.id'), (string) $declined->json('secret'), 'declined');

        $free = $this->openClass(seats: 2, nonmember: 0, member: 0);
        $this->buy($free, $this->nonmember())->assertStatus(201);

        [$offered, [$registration]] = $this->fullClass();
        $place = (string) $this->join($offered, $this->visitor())->assertStatus(201)->json('id');
        $this->cancelOne($registration);
        $this->offerSeats();
        $this->sendNotices();
        $token = $this->exchanged($this->secretIn(implode(' ', $this->notifier->to(WaitlistNotices::OFFERED, (string) $this->entry($place)->address)[0]->values()), WaitlistLinks::PATH));
        $this->callOperationFromRead('POST', '/api/v1/eventWaitlistEntries/'.$place.'/purchases', ['name' => 'Sample Waiting'], [...$token, 'Idempotency-Key' => 'take-'.$this->unknownId()->value])->assertStatus(201);
        $this->assertSame('accepted', $this->entry($place)->ended_as?->value, 'Only the purchase holds the seat now.');

        foreach (['typing' => $typing, 'checkout' => $checkout, 'failed' => $failed, 'free' => $free, 'offered' => $offered] as $case => $event) {
            $this->askCancel($event, $this->teacherOf($event))->assertStatus(201)->assertJsonPath('state', 'pending')->assertJsonPath('automatic', false);
            $this->assertNull($this->stored(Event::class)->whereKey($event->id)->sole()->canceled_at, $case);
        }

        $ranOut = $this->openClass(seats: 2);
        $held = $this->buy($ranOut, $this->nonmember())->assertStatus(201);
        $this->travelTo(CarbonImmutable::instance($this->purchase((string) $held->json('purchase.id'))->expires_at)->addSecond());
        $this->askCancel($ranOut, $this->teacherOf($ranOut))->assertStatus(201)->assertJsonPath('state', 'approved')->assertJsonPath('automatic', true);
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
        return $this->callOperationFromRead('POST', '/api/v1/events/'.$event->public_id.'/changeRequests', ['type' => 'cancel', 'reason' => 'I have to be away.'], $this->signedIn(person: $teacher)[1]);
    }
}
