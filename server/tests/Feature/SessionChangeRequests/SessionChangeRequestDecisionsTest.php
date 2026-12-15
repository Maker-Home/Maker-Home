<?php

declare(strict_types=1);

namespace Tests\Feature\SessionChangeRequests;

use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Enums\SessionChangeRequests\SessionChangeRequestState;
use App\Enums\Sessions\ProgramAudience;
use App\Enums\Sessions\SessionPlaceType;
use App\Listeners\Registrations\CancelRegistrationsOfCanceledSession;
use App\Listeners\Registrations\TellRegistrationsOfMovedSession;
use App\Models\PaymentReports\RefundOrder;
use App\Models\Registrations\Registration;
use App\Models\SessionChangeRequests\SessionChangeRequest;
use App\Models\Sessions\Session;
use App\Services\Registrations\RegistrationNotices;
use App\Services\SessionChangeRequests\SessionChangeRequestNotices;
use App\Services\Sessions\SessionRepository;
use App\Support\Hooks\HookAnnouncement;
use App\Support\Sessions\BookedAreaInput;
use App\Support\Sessions\SessionPlaceInput;
use App\Support\Sessions\SessionSchedule;
use App\Support\Sessions\SessionTimesInput;
use Carbon\CarbonImmutable;
use Database\Fixtures\AreaFixture;
use Database\Fixtures\SessionFixture;
use Illuminate\Support\Facades\DB;

/**
 * What an admin's decision on a request to move or cancel a class does (docs/design.md EVT-8, EVT-11,
 * EVT-25): the critical test set for the money and the change. An approved move changes the times and
 * the area exactly as asked and tells who is registered as a move does; a move to a time its area is held
 * is answered as a double booking and changes nothing until it is allowed; an approved cancel carries the
 * request's reason and refunds as a cancel does, and gives back once for a registration canceled before
 * it; the admin may give the words everyone registered is told, and the request keeps the instructor's; an
 * approval refused for something of the request names no field; a decline changes nothing; and the
 * instructor is told either way, in the catalogue's words.
 */
final class SessionChangeRequestDecisionsTest extends SessionChangeRequestsTestCase
{
    /** What an admin who runs sessions and decides change requests holds. */
    private const array EVENTS_ADMIN = [Permission::EventsSessionChangeRequestApprove, Permission::EventsSessionChangeRequestDecline, Permission::EventsSessionChangeRequestView, Permission::EventsSessionChangeRequestListView, Permission::EventsSessionView, Permission::EventsSessionEdit, Permission::EventsSessionCancel, Permission::EventsSessionCreate, Permission::EventsSessionPublish, Permission::EventsSessionPublisherView, Permission::MembersPersonView, Permission::MembersPersonPhotoView];

    public function test_an_approved_move_changes_the_times_and_the_area_as_asked_and_tells_who_is_registered(): void
    {
        [$session, $teacher] = $this->taughtClass(10);
        $registration = $this->registered($session);
        $area = $this->ground->area();
        $body = $this->moveBody($session, 3, $area->id);
        $id = (string) $this->ask($session, $body, $this->signedIn(person: $teacher)[1])->assertStatus(201)->json('id');

        $this->approve($id, $this->sessionsAdmin())->assertStatus(200)->assertJsonPath('state', 'approved');

        $stored = $this->stored(Session::class)->whereKey($session->id)->sole();
        $this->assertSame([$body['startsAt'], self::iso($session->ends_at->addDays(3))], [self::iso($stored->starts_at), self::iso($stored->ends_at)]);
        $this->assertSame([$area->key, 'I am away that week.'], [$this->firstAreaKey($stored), $stored->move_reason]);
        $this->assertSame([['startsAt', 'endsAt', 'areas']], array_map(static fn (object $row): mixed => json_decode((string) $row->changed_fields, true), DB::table('hook_outbox')->where('name', HookName::SessionChanged->value)->whereRaw("ids->>'sessionId' = ?", [$session->public_id])->get()->all()));
        $this->app->make(TellRegistrationsOfMovedSession::class)->handle(new HookAnnouncement($this->unknownId(), HookName::SessionChanged, HookAnnouncement::VERSION, CarbonImmutable::now()->toDateTimeImmutable(), ['sessionId' => $session->public_id], ['startsAt', 'endsAt', 'areas'], [], null, null, null));
        $this->assertContains(RegistrationNotices::CHANGED, $this->noticesFor($registration->public_id));
    }

