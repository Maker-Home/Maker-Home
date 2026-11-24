<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Listeners\Registrations\CheckInOnceSigned;
use App\Models\Documents\Document;
use App\Models\Events\Event;
use App\Models\Events\EventMeeting;
use App\Models\Registrations\EventCheckIn;
use App\Models\Registrations\EventNoShow;
use App\Models\Registrations\Registration;
use App\Services\Events\EventBook;
use App\Services\Events\EventDays;
use App\Services\Memberships\MembershipDays;
use App\Support\Hooks\HookAnnouncement;
use App\Support\Hooks\HookListeners;
use App\Support\PublicId;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Support\Agreements\TestAgreements;
use Tests\Support\Audit\AuditedModelCensus;

/**
 * Taking a class's attendance, one test for each behavior (docs/design.md EVT-9, EVT-10, AGR-6, POR-12): a
 * check-in and its answer and hook, late and left early, a no-show marked and cleared and a check-in that
 * clears it, the refusals that guard a state, the agreement that holds a check-in until the person signs,
 * the roster's row and counts, the person's own read, submitting with its repeat, a meeting that holds
 * attendance kept, a canceled class refused, and what the check-ins cost.
 */
final class AttendanceTest extends AttendanceTestCase
{
    public function test_the_tables_are_records_on_the_audit_path(): void
    {
        foreach (['event_check_ins', 'event_no_shows', 'event_registration_certifications'] as $table) {
            $this->assertContains($table, AuditedModelCensus::recordTables());
        }
        $this->assertSame([], AuditedModelCensus::tableFindings(['event_check_ins', 'event_no_shows', 'event_registration_certifications']));
    }

    public function test_a_person_is_checked_in_by_hand_announced_and_answered_and_marked_late_and_left_early(): void
    {
        $event = $this->aClass();
        $teacher = $this->people->withSignIn();
        $this->teach($event, [$teacher]);
        $registration = $this->registered($event);
        [$meeting] = $this->meetings($event);
        $this->travelTo($meeting->starts_at);
        [, $as] = $this->signedIn(person: $teacher);

        $made = $this->checkIn($event, $registration, $meeting, $as, ['late' => true])->assertStatus(201);

        $this->assertSame('no-store', $made->headers->get('Cache-Control'));
        $made->assertJsonPath('eventRegistrationId', $registration->public_id)->assertJsonPath('meetingId', $meeting->public_id)
            ->assertJsonPath('late', true)->assertJsonPath('leftEarly', false)->assertJsonPath('toSign', [])->assertJsonPath('guestCount', 0);
        $this->assertNotNull($made->json('checkedInAt'));
        $this->assertSame(1, $this->hooksOf('registration.checkedIn', $registration->public_id));

        $changed = $this->callOperationFromRead('PATCH', '/api/v1/eventCheckIns/'.$made->json('id'), ['late' => false, 'leftEarly' => true], $as)->assertStatus(200);
        $changed->assertJsonPath('late', false)->assertJsonPath('leftEarly', true);
        $this->checkIn($event, $registration, $meeting, $as)->assertStatus(409)->assertJsonPath('error.code', 'alreadyCheckedIn')->assertJsonPath('error.checkIn.id', $made->json('id'));

        $this->callOperationFromRead('DELETE', '/api/v1/eventCheckIns/'.$made->json('id'), headers: $as)->assertStatus(204);
        $this->assertFalse($this->stored(EventCheckIn::class)->where('event_registration_id', $registration->id)->exists());
    }

