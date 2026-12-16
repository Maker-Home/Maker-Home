<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Listeners\Registrations\CheckInOnceSigned;
use App\Models\Documents\Document;
use App\Models\Registrations\CheckIn;
use App\Models\Registrations\NoShow;
use App\Models\Registrations\Registration;
use App\Models\Sessions\Session;
use App\Services\Memberships\MembershipDays;
use App\Services\Sessions\SessionRepository;
use App\Support\Hooks\HookAnnouncement;
use App\Support\Hooks\HookListeners;
use App\Support\PublicId;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Support\Agreements\TestAgreements;
use Tests\Support\Audit\AuditedModelCensus;

/**
 * Taking a session's attendance, one test for each behavior (docs/design.md EVT-9, EVT-10, AGR-6, POR-12): a
 * check-in and its answer and hook, late and left early, a no-show marked and cleared and a check-in that
 * clears it, the refusals that guard a state, the agreement that holds a check-in until the person signs,
 * the roster's row and counts, the person's own read, submitting with its repeat, an event that holds
 * attendance kept at its times, a canceled session refused, and what the check-ins cost.
 */
final class AttendanceTest extends AttendanceTestCase
{
    public function test_the_tables_are_records_on_the_audit_path(): void
    {
        foreach (['check_ins', 'no_shows', 'registration_certifications'] as $table) {
            $this->assertContains($table, AuditedModelCensus::recordTables());
        }
        $this->assertSame([], AuditedModelCensus::tableFindings(['check_ins', 'no_shows', 'registration_certifications']));
    }

    public function test_a_person_is_checked_in_by_hand_announced_and_answered_and_marked_late_and_left_early(): void
    {
        $session = $this->aClass();
        $teacher = $this->people->withSignIn();
        $this->teach($session, [$teacher]);
        $registration = $this->registered($session);
        $this->travelTo($session->starts_at);
        [, $as] = $this->signedIn(person: $teacher);

        $made = $this->checkIn($session, $registration, $as, ['late' => true])->assertStatus(201);

        $this->assertSame('no-store', $made->headers->get('Cache-Control'));
        $made->assertJsonPath('registrationId', $registration->public_id)
            ->assertJsonPath('late', true)->assertJsonPath('leftEarly', false)->assertJsonPath('toSign', [])->assertJsonPath('guestCount', 0);
        $this->assertNotNull($made->json('checkedInAt'));
        $this->assertSame(1, $this->hooksOf('registration.checkedIn', $registration->public_id));

        $changed = $this->callOperationFromRead('PATCH', '/api/v1/checkIns/'.$made->json('id'), ['late' => false, 'leftEarly' => true], $as)->assertStatus(200);
        $changed->assertJsonPath('late', false)->assertJsonPath('leftEarly', true);
        $this->checkIn($session, $registration, $as)->assertStatus(409)->assertJsonPath('error.code', 'alreadyCheckedIn')->assertJsonPath('error.checkIn.id', $made->json('id'));

        $this->callOperationFromRead('DELETE', '/api/v1/checkIns/'.$made->json('id'), headers: $as)->assertStatus(204);
        $this->assertFalse($this->stored(CheckIn::class)->where('registration_id', $registration->id)->exists());
    }

    public function test_a_registration_not_valid_is_refused_saying_which_and_nothing_is_written(): void
    {
        $session = $this->aClass(days: 3);
        $other = $this->aClass(days: 3);
        $registration = $this->registered($session);
        $canceled = $this->registered($session);
        $this->registrations->canceled($canceled, $this->people->person());
        [, $early] = $this->signedIn([Permission::EventsSessionSubmitAttendance, Permission::EventsAttendanceEdit, Permission::EventsCheckInDelete, Permission::EventsCheckInEdit, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::EventsCheckInCreate, Permission::EventsRegistrationSearchView, Permission::EventsRosterView, Permission::EventsSessionView, Permission::EventsCheckInSignatureRequestCreate]);

        $this->checkIn($session, $registration, $early)->assertStatus(409)->assertJsonPath('error.code', 'tooEarly');
        $this->travelTo($session->starts_at);
        [, $as] = $this->signedIn([Permission::EventsSessionSubmitAttendance, Permission::EventsAttendanceEdit, Permission::EventsCheckInDelete, Permission::EventsCheckInEdit, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::EventsCheckInCreate, Permission::EventsRegistrationSearchView, Permission::EventsRosterView, Permission::EventsSessionView, Permission::EventsCheckInSignatureRequestCreate]);
        $this->checkIn($other, $registration, $as)->assertStatus(422)->assertJsonPath('error.message', 'That registration is for another event.');
        $this->checkIn($session, $canceled, $as)->assertStatus(422)->assertJsonPath('error.message', 'That registration was canceled.');
        $this->assertSame(0, $this->stored(CheckIn::class)->where('registration_id', $registration->id)->count());
    }