    public function test_a_move_to_a_time_its_area_is_held_changes_nothing_until_a_double_booking_is_allowed(): void
    {
        [$session, $teacher] = $this->taughtClass(10);
        $area = $this->ground->area();
        $this->sessions->event('Another class', [$this->category], SessionFixture::area($area), $session->starts_at->addDays(3)->toDateTimeImmutable(), ['programId' => $this->ground->membersProgram($this->money(0), 10)->id, 'audience' => ProgramAudience::Members]);
        $id = (string) $this->ask($session, $this->moveBody($session, 3, $area->id), $this->signedIn(person: $teacher)[1])->assertStatus(201)->json('id');
        $admin = $this->sessionsAdmin();

        $this->approve($id, $admin)->assertStatus(409)->assertJsonPath('error.code', 'areaClash');

        $this->assertSame(SessionChangeRequestState::Pending, $this->stored(SessionChangeRequest::class)->where('public_id', $id)->sole()->state);
        $this->assertTrue($this->storedSession($session)->starts_at->equalTo($session->starts_at), 'Nothing was moved.');
        $this->approve($id, $admin, ['allowDoubleBooking' => true])->assertStatus(200)->assertJsonPath('state', 'approved');
        $this->assertTrue($this->storedSession($session)->starts_at->equalTo($session->starts_at->addDays(3)));
    }

    public function test_an_approved_move_of_a_class_that_holds_attendance_is_refused_and_changes_nothing(): void
    {
        $session = $this->aClass(2);
        $teacher = $this->people->withSignIn();
        $this->teach($session, [$teacher]);
        $registration = $this->registered($session);
        $id = (string) $this->ask($session, $this->moveBody($session, 1), $this->signedIn(person: $teacher)[1])->assertStatus(201)->json('id');
        $this->travelTo($session->starts_at);
        $this->checkIn($session, $registration, $this->signedIn(person: $teacher)[1])->assertStatus(201);

        $this->approve($id, $this->sessionsAdmin())->assertStatus(409)->assertJsonPath('error.code', 'attendanceTaken');

        $this->assertSame(SessionChangeRequestState::Pending, $this->stored(SessionChangeRequest::class)->where('public_id', $id)->sole()->state);
        $this->assertTrue($this->storedSession($session)->starts_at->equalTo($session->starts_at), 'Nothing was moved.');
    }

    public function test_an_approved_cancel_carries_the_reason_and_refunds_as_a_cancel_does(): void
    {
        $session = $this->membersClass(seats: 4, price: 2500);
        $teacher = $this->people->withSignIn();
        $this->teach($session, [$teacher]);
        $member = $this->member();
        $registration = $this->registrations->registered($session, $member)->registrations[0];
        $this->work();
        $id = (string) $this->ask($session, ['type' => 'cancel', 'reason' => 'I broke my wrist.'], $this->signedIn(person: $teacher)[1])->assertStatus(201)->json('id');
        [$admin, $as] = $this->signedIn(self::EVENTS_ADMIN);

        $this->approve($id, $as)->assertStatus(200)->assertJsonPath('decidedBy.id', $admin->public_id);

        $stored = $this->stored(Session::class)->whereKey($session->id)->sole();
        $this->assertNotNull($stored->canceled_at);
        $this->assertSame('I broke my wrist.', $stored->cancel_reason);
        $this->assertSame([$admin->public_id], DB::table('hook_outbox')->where('name', HookName::SessionCanceled->value)->whereRaw("ids->>'sessionId' = ?", [$session->public_id])->pluck('caused_by_person')->all(), 'Announced as the admin\'s cancel.');
        $this->app->make(CancelRegistrationsOfCanceledSession::class)->handle(new HookAnnouncement($this->unknownId(), HookName::SessionCanceled, HookAnnouncement::VERSION, CarbonImmutable::now()->toDateTimeImmutable(), ['sessionId' => $session->public_id], [], [], null, $admin->public_id, null));
        $this->assertNotNull($this->stored(Registration::class)->whereKey($registration->id)->sole()->canceled_at);
        $this->assertSame(2500, (int) $this->stored(RefundOrder::class)->where('person_id', $member->id)->sole()->amount);

        $this->assertSame(1, $this->sendNotices($id));
        $sent = end($this->notifier->sent);
        $this->assertIsArray($sent);
        $this->assertSame([SessionChangeRequestNotices::APPROVED, $teacher->id], [$sent['key'], $sent['target']->recipient->person?->id]);
        $this->assertSame('cancel it', $sent['target']->parameters['asked']);
    }