    public function test_a_registration_not_valid_is_refused_saying_which_and_nothing_is_written(): void
    {
        $event = $this->aClass(days: 3);
        $other = $this->aClass(days: 3);
        $registration = $this->registered($event);
        [$meeting] = $this->meetings($event);
        [$otherMeeting] = $this->meetings($other);
        $canceled = $this->registered($event);
        $this->registrations->canceled($canceled, $this->people->person());
        [, $early] = $this->signedIn([Permission::EventsEventSubmitAttendance, Permission::EventsEventAttendanceEdit, Permission::EventsEventCheckInDelete, Permission::EventsEventCheckInEdit, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::EventsEventCheckInCreate, Permission::EventsEventRegistrationSearchView, Permission::EventsEventRosterView, Permission::EventsEventView, Permission::EventsCheckInSignatureRequestCreate]);

        $this->checkIn($event, $registration, $meeting, $early)->assertStatus(409)->assertJsonPath('error.code', 'tooEarly');
        $this->travelTo($meeting->starts_at);
        [, $as] = $this->signedIn([Permission::EventsEventSubmitAttendance, Permission::EventsEventAttendanceEdit, Permission::EventsEventCheckInDelete, Permission::EventsEventCheckInEdit, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::EventsEventCheckInCreate, Permission::EventsEventRegistrationSearchView, Permission::EventsEventRosterView, Permission::EventsEventView, Permission::EventsCheckInSignatureRequestCreate]);
        $this->checkIn($other, $registration, $otherMeeting, $as)->assertStatus(422)->assertJsonPath('error.message', 'That registration is for another event.');
        $this->checkIn($event, $registration, $otherMeeting, $as)->assertStatus(422)->assertJsonPath('error.message', 'That meeting is not one of this class.');
        $this->checkIn($event, $canceled, $meeting, $as)->assertStatus(422)->assertJsonPath('error.message', 'That registration was canceled.');
        $this->assertSame(0, $this->stored(EventCheckIn::class)->where('event_registration_id', $registration->id)->count());
    }

    public function test_a_no_show_is_marked_and_cleared_a_check_in_clears_it_and_one_checked_in_is_not_marked(): void
    {
        $event = $this->aClass();
        $absent = $this->registered($event);
        $late = $this->registered($event);
        [$meeting] = $this->meetings($event);
        $this->travelTo($meeting->starts_at);
        [, $as] = $this->signedIn([Permission::EventsEventSubmitAttendance, Permission::EventsEventAttendanceEdit, Permission::EventsEventCheckInDelete, Permission::EventsEventCheckInEdit, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::EventsEventCheckInCreate, Permission::EventsEventRegistrationSearchView, Permission::EventsEventRosterView, Permission::EventsEventView, Permission::EventsCheckInSignatureRequestCreate]);
        $path = fn (string $registrationId): string => '/api/v1/eventRegistrations/'.$registrationId.'/noShows/'.$meeting->public_id;

        $this->callOperationFromRead('PUT', $path($absent->public_id), headers: $as)->assertStatus(200)->assertJsonPath('noShowMeetingIds', [$meeting->public_id])->assertJsonPath('attendance', null);
        $this->callOperationFromRead('PUT', $path($absent->public_id), headers: $as)->assertStatus(200)->assertJsonPath('noShowMeetingIds', [$meeting->public_id]);
        $this->assertSame(1, $this->stored(EventNoShow::class)->where('event_registration_id', $absent->id)->count());
        $this->callOperationFromRead('DELETE', $path($absent->public_id), headers: $as)->assertStatus(200)->assertJsonPath('noShowMeetingIds', []);

        $this->callOperationFromRead('PUT', $path($late->public_id), headers: $as)->assertStatus(200);
        $checkedIn = $this->checkIn($event, $late, $meeting, $as)->assertStatus(201);
        $this->assertFalse($this->stored(EventNoShow::class)->where('event_registration_id', $late->id)->exists(), 'A check-in clears the mark.');
        $this->callOperationFromRead('PUT', $path($late->public_id), headers: $as)->assertStatus(409)->assertJsonPath('error.code', 'alreadyCheckedIn')->assertJsonPath('error.checkIn.id', $checkedIn->json('id'));
        $this->assertFalse($this->stored(EventNoShow::class)->where('event_registration_id', $late->id)->exists());
    }

