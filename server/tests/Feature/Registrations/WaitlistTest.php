<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Contracts\People\PersonMerger;
use App\Enums\Catalogue\Permission;
use App\Models\People\Person;
use App\Models\Registrations\SessionWaitlistEntry;
use App\Services\Registrations\WaitlistLinks;
use App\Services\Registrations\WaitlistNotices;
use App\Support\Sessions\SeatsTaken;
use Carbon\CarbonImmutable;

/**
 * A session's waitlist (docs/design.md EVT-31, EVT-6, SEC-16, SEC-32): joining a full class, by a visitor
 * with an address or a member; the seats the list asks counted as taken, so the class reads full to
 * everyone else while anyone waits; a seat that frees offered at the job's next run to the first place
 * that fits, for a set time, and passed on when that runs out or the place leaves; taking it opening a
 * purchase that holds the seat until the offer ends; and the link of a place reaching that place alone.
 */
final class WaitlistTest extends WaitlistTestCase
{
    public function test_a_visitor_joins_a_full_class_is_given_the_first_fields_alone_and_told_once(): void
    {
        [$session] = $this->fullClass();
        $body = $this->visitor(2);

        $joined = $this->join($session, $body)->assertStatus(201)->assertHeader('Cache-Control', 'no-store');
        $again = $this->join($session, $body)->assertStatus(201);

        $this->assertSame(['id', 'etag', 'session', 'quantity', 'state'], array_keys((array) $joined->json()));
        $this->assertSame('waiting', $joined->json('state'));
        $this->assertSame($joined->json('id'), $again->json('id'), 'Joining twice with one address is the one place.');
        $this->assertSame(1, $this->stored(SessionWaitlistEntry::class)->where('session_id', $session->id)->count());
        $this->sendNotices();
        $this->assertCount(1, $this->notifier->to(WaitlistNotices::JOINED, (string) $body['email']), 'One message for joining twice.');
    }

    public function test_joining_refuses_a_class_with_seats_left_a_person_registered_and_more_places_than_one_address_holds(): void
    {
        $open = $this->openClass(seats: 3);
        [$session, [$registration]] = $this->fullClass();
        $registered = $this->stored(Person::class)->whereKey($registration->person_id)->sole();
        [, $asRegistered] = $this->signedIn(person: $registered);

        $this->join($open, $this->visitor())->assertStatus(409)->assertJsonPath('error.code', 'sessionNotFull')->assertJsonPath('error.message', 'There are seats left. Register instead.');
        $this->join($session, [], $asRegistered)->assertStatus(409)->assertJsonPath('error.code', 'alreadyRegistered');
        $this->join($session, ['quantity' => 1])->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
        $this->join($session, [...$this->visitor(), 'extra' => true])->assertStatus(400);
        $this->join($session, $this->visitor())->assertStatus(201);
        $this->join($session, $this->visitor())->assertStatus(201);
        $this->join($session, $this->visitor())->assertStatus(429)->assertJsonPath('error.code', 'overLimit');
    }

