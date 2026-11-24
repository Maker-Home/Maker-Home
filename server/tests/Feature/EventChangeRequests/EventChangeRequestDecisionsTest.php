<?php

declare(strict_types=1);

namespace Tests\Feature\EventChangeRequests;

use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Enums\EventChangeRequests\EventChangeRequestState;
use App\Enums\Events\EventAudience;
use App\Enums\Events\EventPlaceType;
use App\Listeners\Registrations\CancelRegistrationsOfCanceledEvent;
use App\Listeners\Registrations\TellRegistrationsOfMovedEvent;
use App\Models\EventChangeRequests\EventChangeRequest;
use App\Models\Events\Event;
use App\Models\PaymentReports\RefundOrder;
use App\Models\Registrations\Registration;
use App\Services\EventChangeRequests\EventChangeRequestNotices;
use App\Services\Events\EventBook;
use App\Services\Registrations\RegistrationNotices;
use App\Support\Events\EventPlaceInput;
use App\Support\Events\EventSchedule;
use App\Support\Events\MeetingInput;
use App\Support\Hooks\HookAnnouncement;
use Carbon\CarbonImmutable;
use Database\Fixtures\AreaFixture;
use Database\Fixtures\EventFixture;
use Illuminate\Support\Facades\DB;

/**
 * What an admin's decision on a request to move or cancel a class does (docs/design.md EVT-8, EVT-11,
 * EVT-25): the critical test set for the money and the change. An approved move changes the meetings and
 * the area exactly as asked and tells who is registered as a move does; a move to a time its area is held
 * is answered as a double booking and changes nothing until it is allowed; an approved cancel carries the
 * request's reason and refunds as a cancel does, and gives back once for a registration canceled before
 * it; the admin may give the words everyone registered is told, and the request keeps the instructor's; an
 * approval refused for something of the request names no field; a decline changes nothing; and the
 * instructor is told either way, in the catalogue's words.
 */
final class EventChangeRequestDecisionsTest extends EventChangeRequestsTestCase
{
    public function test_an_approved_move_changes_the_meetings_and_the_area_as_asked_and_tells_who_is_registered(): void
    {
        [$event, $teacher] = $this->taughtClass(10);
        $registration = $this->registered($event);
        $area = $this->ground->area();
        $body = [...$this->moveBody($event, 3), 'areaId' => $area->id];
        $id = (string) $this->ask($event, $body, $this->signedIn(person: $teacher)[1])->assertStatus(201)->json('id');
        $meeting = $this->meetings($event)[0];

        $this->approve($id, $this->eventsAdmin())->assertStatus(200)->assertJsonPath('state', 'approved');

        $moved = $this->meetings($event);
        $this->assertCount(1, $moved);
        $this->assertSame([$meeting->public_id, $body['meetings'][0]['startsAt'], self::iso($meeting->ends_at->addDays(3))], [$moved[0]->public_id, self::iso($moved[0]->starts_at), self::iso($moved[0]->ends_at)]);
        $stored = $this->stored(Event::class)->whereKey($event->id)->sole();
        $this->assertSame([$area->key, 'I am away that week.'], [$stored->area_id, $stored->move_reason]);
        $this->assertSame([['place', 'meetings']], array_map(static fn (object $row): mixed => json_decode((string) $row->changed_fields, true), DB::table('hook_outbox')->where('name', HookName::EventChanged->value)->whereRaw("ids->>'eventId' = ?", [$event->public_id])->get()->all()));
        $this->app->make(TellRegistrationsOfMovedEvent::class)->handle(new HookAnnouncement($this->unknownId(), HookName::EventChanged, HookAnnouncement::VERSION, CarbonImmutable::now()->toDateTimeImmutable(), ['eventId' => $event->public_id], ['place', 'meetings'], [], null, null, null));
        $this->assertContains(RegistrationNotices::CHANGED, $this->noticesFor($registration->public_id));
    }