    public function test_a_person_not_current_in_the_agreement_arrives_and_is_checked_in_the_moment_they_sign(): void
    {
        $this->assertContains(CheckInOnceSigned::class, $this->app->make(HookListeners::class)->of(HookName::AgreementSigned));
        $event = $this->eventWithAgeLines([], $this->at(3), agreementsAsked: true);
        $person = $this->member(null);
        $registration = $this->registered($event, $person);
        $this->newAgreement();
        [$meeting] = $this->meetings($event);
        $this->travelTo($meeting->starts_at);
        [, $as] = $this->signedIn([Permission::EventsEventSubmitAttendance, Permission::EventsEventAttendanceEdit, Permission::EventsEventCheckInDelete, Permission::EventsEventCheckInEdit, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::EventsEventCheckInCreate, Permission::EventsEventRegistrationSearchView, Permission::EventsEventRosterView, Permission::EventsEventView, Permission::EventsCheckInSignatureRequestCreate]);

        $arrived = $this->checkIn($event, $registration, $meeting, $as)->assertStatus(201)->assertJsonPath('checkedInAt', null)->assertJsonCount(1, 'toSign');
        $this->assertSame(0, $this->hooksOf('registration.checkedIn', $registration->public_id));
        $this->callOperation('GET', '/api/v1/events/'.$event->public_id.'/registrations', headers: $as)->assertStatus(200)->assertJsonPath('items.0.attendance', null);

        $this->signAgreement($person);
        $listener = $this->app->make(CheckInOnceSigned::class);
        $hook = new HookAnnouncement(PublicId::fromBits(random_bytes(16)), HookName::AgreementSigned, 1, new \DateTimeImmutable, ['personId' => $person->public_id], [], [], null, null, null);
        $listener->handle($hook);
        $listener->handle($hook);

        $stored = $this->stored(EventCheckIn::class)->where('public_id', $arrived->json('id'))->sole();
        $this->assertNotNull($stored->checked_in_at);
        $this->assertSame(1, $this->hooksOf('registration.checkedIn', $registration->public_id), 'A hook delivered twice checks in once.');
    }

    public function test_a_registrant_who_signed_the_earlier_agreement_arrives_on_the_day_everyone_must_sign_again_waits_and_is_checked_in_the_moment_they_sign(): void
    {
        $event = $this->eventWithAgeLines([], $this->at(3), agreementsAsked: true);
        $person = $this->member(null);
        $registration = $this->registered($event, $person);
        [$meeting] = $this->meetings($event);
        $this->app->make(TestAgreements::class)->publish($this->placeAgreement, 'The second text.', $this->app->make(MembershipDays::class)->dayOf($meeting->starts_at));
        $this->travelTo($meeting->starts_at);
        [, $as] = $this->signedIn([Permission::EventsEventSubmitAttendance, Permission::EventsEventAttendanceEdit, Permission::EventsEventCheckInDelete, Permission::EventsEventCheckInEdit, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::EventsEventCheckInCreate, Permission::EventsEventRegistrationSearchView, Permission::EventsEventRosterView, Permission::EventsEventView, Permission::EventsCheckInSignatureRequestCreate]);

        $arrived = $this->checkIn($event, $registration, $meeting, $as)->assertStatus(201)->assertJsonPath('checkedInAt', null)->assertJsonCount(1, 'toSign');
        $this->assertSame(0, $this->hooksOf('registration.checkedIn', $registration->public_id), 'A signature of the earlier version no longer counts on the day.');

        $this->signAgreement($person);
        $this->app->make(CheckInOnceSigned::class)->handle(new HookAnnouncement(PublicId::fromBits(random_bytes(16)), HookName::AgreementSigned, 1, new \DateTimeImmutable, ['personId' => $person->public_id], [], [], null, null, null));

        $this->assertNotNull($this->stored(EventCheckIn::class)->where('public_id', $arrived->json('id'))->sole()->checked_in_at, 'Signing the new version checks them in.');
        $this->assertSame(1, $this->hooksOf('registration.checkedIn', $registration->public_id));
    }