    public function test_with_one_place_waiting_and_a_seat_free_a_visitor_is_refused_and_the_class_reads_full(): void
    {
        [$session, [$registration]] = $this->fullClass();
        $this->join($session, $this->visitor())->assertStatus(201);

        $this->cancelOne($registration);

        $this->buy($session, $this->nonmember())->assertStatus(409)->assertJsonPath('error.code', 'sessionFull');
        $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id)->assertStatus(200)
            ->assertJsonPath('seats.left', 0)->assertJsonPath('seats.status', 'full')->assertJsonPath('seats.waitlistOpen', true);
    }

    public function test_a_cancel_leads_to_an_offer_at_the_next_run_and_a_place_that_asks_more_than_is_free_is_passed_over(): void
    {
        [$session, [$registration]] = $this->fullClass();
        $two = $this->join($session, $this->visitor(2))->assertStatus(201);
        $one = $this->join($session, $this->visitor(1))->assertStatus(201);
        $this->cancelOne($registration);

        $this->offerSeats();

        $this->assertNull($this->entry((string) $two->json('id'))->offer_expires_at, 'Two seats asked, one free: passed over.');
        $offered = $this->entry((string) $one->json('id'));
        $this->assertNotNull($offered->offer_expires_at);
        $this->assertFalse($offered->offer_shared);
        $this->sendNotices();
        $this->assertCount(1, $this->notifier->to(WaitlistNotices::OFFERED, (string) $offered->address));
    }

    public function test_a_purchase_that_ran_out_and_a_higher_limit_each_lead_to_an_offer(): void
    {
        $session = $this->openClass(seats: 1);
        $held = $this->buy($session, $this->nonmember())->assertStatus(201);
        $waiting = $this->join($session, $this->visitor())->assertStatus(201);
        $this->offerSeats();
        $this->assertNull($this->entry((string) $waiting->json('id'))->offer_expires_at, 'The seat is held by a purchase.');

        $this->travelTo(CarbonImmutable::instance($this->purchase((string) $held->json('purchase.id'))->expires_at)->addSecond());
        $this->offerSeats();
        $this->assertNotNull($this->entry((string) $waiting->json('id'))->offer_expires_at, 'The purchase ran out, and the seat is offered.');

        $more = $this->join($session, $this->visitor())->assertStatus(201);
        $this->programSeats($session, 2);
        $this->offerSeats();
        $this->assertNotNull($this->entry((string) $more->json('id'))->offer_expires_at, 'A higher limit is offered.');
    }

    public function test_an_offer_that_runs_out_passes_on_and_the_first_is_offered_a_later_seat_first(): void
    {
        [$session, $registrations] = $this->fullClass(2);
        $first = (string) $this->join($session, $this->visitor())->assertStatus(201)->json('id');
        $second = (string) $this->join($session, $this->visitor())->assertStatus(201)->json('id');
        $this->cancelOne($registrations[0]);
        $this->offerSeats();
        $this->assertNotNull($this->entry($first)->offer_expires_at);
        $this->assertNull($this->entry($second)->offer_expires_at);

        $this->travelTo(CarbonImmutable::instance($this->entry($first)->offer_expires_at ?? CarbonImmutable::now())->addSecond());
        $this->offerSeats();

        $this->assertNull($this->entry($first)->offer_expires_at, 'It ran out.');
        $this->assertSame(1, $this->entry($first)->offers_missed);
        $this->assertNotNull($this->entry($second)->offer_expires_at, 'It passed on.');
        $this->sendNotices();
        $this->assertCount(1, $this->notifier->to(WaitlistNotices::PASSED, (string) $this->entry($first)->address));
        $this->cancelOne($registrations[1]);
        $this->offerSeats();
        $this->assertNotNull($this->entry($first)->offer_expires_at, 'The first keeps their place and is offered the later seat first.');
    }

    public function test_an_offer_near_its_end_is_reminded_once_and_an_offer_no_longer_live_is_not_told(): void
    {
        [$session, [$registration]] = $this->fullClass();
        $id = (string) $this->join($session, $this->visitor())->assertStatus(201)->json('id');
        $this->cancelOne($registration);
        $this->offerSeats();
        $address = (string) $this->entry($id)->address;

        $this->travelTo(CarbonImmutable::instance($this->entry($id)->offer_expires_at ?? CarbonImmutable::now())->subHour());
        $this->offerSeats();
        $this->offerSeats();
        $this->sendNotices();

        $this->assertCount(1, $this->notifier->to(WaitlistNotices::REMINDER, $address), 'Reminded once.');
        $this->assertNotNull($this->entry($id)->offer_reminded_at);
        $this->assertCount(1, $this->notifier->to(WaitlistNotices::OFFERED, $address));
    }

    public function test_leaving_with_an_offer_passes_the_seat_on_at_once(): void
    {
        [$session, [$registration]] = $this->fullClass();
        $member = $this->member();
        [, $as] = $this->signedIn(person: $member);
        $mine = (string) $this->join($session, [], $as)->assertStatus(201)->json('id');
        $next = (string) $this->join($session, $this->visitor())->assertStatus(201)->json('id');
        $this->cancelOne($registration);
        $this->offerSeats();
        $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id, headers: $as)->assertJsonPath('yours.waitlistEntry.state', 'offered')->assertJsonPath('yours.mayRegister', true);

        $this->callOperationFromRead('DELETE', '/api/v1/sessionWaitlistEntries/'.$mine, headers: $as)->assertStatus(200)->assertJsonPath('state', 'left');

        $this->assertNotNull($this->entry($next)->offer_expires_at, 'The seat passed on in the same transaction.');
        $this->callOperationFromRead('DELETE', '/api/v1/sessionWaitlistEntries/'.$mine, headers: $as)->assertStatus(200)->assertJsonPath('state', 'left');
    }

    public function test_accepting_opens_a_purchase_that_expires_at_the_offers_end_and_the_seats_count_it_once(): void
    {
        [$session, [$registration]] = $this->fullClass();
        $id = (string) $this->join($session, $this->visitor())->assertStatus(201)->json('id');
        $this->cancelOne($registration);
        $this->offerSeats();
        $entry = $this->entry($id);
        $this->sendNotices();
        $token = $this->exchanged($this->secretIn(implode(' ', $this->notifier->to(WaitlistNotices::OFFERED, (string) $entry->address)[0]->values()), WaitlistLinks::PATH));
        $this->assertSame([$session->id => 1], $this->app->make(SeatsTaken::class)->of([$session->id]));

        $started = $this->callOperationFromRead('POST', '/api/v1/sessionWaitlistEntries/'.$id.'/purchases', ['name' => 'Sample Waiting'], [...$token, 'Idempotency-Key' => 'take-'.$this->unknownId()->value])
            ->assertStatus(201);

        $purchase = $this->purchase((string) $started->json('purchase.id'));
        $this->assertEquals($entry->offer_expires_at, $purchase->expires_at, 'The purchase holds the seat until the offer ends.');
        $this->assertSame('accepted', $this->entry($id)->ended_as?->value);
        $this->assertSame([$session->id => 1], $this->app->make(SeatsTaken::class)->of([$session->id]), 'The seat is counted once.');
        $this->pay((string) $started->json('purchase.id'), (string) $started->json('secret'));
        $this->assertSame([$session->id => 1], $this->app->make(SeatsTaken::class)->of([$session->id]));
    }

    public function test_a_place_that_took_its_seat_says_whether_its_purchase_is_open_paid_or_ended_unpaid(): void
    {
        [$session, [$first, $second]] = $this->fullClass(2);
        [, $asPaid] = $this->signedIn(person: $this->member());
        [, $asEnded] = $this->signedIn(person: $this->member());
        $paid = (string) $this->join($session, [], $asPaid)->assertStatus(201)->json('id');
        $ended = (string) $this->join($session, [], $asEnded)->assertStatus(201)->json('id');
        $this->cancelOne($first);
        $this->cancelOne($second);
        $this->offerSeats();
        $take = function (string $id, array $as): array {
            $started = $this->callOperationFromRead('POST', '/api/v1/sessionWaitlistEntries/'.$id.'/purchases', [], [...$as, 'Idempotency-Key' => 'take-'.$this->unknownId()->value])->assertStatus(201);
            $this->callOperation('GET', '/api/v1/sessionWaitlistEntries/'.$id, headers: $as)->assertStatus(200)->assertJsonPath('state', 'accepted')->assertJsonPath('purchaseState', 'open');

            return [(string) $started->json('purchase.id'), (string) $started->json('secret')];
        };
        [$paidPurchase, $paidSecret] = $take($paid, $asPaid);
        [$endedPurchase, $endedSecret] = $take($ended, $asEnded);

        $this->pay($paidPurchase, $paidSecret, headers: $asPaid);
        $this->callOperationFromRead('POST', '/api/v1/purchases/'.$endedPurchase.'/cancel', ['secret' => $endedSecret], $asEnded)->assertStatus(200);

        $this->callOperation('GET', '/api/v1/sessionWaitlistEntries/'.$paid, headers: $asPaid)->assertStatus(200)->assertJsonPath('purchaseState', 'paid');
        $this->callOperation('GET', '/api/v1/sessionWaitlistEntries/'.$ended, headers: $asEnded)->assertStatus(200)->assertJsonPath('purchaseState', 'endedUnpaid');
    }

    public function test_an_offer_that_ran_out_is_not_taken_and_an_email_is_malformed(): void
    {
        [$session, [$registration]] = $this->fullClass();
        $member = $this->member();
        [, $as] = $this->signedIn(person: $member);
        $id = (string) $this->join($session, [], $as)->assertStatus(201)->json('id');

        $this->callOperationFromRead('POST', '/api/v1/sessionWaitlistEntries/'.$id.'/purchases', [], [...$as, 'Idempotency-Key' => 'take-'.$this->unknownId()->value])
            ->assertStatus(409)->assertJsonPath('error.code', 'offerRanOut')->assertJsonPath('error.message', 'This seat is no longer held for you. You keep your place on the waitlist.');
        $this->callOperationFromRead('POST', '/api/v1/sessionWaitlistEntries/'.$id.'/purchases', ['email' => 'someone@example.org'], [...$as, 'Idempotency-Key' => 'take-'.$this->unknownId()->value])->assertStatus(400);
        $this->assertNull($this->entry($id)->ended_at);
        $this->cancelOne($registration);
        $this->offerSeats();
        $this->callOperationFromRead('POST', '/api/v1/people/'.$member->public_id.'/registrations', ['sessionId' => $session->public_id, ...$this->shownTotal($session, $member)], [...$as, 'Idempotency-Key' => 'register-'.$this->unknownId()->value])->assertStatus(201);
        $this->assertSame('accepted', $this->entry($id)->ended_as?->value, 'Registering with the saved card takes the seat.');
    }

    public function test_close_to_the_close_of_registration_every_place_that_fits_is_offered_together_and_the_first_to_take_it_has_it(): void
    {
        [$session, [$registration]] = $this->fullClass();
        $this->closeRegistrationAt($session, CarbonImmutable::now()->addHours(2)->toDateTimeImmutable());
        $first = (string) $this->join($session, $this->visitor())->assertStatus(201)->json('id');
        $second = (string) $this->join($session, $this->visitor())->assertStatus(201)->json('id');
        $this->cancelOne($registration);
        $this->offerSeats();
        $this->sendNotices();
        $words = implode(' ', $this->notifier->to(WaitlistNotices::OFFERED, (string) $this->entry($second)->address)[0]->values());
        $this->assertStringContainsString('It goes to the first person on the waitlist who takes it.', $words);
        $token = $this->exchanged($this->secretIn($words, WaitlistLinks::PATH));
        $firstToken = $this->exchanged($this->secretIn(implode(' ', $this->notifier->to(WaitlistNotices::OFFERED, (string) $this->entry($first)->address)[0]->values()), WaitlistLinks::PATH));

        $this->callOperationFromRead('POST', '/api/v1/sessionWaitlistEntries/'.$second.'/purchases', ['name' => 'Sample Second'], [...$token, 'Idempotency-Key' => 'take-'.$this->unknownId()->value])->assertStatus(201);

        $this->callOperationFromRead('POST', '/api/v1/sessionWaitlistEntries/'.$first.'/purchases', ['name' => 'Sample First'], [...$firstToken, 'Idempotency-Key' => 'take-'.$this->unknownId()->value])
            ->assertStatus(409)->assertJsonPath('error.code', 'offerRanOut');
        $this->assertNull($this->entry($first)->ended_at, 'The first keeps their place.');
    }

    public function test_opening_the_link_changes_nothing_and_its_token_reads_no_other_place(): void
    {
        [$session] = $this->fullClass();
        $id = (string) $this->join($session, $this->visitor())->assertStatus(201)->json('id');
        $other = (string) $this->join($session, $this->visitor())->assertStatus(201)->json('id');
        $before = $this->entry($id)->updated_at;
        $this->sendNotices();
        $token = $this->exchanged($this->secretIn(implode(' ', $this->notifier->to(WaitlistNotices::JOINED, (string) $this->entry($id)->address)[0]->values()), WaitlistLinks::PATH));

        $this->callOperation('GET', '/api/v1/sessionWaitlistEntries/'.$id, headers: $token)->assertStatus(200)->assertJsonPath('state', 'waiting')->assertJsonPath('position', 1);

        $this->assertEquals($before, $this->entry($id)->updated_at, 'Opening it changes nothing.');
        $this->callOperation('GET', '/api/v1/sessionWaitlistEntries/'.$other, headers: $token)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperationFromRead('DELETE', '/api/v1/sessionWaitlistEntries/'.$other, headers: $token)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->assertNull($this->entry($other)->ended_at);
    }

    public function test_another_persons_place_is_refused_and_an_admin_lists_and_removes_places(): void
    {
        [$session] = $this->fullClass();
        $member = $this->member();
        [, $as] = $this->signedIn(person: $member);
        [, $asOther] = $this->signedIn(person: $this->member());
        $id = (string) $this->join($session, [], $as)->assertStatus(201)->assertJsonPath('position', 1)->json('id');
        $this->join($session, $this->visitor())->assertStatus(201);
        [, $asAdmin] = $this->signedIn([Permission::EventsSessionPurchaseView, Permission::EventsRegistrationView, Permission::EventsSessionWaitlistEntryView, Permission::EventsSessionWaitlistEntryDelete, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::EventsRosterView]);

        $this->callOperation('GET', '/api/v1/sessionWaitlistEntries/'.$id, headers: $asOther)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('GET', '/api/v1/people/'.$member->public_id.'/sessionWaitlistEntries', headers: $asOther)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('GET', '/api/v1/people/'.$member->public_id.'/sessionWaitlistEntries', headers: $as)->assertStatus(200)->assertJsonPath('items.0.id', $id);
        $list = $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id.'/waitlistEntries', headers: $asAdmin)->assertStatus(200)->assertHeader('Cache-Control', 'no-store');
        $this->assertSame([1, 2], array_column((array) $list->json('items'), 'position'));
        $this->assertNotNull($list->json('items.1.email'));
        $this->assertSame(0, $list->json('items.1.offersMissed'));
        $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id.'/waitlistEntries', headers: $as)->assertStatus(403);
        $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id.'/waitlistEntries?state=nothing', headers: $asAdmin)->assertStatus(400);

        $this->callOperationFromRead('DELETE', '/api/v1/sessionWaitlistEntries/'.$id, headers: $asAdmin)->assertStatus(200)->assertJsonPath('state', 'left');
        $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id.'/waitlistEntries?state=left', headers: $asAdmin)->assertJsonPath('items.0.id', $id);
    }

    public function test_a_merge_ends_the_later_of_two_places_at_one_event_then_moves_the_person(): void
    {
        [$session] = $this->fullClass();
        $kept = $this->member();
        $merged = $this->people->person();
        [, $as] = $this->signedIn(person: $kept);
        [, $asMerged] = $this->signedIn(person: $merged);
        $first = (string) $this->join($session, [], $as)->assertStatus(201)->json('id');
        $later = (string) $this->join($session, [], $asMerged)->assertStatus(201)->json('id');

        $this->assertInstanceOf(Person::class, $this->app->make(PersonMerger::class)->merge($kept, $merged, $kept));

        $this->assertNull($this->entry($first)->ended_at);
        $this->assertSame('left', $this->entry($later)->ended_as?->value);
        $this->assertSame($kept->id, $this->entry($later)->person_id);
    }
}