    public function test_a_move_to_a_time_its_area_is_held_changes_nothing_until_a_double_booking_is_allowed(): void
    {
        [$event, $teacher] = $this->taughtClass(10);
        $meeting = $this->meetings($event)[0];
        $area = $this->ground->area();
        $this->events->event('Another class', [$this->category], EventFixture::area($area), $meeting->starts_at->addDays(3)->toDateTimeImmutable(), ['courseId' => $this->ground->membersCourse($this->money(0), 10)->id, 'audience' => EventAudience::Members]);
        $id = (string) $this->ask($event, [...$this->moveBody($event, 3), 'areaId' => $area->id], $this->signedIn(person: $teacher)[1])->assertStatus(201)->json('id');
        $admin = $this->eventsAdmin();

        $this->approve($id, $admin)->assertStatus(409)->assertJsonPath('error.code', 'areaClash');

        $this->assertSame(EventChangeRequestState::Pending, $this->stored(EventChangeRequest::class)->where('public_id', $id)->sole()->state);
        $this->assertTrue($this->meetings($event)[0]->starts_at->equalTo($meeting->starts_at), 'Nothing was moved.');
        $this->approve($id, $admin, ['allowDoubleBooking' => true])->assertStatus(200)->assertJsonPath('state', 'approved');
        $this->assertTrue($this->meetings($event)[0]->starts_at->equalTo($meeting->starts_at->addDays(3)));
    }

    public function test_an_approved_move_that_would_remove_a_meeting_holding_attendance_is_refused_and_changes_nothing(): void
    {
        $event = $this->aClass(2, meetings: 2);
        $teacher = $this->people->withSignIn();
        $this->teach($event, [$teacher]);
        $registration = $this->registered($event);
        [$first, $second] = $this->meetings($event);
        $body = ['type' => 'move', 'reason' => 'One evening is enough.', 'meetings' => [['id' => $second->public_id, 'startsAt' => self::iso($second->starts_at)]]];
        $id = (string) $this->ask($event, $body, $this->signedIn(person: $teacher)[1])->assertStatus(201)->json('id');
        $this->travelTo($first->starts_at);
        $this->checkIn($event, $registration, $first, $this->signedIn(person: $teacher)[1])->assertStatus(201);

        $this->approve($id, $this->eventsAdmin())->assertStatus(409)->assertJsonPath('error.code', 'meetingHasAttendance');

        $this->assertSame(EventChangeRequestState::Pending, $this->stored(EventChangeRequest::class)->where('public_id', $id)->sole()->state);
        $this->assertCount(2, $this->meetings($event), 'Nothing was moved.');
    }

    public function test_an_approved_cancel_carries_the_reason_and_refunds_as_a_cancel_does(): void
    {
        $event = $this->membersClass(seats: 4, price: 2500);
        $teacher = $this->people->withSignIn();
        $this->teach($event, [$teacher]);
        $member = $this->member();
        $registration = $this->registrations->registered($event, $member)->registrations[0];
        $this->work();
        $id = (string) $this->ask($event, ['type' => 'cancel', 'reason' => 'I broke my wrist.'], $this->signedIn(person: $teacher)[1])->assertStatus(201)->json('id');
        [$admin, $as] = $this->signedIn([Permission::EventsEventCancel, Permission::EventsEventCreate, Permission::EventsEventEdit, Permission::EventsEventMarkPosted, Permission::EventsEventPublish, Permission::EventsEventRepeat, Permission::EventsEventAreaView, Permission::EventsEventChangeRequestListView, Permission::EventsEventPublisherEdit, Permission::EventsEventView, Permission::EventsEventPublisherView]);

        $this->approve($id, $as)->assertStatus(200)->assertJsonPath('decidedBy.id', $admin->public_id);

        $stored = $this->stored(Event::class)->whereKey($event->id)->sole();
        $this->assertNotNull($stored->canceled_at);
        $this->assertSame('I broke my wrist.', $stored->cancel_reason);
        $this->assertSame([$admin->public_id], DB::table('hook_outbox')->where('name', HookName::EventCanceled->value)->whereRaw("ids->>'eventId' = ?", [$event->public_id])->pluck('caused_by_person')->all(), 'Announced as the admin\'s cancel.');
        $this->app->make(CancelRegistrationsOfCanceledEvent::class)->handle(new HookAnnouncement($this->unknownId(), HookName::EventCanceled, HookAnnouncement::VERSION, CarbonImmutable::now()->toDateTimeImmutable(), ['eventId' => $event->public_id], [], [], null, $admin->public_id, null));
        $this->assertNotNull($this->stored(Registration::class)->whereKey($registration->id)->sole()->canceled_at);
        $this->assertSame(2500, (int) $this->stored(RefundOrder::class)->where('person_id', $member->id)->sole()->amount);

        $this->assertSame(1, $this->sendNotices($id));
        $sent = end($this->notifier->sent);
        $this->assertIsArray($sent);
        $this->assertSame([EventChangeRequestNotices::APPROVED, $teacher->id], [$sent['key'], $sent['target']->recipient->person?->id]);
        $this->assertSame('cancel it', $sent['target']->parameters['asked']);
    }

