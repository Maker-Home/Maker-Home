<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Enums\Events\EventRegistration;
use App\Models\Events\Event;
use App\Models\Events\PricingLevel;
use App\Services\Events\EventRepository;
use App\Support\Events\EventInput;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * What an event says of the checkout of a purchase of seats at it (docs/design.md PAY-4, EVT-6), the same
 * for every caller: where it is registered for here and a seat at it can cost anything (its member's price,
 * its nonmember's price or its materials fee above zero), the read and the list of events give the use the
 * checkout asks and that the purchase saves no card, and the purchase of seats then opened answers the
 * same, whether a visitor, a nonmember or a member starts it (the member's register with another card) or a
 * waiting list's offer is taken. A free event with no fee, one registered for elsewhere or not at all, and
 * the short answer say nothing of it. Money moves, so each case has its test.
 */
final class EventCheckoutUseTest extends WaitlistTestCase
{
    public function test_a_paid_event_to_a_visitor_asks_single_payments_and_the_purchase_it_starts_agrees(): void
    {
        $event = $this->openClass();

        $this->assertSame(['singlePayments', false], $this->checkoutOf($this->readEvent($event)));
        $this->assertSame(['singlePayments', false], $this->startedCheckout($this->buy($event, $this->nonmember())));
    }

    public function test_a_paid_event_to_a_member_asks_single_payments_in_the_read_and_the_list_and_their_purchase_with_another_card_agrees(): void
    {
        $event = $this->openClass();
        [, $as] = $this->signedIn(person: $this->member());

        $this->assertSame(['singlePayments', false], $this->checkoutOf($this->readEvent($event, $as)));
        $this->assertSame(['singlePayments', false], $this->listedCheckoutOf($event, $as), 'The list answers as the read.');
        $this->assertSame(['singlePayments', false], $this->startedCheckout($this->buy($event, [], $as)));
    }

    public function test_taking_a_waiting_list_s_offer_opens_a_purchase_that_agrees_with_the_event(): void
    {
        [$event, [$registration]] = $this->fullClass();
        $member = $this->member();
        [, $as] = $this->signedIn(person: $member);
        $id = (string) $this->join($event, [], $as)->assertStatus(201)->json('id');
        $this->cancelOne($registration);
        $this->offerSeats();

        $this->assertSame(['singlePayments', false], $this->checkoutOf($this->readEvent($event, $as)));
        $taken = $this->callOperation('POST', '/api/v1/eventWaitlistEntries/'.$id.'/purchases', [], [...$as, 'Idempotency-Key' => 'take-'.$this->unknownId()->value]);
        $this->assertSame(['singlePayments', false], $this->startedCheckout($taken));
    }

    public function test_a_materials_fee_alone_is_paid_for_and_asks_the_checkout(): void
    {
        $event = $this->openClass(nonmember: 0, member: 0, materials: 800);
        [, $as] = $this->signedIn(person: $this->member());

        $this->assertSame(['singlePayments', false], $this->checkoutOf($this->readEvent($event, $as)));
        $this->assertSame(['singlePayments', false], $this->startedCheckout($this->buy($event, [], $as)));
    }

    public function test_an_event_free_to_members_and_priced_to_nonmembers_gives_the_fields_to_a_member_too(): void
    {
        $event = $this->openClass(nonmember: 4000, member: 0);
        [, $as] = $this->signedIn(person: $this->member());

        $this->assertSame(['singlePayments', false], $this->checkoutOf($this->readEvent($event, $as)), 'A member is told what a purchase of seats asks, though their own seat is free.');
        $this->assertSame(['singlePayments', false], $this->checkoutOf($this->readEvent($event)));
    }

    public function test_an_event_with_a_member_s_price_alone_gives_the_fields_to_a_nonmember_and_a_visitor_and_their_purchases_agree(): void
    {
        $event = $this->memberPriceAlone(2000);
        [, $nonmember] = $this->signedIn(person: $this->people->withSignIn());

        $read = $this->readEvent($event, $nonmember);
        $this->assertNull($read->json('pricingLevels.0.nonmemberPrice'), 'The event has no nonmember\'s price.');
        $this->assertSame(['singlePayments', false], $this->checkoutOf($read));
        $this->assertSame(['singlePayments', false], $this->checkoutOf($this->readEvent($event)));
        $this->assertSame(['singlePayments', false], $this->startedCheckout($this->buy($event, [], $nonmember)));
        $this->assertSame(['singlePayments', false], $this->startedCheckout($this->buy($event, $this->nonmember())));
    }

    public function test_a_free_event_with_no_fee_says_nothing_of_a_checkout(): void
    {
        $event = $this->openClass(nonmember: 0, member: 0);

        $this->assertSame([null, null], $this->checkoutOf($this->readEvent($event, $this->signedIn(person: $this->member())[1])));
        $this->assertSame([null, null], $this->checkoutOf($this->readEvent($event)));
    }

    public function test_an_event_nobody_registers_for_says_nothing_of_a_checkout(): void
    {
        $event = $this->openClass();
        $changed = $this->app->make(EventRepository::class)->change($event, new EventInput(['registration'], registration: EventRegistration::None));
        $this->assertInstanceOf(Event::class, $changed);

        $read = $this->readEvent($event);
        $this->assertSame(EventRegistration::None->value, $read->json('registration'));
        $this->assertSame([null, null], $this->checkoutOf($read));
    }

    public function test_the_short_answer_says_nothing_of_a_checkout(): void
    {
        $event = $this->membersClass();

        $read = $this->readEvent($event);
        $this->assertFalse($read->json('whole'));
        $this->assertSame([null, null], $this->checkoutOf($read));
        $this->assertSame(['singlePayments', false], $this->checkoutOf($this->readEvent($event, $this->signedIn(person: $this->member())[1])), 'A member is answered the whole event.');
    }

    /**
     * A published event for everyone with a member's price alone and no nonmember's price, as an imported
     * event may carry, which charges a nonmember the member's price. The book asks both of an event it
     * makes, so the nonmember's price is taken off its level, as an import leaves it.
     *
     * @param  int  $member  The member's price, in minor units.
     */
    private function memberPriceAlone(int $member): Event
    {
        $event = $this->openClass(member: $member);
        $level = $this->stored(PricingLevel::class)->where('event_id', $event->id)->sole();
        DB::transaction(static function () use ($level): void {
            $level->nonmember_price_amount = null;
            $level->nonmember_price_currency = null;
            $level->save();
        });

        return $event;
    }

    /**
     * Read an event by its id, expecting it.
     *
     * @param  Event  $event  The event.
     * @param  array<string, string>  $headers  Who calls; nobody signed in where none.
     * @return TestResponse<Response>
     */
    private function readEvent(Event $event, array $headers = []): TestResponse
    {
        return $this->callOperation('GET', '/api/v1/events/'.$event->public_id, headers: $headers)->assertStatus(200);
    }

    /**
     * What an event answered says of its seats' checkout: its use and whether it saves the card, null for
     * each left out.
     *
     * @param  TestResponse<Response>  $response  A read of the event.
     * @return array{0: mixed, 1: mixed}
     */
    private function checkoutOf(TestResponse $response): array
    {
        $event = (array) $response->json();

        return [$event['checkoutUse'] ?? null, $event['savesMethod'] ?? null];
    }

    /**
     * What the list of events says of one event's seats' checkout.
     *
     * @param  Event  $event  The event.
     * @param  array<string, string>  $headers  Who calls.
     * @return array{0: mixed, 1: mixed}
     */
    private function listedCheckoutOf(Event $event, array $headers): array
    {
        $today = CarbonImmutable::now()->utc();
        $listed = $this->callOperation('GET', '/api/v1/events?from='.$today->subDay()->format('Y-m-d').'&until='.$today->addDays(30)->format('Y-m-d').'&categoryId='.$this->category->id, headers: $headers)->assertStatus(200);
        foreach ((array) $listed->json('items') as $item) {
            if (is_array($item) && ($item['id'] ?? null) === $event->public_id) {
                return [$item['checkoutUse'] ?? null, $item['savesMethod'] ?? null];
            }
        }
        $this->fail('The event is in the list.');
    }

    /**
     * What a purchase of seats just opened says of its checkout.
     *
     * @param  TestResponse<Response>  $started  The answer that opened it.
     * @return array{0: mixed, 1: mixed}
     */
    private function startedCheckout(TestResponse $started): array
    {
        $started->assertStatus(201);

        return [$started->json('purchase.checkoutUse'), $started->json('purchase.savesMethod')];
    }
}