    public function test_the_admin_gives_the_words_everyone_registered_is_told_and_the_request_keeps_the_instructors(): void
    {
        [$moved, $movedTeacher] = $this->taughtClass(10);
        $moveId = (string) $this->ask($moved, $this->moveBody($moved, 3), $this->signedIn(person: $movedTeacher)[1])->json('id');
        [$canceled, $canceledTeacher] = $this->taughtClass(12);
        $cancelId = (string) $this->ask($canceled, ['type' => 'cancel', 'reason' => 'I broke my wrist.'], $this->signedIn(person: $canceledTeacher)[1])->json('id');
        $admin = $this->sessionsAdmin();

        $this->approve($moveId, $admin, ['reason' => 'The class moves a few days on.'])->assertStatus(200)->assertJsonPath('reason', 'I am away that week.');
        $this->approve($cancelId, $admin, ['reason' => 'The instructor cannot teach it.'])->assertStatus(200)->assertJsonPath('reason', 'I broke my wrist.');
        $this->approve($moveId, $admin, ['reason' => str_repeat('a', 501)])->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['reason']]]);

        $this->assertSame('The class moves a few days on.', $this->stored(Session::class)->whereKey($moved->id)->sole()->move_reason);
        $this->assertSame('The instructor cannot teach it.', $this->stored(Session::class)->whereKey($canceled->id)->sole()->cancel_reason);
        $this->assertSame(['I am away that week.', 'I broke my wrist.'], array_map(fn (string $id): ?string => $this->stored(SessionChangeRequest::class)->where('public_id', $id)->sole()->reason, [$moveId, $cancelId]));
    }

    public function test_an_approval_into_an_area_retired_since_keeps_its_code_and_words_names_no_field_and_the_request_waits(): void
    {
        [$session, $teacher] = $this->taughtClass(10);
        $area = $this->ground->area('Area two');
        $id = (string) $this->ask($session, $this->moveBody($session, 3, $area->id), $this->signedIn(person: $teacher)[1])->assertStatus(201)->json('id');
        $this->app->make(AreaFixture::class)->retire($area);

        $this->approve($id, $this->sessionsAdmin())->assertStatus(422)->assertJsonPath('error.code', 'unknownReference')->assertJsonPath('error.fields', []);

        $this->assertSame(SessionChangeRequestState::Pending, $this->stored(SessionChangeRequest::class)->where('public_id', $id)->sole()->state);
    }

    public function test_an_approved_cancel_gives_back_once_for_a_registration_canceled_before_it(): void
    {
        $session = $this->membersClass(seats: 4, price: 2500);
        $teacher = $this->people->withSignIn();
        $this->teach($session, [$teacher]);
        $member = $this->member();
        $registration = $this->registrations->registered($session, $member)->registrations[0];
        $this->work();
        $this->callOperationFromRead('POST', '/api/v1/registrations/'.$registration->public_id.'/cancel', [], [...$this->signedIn(person: $member)[1], 'Idempotency-Key' => 'cancel-'.$this->unknownId()->value])->assertStatus(200);
        $this->assertSame(1, $this->stored(RefundOrder::class)->where('person_id', $member->id)->count());
        // Another stays signed up, so the request waits for an admin.
        $this->registrations->registered($session, $this->member());
        $this->work();
        $id = (string) $this->ask($session, ['type' => 'cancel', 'reason' => 'I broke my wrist.'], $this->signedIn(person: $teacher)[1])->assertStatus(201)->json('id');
        [$admin, $as] = $this->signedIn(self::EVENTS_ADMIN);

        $this->approve($id, $as)->assertStatus(200);
        $this->app->make(CancelRegistrationsOfCanceledSession::class)->handle(new HookAnnouncement($this->unknownId(), HookName::SessionCanceled, HookAnnouncement::VERSION, CarbonImmutable::now()->toDateTimeImmutable(), ['sessionId' => $session->public_id], [], [], null, $admin->public_id, null));

        $this->assertSame(1, $this->stored(RefundOrder::class)->where('person_id', $member->id)->count(), 'Given back once.');
    }

    public function test_a_decline_changes_nothing_and_tells_the_instructor_the_admins_words(): void
    {
        [$session, $teacher] = $this->taughtClass(10);
        $id = (string) $this->ask($session, $this->moveBody($session), $this->signedIn(person: $teacher)[1])->assertStatus(201)->json('id');

        $this->decline($id, $this->sessionsAdmin())->assertStatus(200)->assertJsonPath('state', 'declined')->assertJsonPath('declineReason', 'Another class holds the area then.');

        $this->assertTrue($this->storedSession($session)->starts_at->equalTo($session->starts_at));
        $this->assertNull($this->stored(Session::class)->whereKey($session->id)->sole()->moved_at);
        $this->assertSame([SessionChangeRequestNotices::DECLINED], $this->noticesOf($id));
        $this->assertSame(1, $this->sendNotices($id));
        $sent = end($this->notifier->sent);
        $this->assertIsArray($sent);
        $this->assertSame(SessionChangeRequestNotices::DECLINED, $sent['key']);
        $this->assertSame('Another class holds the area then.', $sent['target']->parameters['reason']);
        $this->assertStringStartsWith('move it to ', $sent['target']->parameters['asked']);
    }

    public function test_the_notices_go_by_the_persons_channels_and_cannot_be_turned_off(): void
    {
        foreach (SessionChangeRequestNotices::entries() as $entry) {
            $this->assertFalse($entry->canBeTurnedOff, $entry->key);
            $this->assertNull($entry->hook, $entry->key);
        }
        $this->assertSame([SessionChangeRequestNotices::APPROVED, SessionChangeRequestNotices::DECLINED], array_map(static fn (object $entry): string => $entry->key, SessionChangeRequestNotices::entries()));
    }

    public function test_a_class_moved_or_canceled_by_an_admin_withdraws_its_waiting_request_and_sends_nothing(): void
    {
        $book = $this->app->make(SessionRepository::class);
        [$moved, $movedTeacher] = $this->taughtClass(10);
        $movedId = (string) $this->ask($moved, ['type' => 'cancel', 'reason' => 'I have to be away.'], $this->signedIn(person: $movedTeacher)[1])->json('id');
        [$canceled, $canceledTeacher] = $this->taughtClass(12);
        $canceledId = (string) $this->ask($canceled, $this->moveBody($canceled), $this->signedIn(person: $canceledTeacher)[1])->json('id');

        $this->assertInstanceOf(Session::class, $book->schedule($moved, SessionSchedule::whole(new SessionTimesInput($moved->starts_at->addDay()->toDateTimeImmutable(), $moved->ends_at->addDay()->toDateTimeImmutable(), [new BookedAreaInput($this->ground->area()->id)]), new SessionPlaceInput(SessionPlaceType::Area), 'The room is being painted.')));
        $this->assertInstanceOf(Session::class, $book->cancel($canceled, 'The room flooded.'));

        foreach ([$movedId, $canceledId] as $id) {
            $stored = $this->stored(SessionChangeRequest::class)->where('public_id', $id)->sole();
            $this->assertSame([SessionChangeRequestState::Withdrawn, null], [$stored->state, $stored->decided_by_person_id]);
            $this->assertSame([], $this->noticesOf($id));
        }
    }
}