    public function test_the_admin_gives_the_words_everyone_registered_is_told_and_the_request_keeps_the_instructors(): void
    {
        [$moved, $movedTeacher] = $this->taughtClass(10);
        $moveId = (string) $this->ask($moved, $this->moveBody($moved, 3), $this->signedIn(person: $movedTeacher)[1])->json('id');
        [$canceled, $canceledTeacher] = $this->taughtClass(12);
        $cancelId = (string) $this->ask($canceled, ['type' => 'cancel', 'reason' => 'I broke my wrist.'], $this->signedIn(person: $canceledTeacher)[1])->json('id');
        $admin = $this->eventsAdmin();

        $this->approve($moveId, $admin, ['reason' => 'The class moves a few days on.'])->assertStatus(200)->assertJsonPath('reason', 'I am away that week.');
        $this->approve($cancelId, $admin, ['reason' => 'The instructor cannot teach it.'])->assertStatus(200)->assertJsonPath('reason', 'I broke my wrist.');
        $this->approve($moveId, $admin, ['reason' => str_repeat('a', 501)])->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['reason']]]);

        $this->assertSame('The class moves a few days on.', $this->stored(Event::class)->whereKey($moved->id)->sole()->move_reason);
        $this->assertSame('The instructor cannot teach it.', $this->stored(Event::class)->whereKey($canceled->id)->sole()->cancel_reason);
        $this->assertSame(['I am away that week.', 'I broke my wrist.'], array_map(fn (string $id): ?string => $this->stored(EventChangeRequest::class)->where('public_id', $id)->sole()->reason, [$moveId, $cancelId]));
    }

    public function test_an_approval_into_an_area_retired_since_keeps_its_code_and_words_names_no_field_and_the_request_waits(): void
    {
        [$event, $teacher] = $this->taughtClass(10);
        $area = $this->ground->area('Area two');
        $id = (string) $this->ask($event, [...$this->moveBody($event, 3), 'areaId' => $area->id], $this->signedIn(person: $teacher)[1])->assertStatus(201)->json('id');
        $this->app->make(AreaFixture::class)->retire($area);

        $this->approve($id, $this->eventsAdmin())->assertStatus(422)->assertJsonPath('error.code', 'unknownReference')->assertJsonPath('error.fields', []);

        $this->assertSame(EventChangeRequestState::Pending, $this->stored(EventChangeRequest::class)->where('public_id', $id)->sole()->state);
    }

    public function test_an_approved_cancel_gives_back_once_for_a_registration_canceled_before_it(): void
    {
        $event = $this->membersClass(seats: 4, price: 2500);
        $teacher = $this->people->withSignIn();
        $this->teach($event, [$teacher]);
        $member = $this->member();
        $registration = $this->registrations->registered($event, $member)->registrations[0];
        $this->work();
        $this->callOperationFromRead('POST', '/api/v1/eventRegistrations/'.$registration->public_id.'/cancel', [], [...$this->signedIn(person: $member)[1], 'Idempotency-Key' => 'cancel-'.$this->unknownId()->value])->assertStatus(200);
        $this->assertSame(1, $this->stored(RefundOrder::class)->where('person_id', $member->id)->count());
        // Another stays signed up, so the request waits for an admin.
        $this->registrations->registered($event, $this->member());
        $this->work();
        $id = (string) $this->ask($event, ['type' => 'cancel', 'reason' => 'I broke my wrist.'], $this->signedIn(person: $teacher)[1])->assertStatus(201)->json('id');
        [$admin, $as] = $this->signedIn([Permission::EventsEventCancel, Permission::EventsEventCreate, Permission::EventsEventEdit, Permission::EventsEventMarkPosted, Permission::EventsEventPublish, Permission::EventsEventRepeat, Permission::EventsEventAreaView, Permission::EventsEventChangeRequestListView, Permission::EventsEventPublisherEdit, Permission::EventsEventView, Permission::EventsEventPublisherView]);

        $this->approve($id, $as)->assertStatus(200);
        $this->app->make(CancelRegistrationsOfCanceledEvent::class)->handle(new HookAnnouncement($this->unknownId(), HookName::EventCanceled, HookAnnouncement::VERSION, CarbonImmutable::now()->toDateTimeImmutable(), ['eventId' => $event->public_id], [], [], null, $admin->public_id, null));

        $this->assertSame(1, $this->stored(RefundOrder::class)->where('person_id', $member->id)->count(), 'Given back once.');
    }

    public function test_a_decline_changes_nothing_and_tells_the_instructor_the_admins_words(): void
    {
        [$event, $teacher] = $this->taughtClass(10);
        $meeting = $this->meetings($event)[0];
        $id = (string) $this->ask($event, $this->moveBody($event), $this->signedIn(person: $teacher)[1])->assertStatus(201)->json('id');

        $this->decline($id, $this->eventsAdmin())->assertStatus(200)->assertJsonPath('state', 'declined')->assertJsonPath('declineReason', 'Another class holds the area then.');

        $this->assertTrue($this->meetings($event)[0]->starts_at->equalTo($meeting->starts_at));
        $this->assertNull($this->stored(Event::class)->whereKey($event->id)->sole()->moved_at);
        $this->assertSame([EventChangeRequestNotices::DECLINED], $this->noticesOf($id));
        $this->assertSame(1, $this->sendNotices($id));
        $sent = end($this->notifier->sent);
        $this->assertIsArray($sent);
        $this->assertSame(EventChangeRequestNotices::DECLINED, $sent['key']);
        $this->assertSame('Another class holds the area then.', $sent['target']->parameters['reason']);
        $this->assertStringStartsWith('move it to ', $sent['target']->parameters['asked']);
    }

    public function test_the_notices_go_by_the_persons_channels_and_cannot_be_turned_off(): void
    {
        foreach (EventChangeRequestNotices::entries() as $entry) {
            $this->assertFalse($entry->canBeTurnedOff, $entry->key);
            $this->assertNull($entry->hook, $entry->key);
        }
        $this->assertSame([EventChangeRequestNotices::APPROVED, EventChangeRequestNotices::DECLINED], array_map(static fn (object $entry): string => $entry->key, EventChangeRequestNotices::entries()));
    }

    public function test_a_class_moved_or_canceled_by_an_admin_withdraws_its_waiting_request_and_sends_nothing(): void
    {
        $book = $this->app->make(EventBook::class);
        [$moved, $movedTeacher] = $this->taughtClass(10);
        $movedId = (string) $this->ask($moved, ['type' => 'cancel', 'reason' => 'I have to be away.'], $this->signedIn(person: $movedTeacher)[1])->json('id');
        [$canceled, $canceledTeacher] = $this->taughtClass(12);
        $canceledId = (string) $this->ask($canceled, $this->moveBody($canceled), $this->signedIn(person: $canceledTeacher)[1])->json('id');
        $meeting = $this->meetings($moved)[0];

        $this->assertInstanceOf(Event::class, $book->schedule($moved, new EventSchedule([new MeetingInput($meeting->public_id, $meeting->starts_at->addDay()->toDateTimeImmutable(), $meeting->ends_at->addDay()->toDateTimeImmutable())], new EventPlaceInput(EventPlaceType::Area, areaId: $this->ground->area()->id), 'The room is being painted.')));
        $this->assertInstanceOf(Event::class, $book->cancel($canceled, 'The room flooded.'));

        foreach ([$movedId, $canceledId] as $id) {
            $stored = $this->stored(EventChangeRequest::class)->where('public_id', $id)->sole();
            $this->assertSame([EventChangeRequestState::Withdrawn, null], [$stored->state, $stored->decided_by_person_id]);
            $this->assertSame([], $this->noticesOf($id));
        }
    }
}