    public function test_a_no_show_is_marked_and_cleared_a_check_in_clears_it_and_one_checked_in_is_not_marked(): void
    {
        $session = $this->aClass();
        $absent = $this->registered($session);
        $late = $this->registered($session);
        $this->travelTo($session->starts_at);
        [, $as] = $this->signedIn([Permission::EventsSessionSubmitAttendance, Permission::EventsAttendanceEdit, Permission::EventsCheckInDelete, Permission::EventsCheckInEdit, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::EventsCheckInCreate, Permission::EventsRegistrationSearchView, Permission::EventsRosterView, Permission::EventsSessionView, Permission::EventsCheckInSignatureRequestCreate]);
        $path = fn (string $registrationId): string => '/api/v1/registrations/'.$registrationId.'/noShow';

        $this->callOperationFromRead('PUT', $path($absent->public_id), headers: $as)->assertStatus(200)->assertJsonPath('noShow', true)->assertJsonPath('attendance', null);
        $this->callOperationFromRead('PUT', $path($absent->public_id), headers: $as)->assertStatus(200)->assertJsonPath('noShow', true);
        $this->assertSame(1, $this->stored(NoShow::class)->where('registration_id', $absent->id)->count());
        $this->callOperationFromRead('DELETE', $path($absent->public_id), headers: $as)->assertStatus(200)->assertJsonPath('noShow', false);

        $this->callOperationFromRead('PUT', $path($late->public_id), headers: $as)->assertStatus(200);
        $checkedIn = $this->checkIn($session, $late, $as)->assertStatus(201);
        $this->assertFalse($this->stored(NoShow::class)->where('registration_id', $late->id)->exists(), 'A check-in clears the mark.');
        $this->callOperationFromRead('PUT', $path($late->public_id), headers: $as)->assertStatus(409)->assertJsonPath('error.code', 'alreadyCheckedIn')->assertJsonPath('error.checkIn.id', $checkedIn->json('id'));
        $this->assertFalse($this->stored(NoShow::class)->where('registration_id', $late->id)->exists());
    }

    public function test_a_person_not_current_in_the_agreement_arrives_and_is_checked_in_the_moment_they_sign(): void
    {
        $this->assertContains(CheckInOnceSigned::class, $this->app->make(HookListeners::class)->of(HookName::AgreementSigned));
        $session = $this->sessionWithAgeLines([], $this->at(3), agreementsAsked: true);
        $person = $this->member(null);
        $registration = $this->registered($session, $person);
        $this->newAgreement();
        $this->travelTo($session->starts_at);
        [, $as] = $this->signedIn([Permission::EventsSessionSubmitAttendance, Permission::EventsAttendanceEdit, Permission::EventsCheckInDelete, Permission::EventsCheckInEdit, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::EventsCheckInCreate, Permission::EventsRegistrationSearchView, Permission::EventsRosterView, Permission::EventsSessionView, Permission::EventsCheckInSignatureRequestCreate]);

        $arrived = $this->checkIn($session, $registration, $as)->assertStatus(201)->assertJsonPath('checkedInAt', null)->assertJsonCount(1, 'toSign');
        $this->assertSame(0, $this->hooksOf('registration.checkedIn', $registration->public_id));
        $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id.'/registrations', headers: $as)->assertStatus(200)->assertJsonPath('items.0.attendance', null);