    public function test_the_roster_counts_and_the_persons_own_read_follow_attendance_and_submission(): void
    {
        $event = $this->aClass();
        $came = $this->member(null);
        $cameRegistration = $this->registered($event, $came);
        $absent = $this->registered($event);
        [$meeting] = $this->meetings($event);
        $this->travelTo($meeting->starts_at);
        [, $as] = $this->signedIn([Permission::EventsEventSubmitAttendance, Permission::EventsEventAttendanceEdit, Permission::EventsEventCheckInDelete, Permission::EventsEventCheckInEdit, Permission::EventsEventPurchaseView, Permission::EventsEventRegistrationView, Permission::EventsEventWaitlistEntryView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::EventsEventCheckInCreate, Permission::EventsEventRegistrationSearchView, Permission::EventsEventRosterView, Permission::EventsEventView, Permission::EventsCheckInSignatureRequestCreate], person: $this->member(null));
        $this->checkIn($event, $cameRegistration, $meeting, $as)->assertStatus(201);
        $this->callOperationFromRead('PUT', '/api/v1/eventRegistrations/'.$absent->public_id.'/noShows/'.$meeting->public_id, headers: $as)->assertStatus(200);
        $this->callOperationFromRead('PUT', '/api/v1/eventRegistrations/'.$cameRegistration->public_id.'/completion', [], $as)->assertStatus(200)->assertJsonPath('attendance', 'attended');

        $read = $this->callOperation('GET', '/api/v1/events/'.$event->public_id, headers: $as)->assertStatus(200);
        $read->assertJsonPath('registeredCount', 2)->assertJsonPath('meetings.0.checkedInCount', 1)->assertJsonPath('meetings.0.noShowCount', 1);
        [, $member] = $this->signedIn(person: $this->member(null));
        $this->assertArrayNotHasKey('registeredCount', (array) $this->callOperation('GET', '/api/v1/events/'.$event->public_id, headers: $member)->json());
        [, $own] = $this->signedIn(person: $came);
        $mine = fn (): array => (array) $this->callOperation('GET', '/api/v1/eventRegistrations/'.$cameRegistration->public_id, headers: $own)->assertStatus(200)->json();
        $this->assertSame('attended', $mine()['attendance']);
        $this->assertNull($mine()['completedAt'], 'Completion shows once attendance is submitted.');

        $this->callOperationFromRead('POST', '/api/v1/events/'.$event->public_id.'/submitAttendance', headers: $as)->assertStatus(200)->assertJsonPath('attendanceSubmittedAt', fn (mixed $at): bool => is_string($at));
        $this->assertNotNull($mine()['completedAt']);
        $rows = $this->callOperation('GET', '/api/v1/events/'.$event->public_id.'/registrations', headers: $as)->assertStatus(200)->json('items');
        $this->assertSame(['attended', 'noShow'], array_map(static fn (array $row): ?string => $row['attendance'], (array) $rows));
        $before = DB::table('hook_outbox')->count();
        $this->callOperationFromRead('POST', '/api/v1/events/'.$event->public_id.'/submitAttendance', headers: $as)->assertStatus(200);
        $this->assertSame($before, DB::table('hook_outbox')->count(), 'A repeat changes nothing.');
    }

    public function test_submitting_before_the_last_meeting_starts_and_completing_one_not_checked_in_are_refused(): void
    {
        $event = $this->aClass(days: 3, meetings: 2);
        $registration = $this->registered($event);
        [$first] = $this->meetings($event);
        $this->travelTo($first->starts_at);
        [, $as] = $this->signedIn([Permission::EventsEventSubmitAttendance, Permission::EventsEventAttendanceEdit, Permission::EventsEventCheckInDelete, Permission::EventsEventCheckInEdit, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::EventsEventCheckInCreate, Permission::EventsEventRegistrationSearchView, Permission::EventsEventRosterView, Permission::EventsEventView, Permission::EventsCheckInSignatureRequestCreate]);

        $this->callOperationFromRead('PUT', '/api/v1/eventRegistrations/'.$registration->public_id.'/completion', [], $as)->assertStatus(422)->assertJsonPath('error.code', 'notCheckedIn');
        $this->callOperationFromRead('POST', '/api/v1/events/'.$event->public_id.'/submitAttendance', headers: $as)->assertStatus(422)->assertJsonPath('error.code', 'lastMeetingNotStarted');
        $this->assertNull($this->fresh($event)->attendance_submitted_at);
    }

