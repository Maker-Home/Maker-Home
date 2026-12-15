<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Enums\Catalogue\Permission;
use App\Enums\Sessions\WaitlistMode;
use App\Models\People\Person;
use App\Models\Sessions\Session;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\Registrations\WaitlistNotices;
use App\Services\Sessions\SessionRepository;
use App\Support\IntegrationKeys\MadeKey;
use App\Support\Registrations\RegistrationSettings;
use App\Support\Sessions\SessionInput;
use App\Support\Sessions\WaitlistSettings;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * A waiting list that tells everyone (docs/design.md EVT-31, EVT-6): a seat that frees is told once to each
 * person waiting, no offer is made and nothing is held; whoever signs up first by the ordinary registration
 * or purchase has it and leaves the list, the others keep their places and are told again at the next
 * opening; for the setting's minutes the seat is for those waiting alone. A session follows the
 * organization's default unless it states its own way, and a change of way leaves a live offer to its end.
 */
final class WaitlistEveryoneTest extends WaitlistTestCase
{
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->settings->set(WaitlistSettings::MODE, WaitlistMode::Everyone->value);
    }

    public function test_a_seat_that_frees_with_three_waiting_tells_each_once_holds_nothing_and_the_first_to_register_has_it(): void
    {
        $this->settings->set(RegistrationSettings::WAITLIST_ENTRIES_PER_ADDRESS, 3);
        [$session, [$registration]] = $this->fullClass();
        $waiting = [$this->member(), $this->member(), $this->member()];
        $ids = array_map(fn (Person $person): string => $this->joinAs($session, $person), $waiting);
        $this->cancelOne($registration);

        $this->offerSeats();
        $this->sendNotices();

        foreach ($ids as $id) {
            $this->assertNull($this->entry($id)->offer_expires_at, 'No offer is made.');
            $this->assertSame(1, $this->told($id), 'Each is told once.');
        }
        $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id)->assertStatus(200)->assertJsonPath('seats.left', 1)->assertJsonPath('waitlistMode', 'everyone');
        // The job offers the seats of every session of the run, so the notice read is one of this class's own.
        $opened = array_values(array_filter($this->notifier->sent, static fn (array $sent): bool => $sent['key'] === WaitlistNotices::OPENED && str_starts_with($sent['origin'], WaitlistNotices::OPENED.'.'.$ids[0].'.')))[0]['target'];
        $this->assertSame(self::FRONTEND.'/sessions/'.$session->public_id, $opened->parameters['sessionLink'] ?? null, 'The notice links to the event.');
        $this->assertSame([], $opened->secrets);

        $this->register($session, $waiting[1])->assertStatus(201);
        $this->register($session, $waiting[0])->assertStatus(409)->assertJsonPath('error.code', 'sessionFull');

        $this->assertSame('accepted', $this->entry($ids[1])->ended_as?->value, 'The first to register is off the list.');
        $this->assertNull($this->entry($ids[0])->ended_at, 'The second keeps their place.');
        $this->assertNull($this->entry($ids[2])->ended_at);
    }

    public function test_nobody_is_told_twice_of_one_opening_and_everyone_is_told_again_at_the_next(): void
    {
        [$session, $registrations] = $this->fullClass(2);
        [$first, $second] = [$this->member(), $this->member()];
        [$firstId, $secondId] = [$this->joinAs($session, $first), $this->joinAs($session, $second)];
        $this->cancelOne($registrations[0]);
        $this->offerSeats();
        $this->offerSeats();
        $this->sendNotices();
        $this->assertSame([1, 1], [$this->told($firstId), $this->told($secondId)], 'Told once while the seat stays open.');

        $this->register($session, $first)->assertStatus(201);
        $this->cancelOne($registrations[1]);
        $this->offerSeats();
        $this->sendNotices();

        $this->assertSame(2, $this->told($secondId), 'The event was full again, so the next opening is told again.');
        $this->assertSame(1, $this->told($firstId), 'The one who took the seat is off the list.');
    }

    public function test_a_person_not_waiting_is_refused_within_the_time_and_takes_the_seat_after_it(): void
    {
        [$session, [$registration]] = $this->fullClass();
        $this->joinAs($session, $this->member());
        $this->cancelOne($registration);
        $this->offerSeats();
        $other = $this->member();
        [, $as] = $this->signedIn(person: $other);

        $this->register($session, $other)->assertStatus(409)->assertJsonPath('error.code', 'sessionFull');
        $this->assertStringStartsWith('A seat is open for the waiting list until ', (string) $this->register($session, $other)->json('error.message'));
        $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id, headers: $as)->assertJsonPath('yours.mayRegister', false)->assertJsonPath('yours.missing.code', 'sessionFull');
        $until = $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id)->assertStatus(200)->json('seats.reservedForWaitlistUntil');
        $this->assertIsString($until);
        $this->buy($session, $this->nonmember())->assertStatus(409)->assertJsonPath('error.code', 'sessionFull');

        $this->travelTo(CarbonImmutable::parse($until)->addSecond());

        $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id)->assertJsonPath('seats.reservedForWaitlistUntil', null);
        $this->register($session, $other)->assertStatus(201);
    }

    public function test_an_admin_registers_a_person_not_waiting_within_the_time(): void
    {
        [$session, [$registration]] = $this->fullClass();
        $this->joinAs($session, $this->member());
        $this->cancelOne($registration);
        $this->offerSeats();
        $other = $this->member();
        $this->register($session, $other)->assertStatus(409)->assertJsonPath('error.code', 'sessionFull');
        [, $asAdmin] = $this->signedIn([Permission::EventsSessionPurchaseDelete, Permission::EventsRegistrationCreate, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::EventsRegistrationCancel]);

        $this->callOperationFromRead('POST', '/api/v1/sessions/'.$session->public_id.'/registrations', ['personId' => $other->public_id, 'reason' => 'Promised a seat at the open house.', 'withoutCharge' => true], [...$asAdmin, 'Idempotency-Key' => 'admin-'.$this->unknownId()->value])
            ->assertStatus(201);
    }

    public function test_a_key_that_takes_the_open_seat_fills_the_event_so_the_next_opening_is_told_to_everyone_again(): void
    {
        [$session, $registrations] = $this->fullClass(2);
        [$firstId, $secondId] = [$this->joinAs($session, $this->member()), $this->joinAs($session, $this->member())];
        $this->cancelOne($registrations[0]);
        $this->offerSeats();
        $this->sendNotices();
        $this->assertSame([1, 1], [$this->told($firstId), $this->told($secondId)]);
        $maker = $this->people->person();
        $this->grantPermissionsTo($maker, [Permission::SystemIntegrationKeyCreate, Permission::SystemIntegrationKeyDelete, Permission::SystemIntegrationKeyEdit, Permission::SystemIntegrationKeyReplace, Permission::EventsSessionPurchaseDelete, Permission::EventsRegistrationCreate, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::EventsRegistrationCancel]);
        $made = DB::transaction(fn (): MadeKey => $this->app->make(IntegrationKeyService::class)->make('Registrations key '.$this->unknownId()->value, [Permission::EventsSessionPurchaseDelete, Permission::EventsRegistrationCreate, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::EventsRegistrationCancel], null, null, $maker->publicId()));

        $this->callOperationFromRead('POST', '/api/v1/sessions/'.$session->public_id.'/registrations', ['personId' => $this->member()->public_id, 'reason' => 'Promised a seat at the open house.', 'withoutCharge' => true], ['MH-Integration-Key' => $made->text->text(), 'Idempotency-Key' => 'key-'.$this->unknownId()->value])
            ->assertStatus(201);
        $this->cancelOne($registrations[1]);
        $this->offerSeats();
        $this->sendNotices();

        $this->assertSame([2, 2], [$this->told($firstId), $this->told($secondId)], 'The key filled the event, so the next opening is told to both again.');
        $this->assertSame([null, null], [$this->entry($firstId)->ended_at, $this->entry($secondId)->ended_at], 'Both keep their places.');
    }

    public function test_a_visitor_waiting_buys_the_open_seat_within_the_time_and_leaves_the_list(): void
    {
        [$session, [$registration]] = $this->fullClass();
        $body = $this->visitor();
        $id = (string) $this->join($session, $body)->assertStatus(201)->json('id');
        $this->cancelOne($registration);
        $this->offerSeats();

        $this->buy($session, $this->nonmember(['email' => $body['email']]))->assertStatus(201);

        $this->assertSame('accepted', $this->entry($id)->ended_as?->value);
        $this->assertNotNull($this->entry($id)->purchase_id);
    }

    public function test_a_person_not_waiting_takes_the_seat_at_once_where_the_setting_is_zero_or_nobody_waits(): void
    {
        [$waited, [$registration]] = $this->fullClass();
        $this->joinAs($waited, $this->member());
        $this->cancelOne($registration);
        $this->offerSeats();
        $this->settings->set(WaitlistSettings::WINDOW_MINUTES, 0);
        $this->register($waited, $this->member())->assertStatus(201);

        $this->settings->set(WaitlistSettings::WINDOW_MINUTES, WaitlistSettings::DEFAULT_WINDOW_MINUTES);
        [$nobody, [$other]] = $this->fullClass();
        $this->cancelOne($other);
        $this->offerSeats();
        $this->register($nobody, $this->member())->assertStatus(201);
    }

    public function test_a_new_event_follows_the_default_and_one_that_states_its_own_keeps_it_when_the_default_changes(): void
    {
        [, $admin] = $this->signedIn([Permission::EventsSessionCancel, Permission::EventsSessionCreate, Permission::EventsSessionEdit, Permission::EventsSessionPublish, Permission::EventsSessionRepeat, Permission::EventsSessionAreaView, Permission::EventsSessionChangeRequestListView, Permission::EventsSessionPublisherEdit, Permission::EventsSessionView, Permission::EventsSessionPublisherView]);
        $follows = $this->openClass();
        $own = $this->openClass();
        $this->callOperationFromRead('PATCH', '/api/v1/sessions/'.$own->public_id, ['waitlistMode' => 'everyone'], [...$admin, 'Idempotency-Key' => 'change-'.$this->unknownId()->value])->assertStatus(200);

        $this->callOperation('GET', '/api/v1/sessions/'.$follows->public_id, headers: $admin)->assertJsonPath('waitlistMode', 'everyone')->assertJsonPath('waitlistModeOwn', false);
        $this->settings->set(WaitlistSettings::MODE, WaitlistMode::InTurn->value);

        $this->callOperation('GET', '/api/v1/sessions/'.$follows->public_id, headers: $admin)->assertJsonPath('waitlistMode', 'inTurn')->assertJsonPath('waitlistModeOwn', false);
        $this->callOperation('GET', '/api/v1/sessions/'.$own->public_id, headers: $admin)->assertJsonPath('waitlistMode', 'everyone')->assertJsonPath('waitlistModeOwn', true);
        $this->callOperationFromRead('PATCH', '/api/v1/sessions/'.$own->public_id, ['waitlistMode' => null], [...$admin, 'Idempotency-Key' => 'change-'.$this->unknownId()->value])->assertStatus(200)
            ->assertJsonPath('waitlistMode', 'inTurn')->assertJsonPath('waitlistModeOwn', false);
    }

    public function test_a_live_offer_is_left_to_its_end_when_the_way_changes_and_a_change_to_in_turn_offers_an_open_seat(): void
    {
        [$session, [$registration]] = $this->fullClass();
        $this->way($session, WaitlistMode::InTurn);
        $firstId = $this->joinAs($session, $this->member());
        $secondId = $this->joinAs($session, $this->member());
        $this->cancelOne($registration);
        $this->offerSeats();
        $this->assertNotNull($this->entry($firstId)->offer_expires_at);

        $this->way($session, WaitlistMode::Everyone);
        $this->offerSeats();
        $this->sendNotices();
        $this->assertNotNull($this->entry($firstId)->offer_expires_at, 'The offer stands to its end.');
        $this->assertSame(0, $this->told($secondId), 'The seat is held by the offer, so none is open.');

        $this->travelTo(CarbonImmutable::instance($this->entry($firstId)->offer_expires_at ?? CarbonImmutable::now())->addSecond());
        $this->offerSeats();
        $this->sendNotices();
        $this->assertNull($this->entry($secondId)->offer_expires_at, 'What frees after is not offered in turn.');
        $this->assertSame([1, 1], [$this->told($firstId), $this->told($secondId)], 'It is told to everyone waiting.');

        $this->way($session, WaitlistMode::InTurn);
        $this->offerSeats();
        $this->assertNotNull($this->entry($firstId)->offer_expires_at, 'A change to in turn offers the open seat to the first.');
    }

    /**
     * Join a waiting list as a person signed in.
     *
     * @param  Session  $session  The session.
     * @param  Person  $person  Who joins.
     * @return string The place's id.
     */
    private function joinAs(Session $session, Person $person): string
    {
        [, $as] = $this->signedIn(person: $person);

        return (string) $this->join($session, [], $as)->assertStatus(201)->json('id');
    }

    /**
     * Register a person with their saved method, as they would.
     *
     * @param  Session  $session  The session.
     * @param  Person  $person  Who registers.
     * @return TestResponse<Response>
     */
    private function register(Session $session, Person $person): TestResponse
    {
        [, $as] = $this->signedIn(person: $person);

        return $this->callOperationFromRead('POST', '/api/v1/people/'.$person->public_id.'/registrations', ['sessionId' => $session->public_id, ...$this->shownTotal($session, $person)], [...$as, 'Idempotency-Key' => 'register-'.$this->unknownId()->value]);
    }

    /**
     * How many notices of a seat open a place was sent.
     *
     * @param  string  $entryId  The place's id.
     */
    private function told(string $entryId): int
    {
        return count(array_filter($this->notifier->sent, static fn (array $sent): bool => $sent['key'] === WaitlistNotices::OPENED && str_starts_with($sent['origin'], WaitlistNotices::OPENED.'.'.$entryId.'.')));
    }

    /**
     * Set the way a session's waiting list works.
     *
     * @param  Session  $session  The session.
     * @param  WaitlistMode  $mode  The way.
     */
    private function way(Session $session, WaitlistMode $mode): void
    {
        $this->assertInstanceOf(Session::class, $this->app->make(SessionRepository::class)->change($session, new SessionInput(['waitlistMode'], waitlistMode: $mode)));
    }
}