        $this->signAgreement($person);
        $listener = $this->app->make(CheckInOnceSigned::class);
        $hook = new HookAnnouncement(PublicId::fromStream(random_bytes(...)), HookName::AgreementSigned, 1, new \DateTimeImmutable, ['personId' => $person->public_id], [], [], null, null, null);
        $listener->handle($hook);
        $listener->handle($hook);

        $stored = $this->stored(CheckIn::class)->where('public_id', $arrived->json('id'))->sole();
        $this->assertNotNull($stored->checked_in_at);
        $this->assertSame(1, $this->hooksOf('registration.checkedIn', $registration->public_id), 'A hook delivered twice checks in once.');
    }

    public function test_a_registrant_who_signed_the_earlier_agreement_arrives_on_the_day_everyone_must_sign_again_waits_and_is_checked_in_the_moment_they_sign(): void
    {
        $session = $this->sessionWithAgeLines([], $this->at(3), agreementsAsked: true);
        $person = $this->member(null);
        $registration = $this->registered($session, $person);
        $this->app->make(TestAgreements::class)->publish($this->placeAgreement, 'The second text.', $this->app->make(MembershipDays::class)->dayOf($session->starts_at));
        $this->travelTo($session->starts_at);
        [, $as] = $this->signedIn([Permission::EventsSessionSubmitAttendance, Permission::EventsAttendanceEdit, Permission::EventsCheckInDelete, Permission::EventsCheckInEdit, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::EventsCheckInCreate, Permission::EventsRegistrationSearchView, Permission::EventsRosterView, Permission::EventsSessionView, Permission::EventsCheckInSignatureRequestCreate]);

        $arrived = $this->checkIn($session, $registration, $as)->assertStatus(201)->assertJsonPath('checkedInAt', null)->assertJsonCount(1, 'toSign');
        $this->assertSame(0, $this->hooksOf('registration.checkedIn', $registration->public_id), 'A signature of the earlier version no longer counts on the day.');

        $this->signAgreement($person);
        $this->app->make(CheckInOnceSigned::class)->handle(new HookAnnouncement(PublicId::fromStream(random_bytes(...)), HookName::AgreementSigned, 1, new \DateTimeImmutable, ['personId' => $person->public_id], [], [], null, null, null));

        $this->assertNotNull($this->stored(CheckIn::class)->where('public_id', $arrived->json('id'))->sole()->checked_in_at, 'Signing the new version checks them in.');
        $this->assertSame(1, $this->hooksOf('registration.checkedIn', $registration->public_id));
    }

    public function test_the_roster_counts_and_the_persons_own_read_follow_attendance_and_submission(): void
    {
        $session = $this->aClass();
        $came = $this->member(null);
        $cameRegistration = $this->registered($session, $came);
        $absent = $this->registered($session);
        $this->travelTo($session->starts_at);
        [, $as] = $this->signedIn([Permission::EventsSessionSubmitAttendance, Permission::EventsAttendanceEdit, Permission::EventsCheckInDelete, Permission::EventsCheckInEdit, Permission::EventsSessionPurchaseView, Permission::EventsRegistrationView, Permission::EventsSessionWaitlistEntryView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::EventsCheckInCreate, Permission::EventsRegistrationSearchView, Permission::EventsRosterView, Permission::EventsSessionView, Permission::EventsCheckInSignatureRequestCreate], person: $this->member(null));
        $this->checkIn($session, $cameRegistration, $as)->assertStatus(201);
        $this->callOperationFromRead('PUT', '/api/v1/registrations/'.$absent->public_id.'/noShow', headers: $as)->assertStatus(200);
        $this->callOperationFromRead('PUT', '/api/v1/registrations/'.$cameRegistration->public_id.'/completion', ['status' => 'completed'], $as)->assertStatus(200)->assertJsonPath('attendance', 'attended');

        $read = $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id, headers: $as)->assertStatus(200);
        $read->assertJsonPath('registeredCount', 2)->assertJsonPath('checkedInCount', 1)->assertJsonPath('noShowCount', 1);
        [, $member] = $this->signedIn(person: $this->member(null));
        $this->assertArrayNotHasKey('registeredCount', (array) $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id, headers: $member)->json());
        [, $own] = $this->signedIn(person: $came);
        $mine = fn (): array => (array) $this->callOperation('GET', '/api/v1/registrations/'.$cameRegistration->public_id, headers: $own)->assertStatus(200)->json();
        $this->assertSame('attended', $mine()['attendance']);
        $this->assertNull($mine()['completedAt'], 'Completion shows once attendance is submitted.');

        $this->callOperationFromRead('POST', '/api/v1/sessions/'.$session->public_id.'/submitAttendance', headers: $as)->assertStatus(200)->assertJsonPath('attendanceSubmittedAt', fn (mixed $at): bool => is_string($at));
        $this->assertNotNull($mine()['completedAt']);
        $rows = $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id.'/registrations', headers: $as)->assertStatus(200)->json('items');
        $this->assertSame(['attended', 'noShow'], array_map(static fn (array $row): ?string => $row['attendance'], (array) $rows));
        $before = DB::table('hook_outbox')->count();
        $this->callOperationFromRead('POST', '/api/v1/sessions/'.$session->public_id.'/submitAttendance', headers: $as)->assertStatus(200);
        $this->assertSame($before, DB::table('hook_outbox')->count(), 'A repeat changes nothing.');
    }

    public function test_submitting_before_the_class_starts_and_completing_one_not_checked_in_are_refused(): void
    {
        $session = $this->aClass(days: 3);
        $registration = $this->registered($session);
        $this->travelTo($session->starts_at->subMinute());
        [, $as] = $this->signedIn([Permission::EventsSessionSubmitAttendance, Permission::EventsAttendanceEdit, Permission::EventsCheckInDelete, Permission::EventsCheckInEdit, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::EventsCheckInCreate, Permission::EventsRegistrationSearchView, Permission::EventsRosterView, Permission::EventsSessionView, Permission::EventsCheckInSignatureRequestCreate]);

        $this->callOperationFromRead('POST', '/api/v1/sessions/'.$session->public_id.'/submitAttendance', headers: $as)->assertStatus(422)->assertJsonPath('error.code', 'sessionNotStarted');
        $this->travelTo($session->starts_at);
        $this->callOperationFromRead('PUT', '/api/v1/registrations/'.$registration->public_id.'/completion', ['status' => 'completed'], $as)->assertStatus(422)->assertJsonPath('error.code', 'notCheckedIn');
        $this->assertNull($this->fresh($session)->attendance_submitted_at);
    }

    public function test_an_event_that_holds_attendance_keeps_its_start_and_end(): void
    {
        $session = $this->aClass(days: 3);
        $came = $this->registered($session);
        $absent = $this->registered($session);
        $this->travelTo($session->starts_at);
        [, $as] = $this->signedIn([Permission::EventsSessionSubmitAttendance, Permission::EventsAttendanceEdit, Permission::EventsCheckInDelete, Permission::EventsCheckInEdit, Permission::EventsSessionCancel, Permission::EventsSessionCreate, Permission::EventsSessionEdit, Permission::EventsSessionPublish, Permission::EventsSessionRepeat, Permission::EventsSessionAreaView, Permission::EventsSessionChangeRequestListView, Permission::EventsSessionPublisherEdit, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::EventsCheckInCreate, Permission::EventsRegistrationSearchView, Permission::EventsRosterView, Permission::EventsSessionView, Permission::EventsCheckInSignatureRequestCreate], person: $this->member(null));
        $this->checkIn($session, $came, $as)->assertStatus(201);
        $iso = static fn (CarbonImmutable $moment): string => $moment->utc()->format('Y-m-d\TH:i:s\Z');
        $later = ['endsAt' => $iso($session->ends_at->addHour()), 'reason' => 'The class runs longer.'];

        $this->callOperationFromRead('PATCH', '/api/v1/sessions/'.$session->public_id, $later, $as)->assertStatus(409)->assertJsonPath('error.code', 'attendanceTaken');
        $this->assertTrue($this->fresh($session)->ends_at->equalTo($session->ends_at), 'Nothing is moved.');
        $this->callOperationFromRead('DELETE', '/api/v1/checkIns/'.$this->stored(CheckIn::class)->where('registration_id', $came->id)->sole()->public_id, headers: $as)->assertStatus(204);
        $this->callOperationFromRead('PUT', '/api/v1/registrations/'.$absent->public_id.'/noShow', headers: $as)->assertStatus(200);
        $this->callOperationFromRead('PATCH', '/api/v1/sessions/'.$session->public_id, $later, $as)->assertStatus(409)->assertJsonPath('error.code', 'attendanceTaken');
        $this->callOperationFromRead('DELETE', '/api/v1/registrations/'.$absent->public_id.'/noShow', headers: $as)->assertStatus(200);
        $this->callOperationFromRead('PATCH', '/api/v1/sessions/'.$session->public_id, $later, $as)->assertStatus(200)->assertJsonPath('endsAt', $later['endsAt']);
    }

    public function test_the_check_ins_cost_as_many_statements_however_many_people_they_list(): void
    {
        $costs = [];
        foreach ([3, 9] as $count) {
            $session = $this->aClass();
            $teacher = $this->people->withSignIn();
            $this->teach($session, [$teacher]);
            $registrations = array_map(fn (int $index): Registration => $this->registered($session), range(1, $count));
            $this->travelTo($session->starts_at);
            [, $admin] = $this->signedIn([Permission::EventsSessionSubmitAttendance, Permission::EventsAttendanceEdit, Permission::EventsCheckInDelete, Permission::EventsCheckInEdit, Permission::EventsSessionPurchaseView, Permission::EventsRegistrationView, Permission::EventsSessionWaitlistEntryView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::EventsCheckInCreate, Permission::EventsRegistrationSearchView, Permission::EventsRosterView, Permission::EventsSessionView, Permission::EventsCheckInSignatureRequestCreate], person: $this->member(null));
            foreach ($registrations as $registration) {
                $this->checkIn($session, $registration, $admin)->assertStatus(201);
            }
            [, $asTeacher] = $this->signedIn(person: $teacher);
            foreach (['an instructor' => $asTeacher, 'an admin' => $admin] as $who => $as) {
                $costs[$who][] = $this->statementsOf('/api/v1/sessions/'.$session->public_id.'/checkIns', $as, $count);
            }
            $this->travelBack();
        }

        foreach ($costs as $who => [$three, $nine]) {
            $this->assertSame($three, $nine, "Three and nine people cost {$who} the same.");
        }
    }

    public function test_a_canceled_class_takes_no_check_in_and_no_submission(): void
    {
        $session = $this->aClass();
        $registration = $this->registered($session);
        $canceled = $this->app->make(SessionRepository::class)->cancel($session, 'The room flooded.');
        $this->assertInstanceOf(Session::class, $canceled);
        $this->travelTo($session->starts_at);
        [, $as] = $this->signedIn([Permission::EventsSessionSubmitAttendance, Permission::EventsAttendanceEdit, Permission::EventsCheckInDelete, Permission::EventsCheckInEdit, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::EventsCheckInCreate, Permission::EventsRegistrationSearchView, Permission::EventsRosterView, Permission::EventsSessionView, Permission::EventsCheckInSignatureRequestCreate]);

        $this->checkIn($session, $registration, $as)->assertStatus(409)->assertJsonPath('error.code', 'sessionCanceled');
        $this->callOperationFromRead('POST', '/api/v1/sessions/'.$session->public_id.'/submitAttendance', headers: $as)->assertStatus(409)->assertJsonPath('error.code', 'sessionCanceled');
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
        $made = DB::transaction(fn (): Document => $this->app->make(TestAgreements::class)->create('Liability release', 'The new text.', [], null));
        $this->assertInstanceOf(Document::class, $made);
        $this->placeAgreement = $made;
        $this->ground->relist($made);
    }

    /**
     * A session as it now stands.
     *
     * @param  Session  $session  The session.
     */
    private function fresh(Session $session): Session
    {
        return $this->stored(Session::class)->whereKey($session->id)->sole();
    }
}