    public function test_a_meeting_that_holds_attendance_is_not_removed_and_the_refusal_names_it(): void
    {
        $event = $this->aClass(days: 3, meetings: 2);
        $came = $this->registered($event);
        $absent = $this->registered($event);
        [$first, $second] = $this->meetings($event);
        $this->travelTo($first->starts_at);
        [, $as] = $this->signedIn([Permission::EventsEventSubmitAttendance, Permission::EventsEventAttendanceEdit, Permission::EventsEventCheckInDelete, Permission::EventsEventCheckInEdit, Permission::EventsEventCancel, Permission::EventsEventCreate, Permission::EventsEventEdit, Permission::EventsEventPublish, Permission::EventsEventRepeat, Permission::EventsEventAreaView, Permission::EventsEventChangeRequestListView, Permission::EventsEventPublisherEdit, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::EventsEventCheckInCreate, Permission::EventsEventRegistrationSearchView, Permission::EventsEventRosterView, Permission::EventsEventView, Permission::EventsCheckInSignatureRequestCreate], person: $this->member(null));
        $this->checkIn($event, $came, $first, $as)->assertStatus(201);
        $read = $this->callOperation('GET', '/api/v1/events/'.$event->public_id, headers: $as)->assertStatus(200);
        $only = fn (array $meetings): array => ['meetings' => $meetings, 'place' => ['type' => 'area', 'areaId' => $read->json('place.area.id')], 'reason' => 'One meeting is dropped.'];
        $meeting = static fn (EventMeeting $meeting): array => ['id' => $meeting->public_id, 'startsAt' => $meeting->starts_at->utc()->format('Y-m-d\TH:i:s\Z'), 'endsAt' => $meeting->ends_at->utc()->format('Y-m-d\TH:i:s\Z')];

        $refused = $this->callOperationFromRead('PUT', '/api/v1/events/'.$event->public_id.'/meetings', $only([$meeting($second)]), $as)->assertStatus(409)->assertJsonPath('error.code', 'meetingHasAttendance');

        $this->assertStringContainsString($this->app->make(EventDays::class)->local($first->starts_at)->format('l, F j'), (string) $refused->json('error.message'), 'The refusal names the meeting by its day.');
        $this->assertCount(2, $this->meetings($event));
        $this->callOperationFromRead('DELETE', '/api/v1/eventCheckIns/'.$this->stored(EventCheckIn::class)->where('event_registration_id', $came->id)->sole()->public_id, headers: $as)->assertStatus(204);
        $this->callOperationFromRead('PUT', '/api/v1/eventRegistrations/'.$absent->public_id.'/noShows/'.$first->public_id, headers: $as)->assertStatus(200);
        $this->callOperationFromRead('PUT', '/api/v1/events/'.$event->public_id.'/meetings', $only([$meeting($second)]), $as)->assertStatus(409)->assertJsonPath('error.code', 'meetingHasAttendance');
        $this->callOperationFromRead('PUT', '/api/v1/events/'.$event->public_id.'/meetings', $only([$meeting($first)]), $as)->assertStatus(200);
        $this->assertCount(1, $this->meetings($event), 'A meeting with no attendance is removed.');
    }

    public function test_a_meeting_that_holds_attendance_is_not_moved_either(): void
    {
        $event = $this->aClass(days: 3, meetings: 2);
        $came = $this->registered($event);
        [$first, $second] = $this->meetings($event);
        $this->travelTo($first->starts_at);
        [, $as] = $this->signedIn([Permission::EventsEventSubmitAttendance, Permission::EventsEventAttendanceEdit, Permission::EventsEventCheckInDelete, Permission::EventsEventCheckInEdit, Permission::EventsEventCancel, Permission::EventsEventCreate, Permission::EventsEventEdit, Permission::EventsEventPublish, Permission::EventsEventRepeat, Permission::EventsEventAreaView, Permission::EventsEventChangeRequestListView, Permission::EventsEventPublisherEdit, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::EventsEventCheckInCreate, Permission::EventsEventRegistrationSearchView, Permission::EventsEventRosterView, Permission::EventsEventView, Permission::EventsCheckInSignatureRequestCreate], person: $this->member(null));
        $this->checkIn($event, $came, $first, $as)->assertStatus(201);
        $read = $this->callOperation('GET', '/api/v1/events/'.$event->public_id, headers: $as)->assertStatus(200);
        $iso = static fn (CarbonImmutable $moment): string => $moment->utc()->format('Y-m-d\TH:i:s\Z');
        $body = fn (array $meetings): array => ['meetings' => $meetings, 'place' => ['type' => 'area', 'areaId' => $read->json('place.area.id')], 'reason' => 'The times change.'];
        $kept = ['id' => $first->public_id, 'startsAt' => $iso($first->starts_at), 'endsAt' => $iso($first->ends_at)];

        $this->callOperationFromRead('PUT', '/api/v1/events/'.$event->public_id.'/meetings', $body([['id' => $second->public_id, 'startsAt' => $iso($second->starts_at), 'endsAt' => $iso($second->ends_at)], [...$kept, 'endsAt' => $iso($first->ends_at->addHour())]]), $as)
            ->assertStatus(409)->assertJsonPath('error.code', 'meetingHasAttendance')->assertJsonStructure(['error' => ['fields' => ['meetings.1']]]);
        $this->assertTrue($this->meetings($event)[0]->ends_at->equalTo($first->ends_at), 'Nothing is moved.');

        $this->callOperationFromRead('PUT', '/api/v1/events/'.$event->public_id.'/meetings', $body([$kept, ['id' => $second->public_id, 'startsAt' => $iso($second->starts_at->addHour()), 'endsAt' => $iso($second->ends_at->addHour())]]), $as)->assertStatus(200);
    }

    public function test_the_check_ins_cost_as_many_statements_however_many_people_they_list(): void
    {
        $costs = [];
        foreach ([3, 9] as $count) {
            $event = $this->aClass();
            $teacher = $this->people->withSignIn();
            $this->teach($event, [$teacher]);
            $registrations = array_map(fn (int $index): Registration => $this->registered($event), range(1, $count));
            [$meeting] = $this->meetings($event);
            $this->travelTo($meeting->starts_at);
            [, $admin] = $this->signedIn([Permission::EventsEventSubmitAttendance, Permission::EventsEventAttendanceEdit, Permission::EventsEventCheckInDelete, Permission::EventsEventCheckInEdit, Permission::EventsEventPurchaseView, Permission::EventsEventRegistrationView, Permission::EventsEventWaitlistEntryView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::EventsEventCheckInCreate, Permission::EventsEventRegistrationSearchView, Permission::EventsEventRosterView, Permission::EventsEventView, Permission::EventsCheckInSignatureRequestCreate], person: $this->member(null));
            foreach ($registrations as $registration) {
                $this->checkIn($event, $registration, $meeting, $admin)->assertStatus(201);
            }
            [, $asTeacher] = $this->signedIn(person: $teacher);
            foreach (['an instructor' => $asTeacher, 'an admin' => $admin] as $who => $as) {
                $costs[$who][] = $this->statementsOf('/api/v1/events/'.$event->public_id.'/checkIns', $as, $count);
            }
            $this->travelBack();
        }

        foreach ($costs as $who => [$three, $nine]) {
            $this->assertSame($three, $nine, "Three and nine people cost {$who} the same.");
        }
    }

    public function test_a_canceled_class_takes_no_check_in_and_no_submission(): void
    {
        $event = $this->aClass();
        $registration = $this->registered($event);
        [$meeting] = $this->meetings($event);
        $canceled = $this->app->make(EventBook::class)->cancel($event, 'The room flooded.');
        $this->assertInstanceOf(Event::class, $canceled);
        $this->travelTo($meeting->starts_at);
        [, $as] = $this->signedIn([Permission::EventsEventSubmitAttendance, Permission::EventsEventAttendanceEdit, Permission::EventsEventCheckInDelete, Permission::EventsEventCheckInEdit, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::EventsEventCheckInCreate, Permission::EventsEventRegistrationSearchView, Permission::EventsEventRosterView, Permission::EventsEventView, Permission::EventsCheckInSignatureRequestCreate]);

        $this->checkIn($event, $registration, $meeting, $as)->assertStatus(409)->assertJsonPath('error.code', 'eventCanceled');
        $this->callOperationFromRead('POST', '/api/v1/events/'.$event->public_id.'/submitAttendance', headers: $as)->assertStatus(409)->assertJsonPath('error.code', 'eventCanceled');
    }

    /**
     * How many statements one read of a list makes, after the same read once before.
     *
     * @param  string  $path  The list's path.
     * @param  array<string, string>  $headers  The caller's.
     * @param  int  $items  How many items it must give.
     */
    private function statementsOf(string $path, array $headers, int $items): int
    {
        $this->callOperation('GET', $path, headers: $headers)->assertStatus(200)->assertJsonCount($items, 'items');
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $this->callOperation('GET', $path, headers: $headers)->assertStatus(200)->assertJsonCount($items, 'items');

            return count(DB::getQueryLog());
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
    }

    /**
     * A new agreement, which nobody has signed yet, that every area of the test asks in place of the one before.
     */
    private function newAgreement(): void
    {
        $made = DB::transaction(fn (): Document => $this->app->make(TestAgreements::class)->create('Liability release', 'The new text.', false, null));
        $this->assertInstanceOf(Document::class, $made);
        $this->placeAgreement = $made;
        $this->ground->relist($made);
    }

    /**
     * An event as it now stands.
     *
     * @param  Event  $event  The event.
     */
    private function fresh(Event $event): Event
    {
        return $this->stored(Event::class)->whereKey($event->id)->sole();
    }
}
