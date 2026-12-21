<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Contracts\Authorizer;
use App\Contracts\Sessions\Teaching;
use App\Enums\Catalogue\Permission;
use App\Enums\Certifications\GrantMethod;
use App\Enums\Certifications\RenewalMethod;
use App\Enums\Sessions\ProgramAudience;
use App\Enums\Sessions\SessionRegistration;
use App\Models\Certifications\CertificationGrant;
use App\Models\Certifications\CertificationHolding;
use App\Models\People\Person;
use App\Models\Registrations\CheckIn;
use App\Models\Registrations\Registration;
use App\Models\Sessions\Session;
use App\Services\Certifications\CertificationHoldings;
use App\Services\Certifications\Certifications;
use App\Services\Registrations\CheckIns;
use App\Services\Sessions\SessionRepository;
use App\Support\ActedBy;
use App\Support\Certifications\CertificationDetails;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Database\Fixtures\SessionFixture;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Who takes a session's attendance, what an instructor is given of a person, and the grants submission
 * makes (docs/design.md EVT-9, EVT-10, EVT-11, CERT-3, CERT-7, PRM-15, SEC-2): the critical test set. Each
 * operation answers an instructor of the class and refuses one of another session of the same program, a
 * caller with no live second factor and a personal token; after submission an instructor is refused and a
 * manager let through. The relationship `instructor` holds exactly where `teaching` counts the class. The
 * roster's row as an instructor reads it holds nothing more than taking attendance needs, and a caller who
 * does not teach the class is given only the people whose names they may see; no key reads a roster.
 * Nobody but an events admin marks their own completion. A grant follows a completion only once
 * attendance is submitted, with the class as its source, and only while a check-in stands; a manager's
 * mark after it grants at once and is announced once. A class renews only what its program renews. A
 * session counts those marked completed, and no longer once the mark is cleared.
 */
final class AttendancePermissionsTest extends AttendanceTestCase
{
    public function test_each_operation_answers_an_instructor_of_the_class(): void
    {
        [$session, $teacher] = $this->taughtClass();
        $this->travelTo($session->starts_at);
        [, $as] = $this->signedIn(person: $teacher);

        foreach ($this->operations($session) as $name => [$call, $status]) {
            $this->answered($call($as), $status, $name);
        }
        $this->callOperationFromRead('POST', '/api/v1/sessions/'.$session->public_id.'/submitAttendance', headers: $as)->assertStatus(200);
    }

    public function test_an_instructor_of_another_class_of_the_same_program_and_no_live_second_factor_are_refused(): void
    {
        [$session, $teacher] = $this->taughtClass();
        $sibling = $this->aClass(programId: $this->programOf($session)->public_id);
        $other = $this->people->withSignIn();
        $this->teach($sibling, [$other]);
        $this->travelTo($session->starts_at);
        [, $asOther] = $this->signedIn(person: $other);
        $lapsed = $this->callers->signedIn($teacher, secondFactor: false)['headers'];
        $operations = $this->operations($session);
        $before = $this->stored(CheckIn::class)->count();

        foreach ($operations as $name => [$call]) {
            $this->answered($call($asOther), 403, $name)->assertJsonPath('error.code', 'permissionMissing');
            $this->answered($call($lapsed), 403, $name)->assertJsonPath('error.code', 'secondFactorNeeded');
        }
        $this->callOperationFromRead('POST', '/api/v1/sessions/'.$session->public_id.'/submitAttendance', headers: $asOther)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->assertSame($before, $this->stored(CheckIn::class)->count());
        $this->assertNull($this->stored(Session::class)->whereKey($session->id)->sole()->attendance_submitted_at);
    }

    public function test_after_submission_an_instructor_is_refused_and_a_manager_let_through(): void
    {
        [$session, $teacher] = $this->taughtClass();
        $this->travelTo($session->starts_at);
        [, $asTeacher] = $this->signedIn(person: $teacher);
        $this->callOperationFromRead('POST', '/api/v1/sessions/'.$session->public_id.'/submitAttendance', headers: $asTeacher)->assertStatus(200);

        foreach ($this->operations($session) as $name => [$call]) {
            if (! str_starts_with($name, 'list')) {
                $this->answered($call($asTeacher), 409, $name)->assertJsonPath('error.code', 'attendanceSubmitted');
            }
        }

        $this->travelTo($session->ends_at->addMinute());
        [, $asTeacher] = $this->signedIn(person: $teacher);
        [, $manager] = $this->signedIn([Permission::EventsSessionCancel, Permission::EventsSessionCreate, Permission::EventsSessionEdit, Permission::EventsSessionPublish, Permission::EventsSessionRepeat, Permission::EventsSessionAreaView, Permission::EventsSessionChangeRequestListView, Permission::EventsSessionPublisherEdit, Permission::EventsSessionSubmitAttendance, Permission::EventsAttendanceEdit, Permission::EventsCheckInDelete, Permission::EventsCheckInEdit, Permission::EventsSessionPurchaseView, Permission::EventsRegistrationView, Permission::EventsSessionWaitlistEntryView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::EventsCheckInCreate, Permission::EventsRegistrationSearchView, Permission::EventsRosterView, Permission::EventsSessionView, Permission::EventsCheckInSignatureRequestCreate], person: $this->member(null));
        foreach ($this->operations($session) as $name => [$call, $status]) {
            $this->answered($call($asTeacher), 403, $name.': the class is done with, so the relationship holds no more')->assertJsonPath('error.code', 'permissionMissing');
            $this->answered($call($manager), $status, $name);
        }
    }

    public function test_a_caller_who_does_not_teach_the_class_and_holds_the_permissions_is_given_every_registration_and_takes_attendance(): void
    {
        [$session, $teacher] = $this->taughtClass();
        $this->travelTo($session->starts_at);
        $operations = $this->operations($session);
        [, $teacherWithRole] = $this->signedIn([Permission::EventsSessionPurchaseView, Permission::EventsRegistrationView, Permission::EventsSessionWaitlistEntryView, Permission::EventsRosterView], person: $teacher);
        $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id.'/registrations', headers: $teacherWithRole)->assertStatus(200)->assertJsonCount(2, 'items');
        $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id.'/checkIns', headers: $teacherWithRole)->assertStatus(200)->assertJsonCount(1, 'items');
        [, $blind] = $this->signedIn([Permission::EventsSessionSubmitAttendance, Permission::EventsAttendanceEdit, Permission::EventsCheckInDelete, Permission::EventsCheckInEdit, Permission::EventsSessionPurchaseView, Permission::EventsRegistrationView, Permission::EventsSessionWaitlistEntryView, Permission::EventsCheckInCreate, Permission::EventsRegistrationSearchView, Permission::EventsRosterView, Permission::EventsSessionView, Permission::EventsCheckInSignatureRequestCreate], person: $this->member(null));

        $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id.'/registrations', headers: $blind)->assertStatus(200)->assertJsonCount(2, 'items');
        $this->callOperationFromRead('PUT', '/api/v1/registrations/'.$this->unknownId()->value.'/noShow', headers: $blind)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        foreach ($operations as $name => [$call, $status]) {
            $this->answered($call($blind), $status, $name.': a registration is reached by its own permission, whoever its person is');
        }
    }

    public function test_nobody_but_an_events_admin_marks_their_own_completion(): void
    {
        $session = $this->aClass();
        $certification = $this->certificationOf($this->programOf($session));
        $teacher = $this->member(null);
        $this->teach($session, [$teacher]);
        $own = $this->registered($session, $teacher);
        $this->travelTo($session->starts_at);
        [, $as] = $this->signedIn(person: $teacher);
        $this->checkIn($session, $own, $as)->assertStatus(201);
        $path = '/api/v1/registrations/'.$own->public_id.'/completion';

        $this->callOperationFromRead('PUT', $path, ['status' => 'completed'], $as)->assertStatus(422)->assertJsonPath('error.code', 'ownRegistration')->assertJsonPath('error.message', 'An events admin marks your own completion.');
        $this->callOperationFromRead('DELETE', $path, headers: $as)->assertStatus(422)->assertJsonPath('error.code', 'ownRegistration');
        $this->assertNull($this->stored(Registration::class)->whereKey($own->id)->sole()->completed_at);
        [, $manager] = $this->signedIn([Permission::EventsSessionCancel, Permission::EventsSessionCreate, Permission::EventsSessionEdit, Permission::EventsSessionPublish, Permission::EventsSessionRepeat, Permission::EventsSessionAreaView, Permission::EventsSessionChangeRequestListView, Permission::EventsSessionPublisherEdit, Permission::EventsSessionSubmitAttendance, Permission::EventsAttendanceEdit, Permission::EventsCheckInDelete, Permission::EventsCheckInEdit, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::EventsCheckInCreate, Permission::EventsRegistrationSearchView, Permission::EventsRosterView, Permission::EventsSessionView, Permission::EventsCheckInSignatureRequestCreate], person: $teacher);
        $this->callOperationFromRead('PUT', $path, ['status' => 'completed'], $manager)->assertStatus(200);
        $this->callOperationFromRead('POST', '/api/v1/sessions/'.$session->public_id.'/submitAttendance', headers: $manager)->assertStatus(200);
        $this->assertSame(1, $this->stored(CertificationHolding::class)->where('person_id', $teacher->id)->where('certification_id', $certification->id)->count(), 'Granted once an events admin marked it.');
    }

    public function test_a_sessions_completed_count_follows_the_marks(): void
    {
        $session = $this->aClass();
        $registration = $this->registered($session);
        $this->travelTo($session->starts_at);
        [, $manager] = $this->signedIn([Permission::EventsSessionAreaView, Permission::EventsSessionPublisherView, Permission::EventsAttendanceEdit, Permission::EventsCheckInCreate, Permission::EventsRosterView, Permission::EventsSessionView, Permission::MembersPersonView], person: $this->member(null));
        $this->checkIn($session, $registration, $manager)->assertStatus(201);
        $path = '/api/v1/registrations/'.$registration->public_id.'/completion';
        $count = fn (): mixed => $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id, headers: $manager)->assertStatus(200)->json('completedCount');

        $this->assertSame(0, $count(), 'Checked in, not yet marked.');
        $this->callOperationFromRead('PUT', $path, ['status' => 'completed'], $manager)->assertStatus(200);
        $this->assertSame(1, $count());
        $this->callOperationFromRead('DELETE', $path, headers: $manager)->assertStatus(200);
        $this->assertSame(0, $count(), 'Cleared, it is counted no more.');
    }

    public function test_a_managers_mark_after_submission_grants_everything_earned_at_once_announces_once_and_clearing_it_revokes_nothing(): void
    {
        $session = $this->aClass();
        $first = $this->certificationOf($this->programOf($session));
        $second = $this->certificationOf($this->programOf($session));
        $registration = $this->registered($session);
        $this->travelTo($session->starts_at);
        [, $manager] = $this->signedIn([Permission::EventsSessionCancel, Permission::EventsSessionCreate, Permission::EventsSessionEdit, Permission::EventsSessionPublish, Permission::EventsSessionRepeat, Permission::EventsSessionAreaView, Permission::EventsSessionChangeRequestListView, Permission::EventsSessionPublisherEdit, Permission::EventsSessionSubmitAttendance, Permission::EventsAttendanceEdit, Permission::EventsCheckInDelete, Permission::EventsCheckInEdit, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::EventsCheckInCreate, Permission::EventsRegistrationSearchView, Permission::EventsRosterView, Permission::EventsSessionView, Permission::EventsCheckInSignatureRequestCreate], person: $this->member(null));
        $this->checkIn($session, $registration, $manager)->assertStatus(201);
        $path = '/api/v1/registrations/'.$registration->public_id.'/completion';
        $this->callOperationFromRead('PUT', $path, ['status' => 'completed'], $manager)->assertStatus(200);
        // As a mark that passed a submission left it: marked, earned, submitted, and nothing granted.
        DB::transaction(function () use ($session): void {
            $stored = $this->stored(Session::class)->whereKey($session->id)->sole();
            $stored->attendance_submitted_at = CarbonImmutable::now();
            $stored->save();
        });
        $held = fn (): array => $this->stored(CertificationHolding::class)->where('person_id', $registration->person_id)->orderBy('certification_id')->pluck('certification_id')->all();
        $this->assertSame([], $held());

        $this->callOperationFromRead('PUT', $path, ['status' => 'completed', 'certificationIds' => [$first->public_id, $second->public_id]], $manager)->assertStatus(200);

        $this->assertSame([$first->id, $second->id], $held(), 'Everything earned and not held is granted at once, not only what the call added.');
        $this->assertSame(1, $this->hooksOf('registration.completed', $registration->public_id));
        $this->callOperationFromRead('DELETE', $path, headers: $manager)->assertStatus(200)->assertJsonPath('completedAt', null);
        $this->assertSame([$first->id, $second->id], $held(), 'Clearing it revokes nothing.');
        $this->callOperationFromRead('PUT', $path, ['status' => 'completed'], $manager)->assertStatus(200);
        $this->assertSame(1, $this->hooksOf('registration.completed', $registration->public_id), 'A completion is announced once.');
    }

    public function test_a_completion_needs_a_check_in_for_as_long_as_it_stands(): void
    {
        $session = $this->aClass();
        $certification = $this->certificationOf($this->programOf($session));
        $undone = $this->registered($session);
        $neverCame = $this->registered($session);
        $this->travelTo($session->starts_at);
        [, $as] = $this->signedIn([Permission::EventsSessionSubmitAttendance, Permission::EventsAttendanceEdit, Permission::EventsCheckInDelete, Permission::EventsCheckInEdit, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::EventsCheckInCreate, Permission::EventsRegistrationSearchView, Permission::EventsRosterView, Permission::EventsSessionView, Permission::EventsCheckInSignatureRequestCreate], person: $this->member(null));
        $made = $this->checkIn($session, $undone, $as)->assertStatus(201);
        $this->callOperationFromRead('PUT', '/api/v1/registrations/'.$undone->public_id.'/completion', ['status' => 'completed'], $as)->assertStatus(200);

        $this->callOperationFromRead('DELETE', '/api/v1/checkIns/'.$made->json('id'), headers: $as)->assertStatus(204);

        $this->assertNull($this->stored(Registration::class)->whereKey($undone->id)->sole()->completed_at, 'Removing the last check-in clears the mark.');
        DB::transaction(function () use ($neverCame): void {
            $marked = $this->stored(Registration::class)->whereKey($neverCame->id)->sole();
            $marked->completed_at = CarbonImmutable::now();
            $marked->save();
        });
        $this->callOperationFromRead('POST', '/api/v1/sessions/'.$session->public_id.'/submitAttendance', headers: $as)->assertStatus(200);
        $this->assertSame(0, $this->stored(CertificationHolding::class)->where('certification_id', $certification->id)->count(), 'Only a registration checked in completes.');
    }

    public function test_an_instructor_who_submits_after_the_class_has_ended_is_told_when(): void
    {
        $session = $this->aClass();
        $teacher = $this->member(null);
        $this->teach($session, [$teacher]);
        $this->registered($session);
        $this->travelTo($session->ends_at->addMinute());
        [, $as] = $this->signedIn(person: $teacher);

        $this->callOperationFromRead('POST', '/api/v1/sessions/'.$session->public_id.'/submitAttendance', headers: $as)->assertStatus(200)->assertJsonPath('attendanceSubmittedAt', fn (mixed $at): bool => is_string($at));
        $this->assertArrayNotHasKey('attendanceSubmittedAt', (array) $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id, headers: $as)->json(), 'Their right ended with it.');
    }

    public function test_the_relationship_holds_exactly_where_teaching_counts_the_class(): void
    {
        $teaching = $this->app->make(Teaching::class);
        $authorizer = $this->app->make(Authorizer::class);
        $holds = function (Session $session, ?\Closure $then = null) use ($teaching, $authorizer): array {
            $teacher = $this->people->withSignIn();
            $this->teach($session, [$teacher]);
            if ($then !== null) {
                $session = $then($session);
            }
            $caller = $this->callers->caller($teacher);

            return [$teaching->isInstructor($teacher), $authorizer->checkRecord($caller, [Permission::EventsSessionSubmitAttendance, Permission::EventsSessionMineSubmitAttendance, Permission::EventsCheckInCreate, Permission::EventsRegistrationSearchView, Permission::EventsRosterView, Permission::EventsSessionView, Permission::EventsCheckInSignatureRequestCreate], $session) === true, $authorizer->checkRecord($caller, [Permission::EventsRosterView, Permission::EventsRosterMineView], $session) === true];
        };
        $program = $this->ground->membersProgram($this->money(0), 10);

        $this->assertSame([true, true, true], $holds($this->aClass()), 'A class still to come.');
        $cancel = function (Session $session): Session {
            $canceled = $this->app->make(SessionRepository::class)->cancel($session, 'The room flooded.');
            $this->assertInstanceOf(Session::class, $canceled);

            return $canceled;
        };
        $this->assertSame([false, false, false], $holds($this->aClass(), $cancel), 'A canceled class.');
        $draft = $this->sessions->event('A draft class', [$this->category], SessionFixture::area($this->ground->area()), $this->at(5), ['programId' => $program->id, 'audience' => ProgramAudience::Members], publish: false);
        $this->assertSame([false, false, false], $holds($draft), 'A draft.');
        $private = $this->sessions->event('A private class', [$this->category], SessionFixture::area($this->ground->area()), $this->at(6), ['programId' => $program->id, 'private' => true], publish: false);
        $this->assertSame([true, true, true], $holds($private), 'A private class counts as any other does.');
        $meetup = $this->sessions->event('A meetup', [$this->category], SessionFixture::area($this->ground->area()), $this->at(7), ['registration' => SessionRegistration::None]);
        $this->assertSame([false, false, false], $holds($meetup), 'An event nobody registers for here has no roster to take.');

        [$several, $teacher] = $this->taughtClass();
        $this->travelTo($several->ends_at->addMinute());
        $caller = $this->callers->caller($teacher);
        $this->assertSame([true, true], [$teaching->isInstructor($teacher), $authorizer->checkRecord($caller, [Permission::EventsSessionSubmitAttendance, Permission::EventsSessionMineSubmitAttendance, Permission::EventsCheckInCreate, Permission::EventsRegistrationSearchView, Permission::EventsRosterView, Permission::EventsSessionView, Permission::EventsCheckInSignatureRequestCreate], $several) === true], 'Over, with attendance still to submit.');
        $this->callOperationFromRead('POST', '/api/v1/sessions/'.$several->public_id.'/submitAttendance', headers: $this->signedIn(person: $teacher)[1])->assertStatus(200);
        $caller = $this->callers->caller($teacher);
        $this->assertSame([false, false, false], [$teaching->isInstructor($teacher), $authorizer->checkRecord($caller, [Permission::EventsSessionSubmitAttendance, Permission::EventsSessionMineSubmitAttendance, Permission::EventsCheckInCreate, Permission::EventsRegistrationSearchView, Permission::EventsRosterView, Permission::EventsSessionView, Permission::EventsCheckInSignatureRequestCreate], $several) === true, $authorizer->checkRecord($caller, [Permission::EventsRosterView, Permission::EventsRosterMineView], $several) === true], 'Submitted and over.');
    }

    public function test_the_roster_as_an_instructor_reads_it_holds_only_what_taking_attendance_needs(): void
    {
        [$session, $teacher] = $this->taughtClass();
        $this->travelTo($session->starts_at);
        [, $as] = $this->signedIn(person: $teacher);

        $rows = (array) $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id.'/registrations', headers: $as)->assertStatus(200)->json('items');

        $this->assertCount(2, $rows);
        foreach ($rows as $row) {
            $this->assertSame(['id', 'etag', 'person', 'state', 'toSign', 'guestCount', 'passIssuedAt', 'photoUrl', 'attendance', 'checkedInAt', 'completedAt', 'notCompletedAt', 'completionNote', 'notCompletedBefore', 'earnedCertifications', 'noShow', 'emailHint', 'guardianOnRecord', 'pricingLevel', 'messageCount', 'lastMessageAt', 'unreadMessageCount', 'lastMessageWrittenAs', 'lastMessageExcerpt'], array_keys((array) $row));
            $this->assertSame(['id', 'etag', 'name', 'photoUrl'], array_keys((array) $row['person']), 'An instructor is given the picture of a student, as the roster gives it.');
        }
        [, $member] = $this->signedIn(person: $this->member(null));
        [, $sessionsRole] = $this->signedIn([Permission::EventsSessionPurchaseView, Permission::EventsRegistrationView, Permission::EventsSessionWaitlistEntryView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::EventsRosterView], person: $this->member(null));
        foreach (['purchases', 'waitlistEntries', 'accessRecords'] as $list) {
            $path = '/api/v1/sessions/'.$session->public_id.'/'.$list;
            $asMember = $this->callOperation('GET', $path, headers: $member);
            $this->callOperation('GET', $path, headers: $as)->assertStatus($asMember->getStatusCode())->assertJsonPath('error.code', $asMember->json('error.code'));
            $this->assertSame(403, $asMember->getStatusCode(), $list);
            if ($list !== 'accessRecords') {
                $this->callOperation('GET', $path, headers: $sessionsRole)->assertStatus(200);
            }
        }
        $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id, headers: $as)->assertStatus(200)->assertJsonMissingPath('state')->assertJsonMissingPath('onlineLink');
        $whole = (array) $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id.'/registrations', headers: $sessionsRole)->assertStatus(200)->json('items.0');
        $this->assertArrayHasKey('createdAt', $whole, 'A caller who holds the permission to see who is registered reads the row whole.');
    }

    public function test_a_completion_grants_its_certifications_with_the_class_as_their_source_once_attendance_is_submitted(): void
    {
        $session = $this->aClass();
        $program = $this->programOf($session);
        $first = $this->certificationOf($program);
        $second = $this->certificationOf($program);
        $all = $this->registered($session);
        $some = $this->registered($session);
        $notCompleted = $this->registered($session);
        $cleared = $this->registered($session);
        $this->travelTo($session->starts_at);
        [, $as] = $this->signedIn([Permission::EventsSessionSubmitAttendance, Permission::EventsAttendanceEdit, Permission::EventsCheckInDelete, Permission::EventsCheckInEdit, Permission::CertificationsCertificationHoldingView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::EventsCheckInCreate, Permission::EventsRegistrationSearchView, Permission::EventsRosterView, Permission::EventsSessionView, Permission::EventsCheckInSignatureRequestCreate], person: $this->member(null));
        foreach ([$all, $some, $notCompleted, $cleared] as $registration) {
            $this->checkIn($session, $registration, $as)->assertStatus(201);
        }
        $complete = fn (Registration $registration, ?array $ids): TestResponse => $this->callOperationFromRead('PUT', '/api/v1/registrations/'.$registration->public_id.'/completion', $ids === null ? ['status' => 'completed'] : ['status' => 'completed', 'certificationIds' => $ids], $as);
        $complete($all, null)->assertStatus(200)->assertJsonCount(2, 'earnedCertifications');
        $complete($some, [$second->public_id])->assertStatus(200)->assertJsonPath('earnedCertifications.0.id', $second->public_id);
        $complete($cleared, null)->assertStatus(200);
        $this->callOperationFromRead('DELETE', '/api/v1/registrations/'.$cleared->public_id.'/completion', headers: $as)->assertStatus(200)->assertJsonPath('completedAt', null);
        $complete($notCompleted, [$this->unknownId()->value])->assertStatus(422)->assertJsonPath('error.fields', ['certificationIds.0' => 'It is not a certification this class\'s program grants.']);
        $this->assertSame(0, $this->stored(CertificationHolding::class)->whereIn('certification_id', [$first->id, $second->id])->count(), 'Nothing is granted before submission.');

        $this->callOperationFromRead('POST', '/api/v1/sessions/'.$session->public_id.'/submitAttendance', headers: $as)->assertStatus(200);

        $held = fn (Registration $registration): array => $this->stored(CertificationHolding::class)->where('person_id', $registration->person_id)->orderBy('certification_id')->pluck('certification_id')->all();
        $this->assertSame([$first->id, $second->id], $held($all));
        $this->assertSame([$second->id], $held($some));
        $this->assertSame([], $held($notCompleted));
        $this->assertSame([], $held($cleared));
        $grant = $this->stored(CertificationGrant::class)->whereIn('certification_holding_id', $this->stored(CertificationHolding::class)->where('person_id', $all->person_id)->pluck('id'))->firstOrFail();
        $this->assertSame($session->id, $grant->session_id);
        $this->assertSame('session', $grant->method->value);
        $holding = $this->stored(CertificationHolding::class)->where('person_id', $all->person_id)->where('certification_id', $first->id)->sole();
        $this->callOperation('GET', '/api/v1/certificationHoldings/'.$holding->public_id, headers: $as)->assertStatus(200)
            ->assertJsonPath('lastGrant.sourceSession', ['id' => $session->public_id, 'name' => $program->name]);
    }

    public function test_completing_a_classs_refresher_renews_a_certification_held_and_due(): void
    {
        $session = $this->aClass(days: 3);
        $refreshed = $this->certificationOf($this->programOf($session), refresher: true, validityDays: 30);
        $holder = $this->member(null);
        $this->assertNotInstanceOf(Refusal::class, $this->app->make(CertificationHoldings::class)->grant($holder, $refreshed, GrantMethod::Hand, ActedBy::system(), 'Checked by hand.'));
        $registration = $this->registered($session, $holder);
        $this->travelTo($session->starts_at);
        [, $as] = $this->signedIn([Permission::EventsSessionSubmitAttendance, Permission::EventsAttendanceEdit, Permission::EventsCheckInDelete, Permission::EventsCheckInEdit, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::EventsCheckInCreate, Permission::EventsRegistrationSearchView, Permission::EventsRosterView, Permission::EventsSessionView, Permission::EventsCheckInSignatureRequestCreate]);
        $this->checkIn($session, $registration, $as)->assertStatus(201);
        $this->callOperationFromRead('PUT', '/api/v1/registrations/'.$registration->public_id.'/completion', ['status' => 'completed'], $as)->assertStatus(200);

        $this->callOperationFromRead('POST', '/api/v1/sessions/'.$session->public_id.'/submitAttendance', headers: $as)->assertStatus(200);

        $holding = $this->stored(CertificationHolding::class)->where('person_id', $holder->id)->where('certification_id', $refreshed->id)->sole();
        $grants = $this->stored(CertificationGrant::class)->where('certification_holding_id', $holding->id)->orderBy('id')->get();
        $this->assertCount(2, $grants, 'Due for renewal within its window, so the refresher renews it.');
        $this->assertSame($session->id, $grants->last()?->session_id);
    }

    public function test_a_class_renews_a_certification_its_program_grants_only_where_it_is_renewed_by_taking_the_program(): void
    {
        $session = $this->aClass(days: 3);
        $program = $this->programOf($session);
        $notRenewed = $this->certificationOf($program, validityDays: 30);
        $renewed = $this->app->make(Certifications::class)->create(new CertificationDetails('Sample certification '.bin2hex(random_bytes(3)), '', null, 30, 30, 30, [RenewalMethod::Program], $program, null));
        $holder = $this->member(null);
        foreach ([$notRenewed, $renewed] as $certification) {
            $this->assertNotInstanceOf(Refusal::class, $this->app->make(CertificationHoldings::class)->grant($holder, $certification, GrantMethod::Hand, ActedBy::system(), 'Checked by hand.'));
        }
        $registration = $this->registered($session, $holder);
        $this->travelTo($session->starts_at);
        [, $as] = $this->signedIn([Permission::EventsSessionSubmitAttendance, Permission::EventsAttendanceEdit, Permission::EventsCheckInDelete, Permission::EventsCheckInEdit, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::EventsCheckInCreate, Permission::EventsRegistrationSearchView, Permission::EventsRosterView, Permission::EventsSessionView, Permission::EventsCheckInSignatureRequestCreate], person: $this->member(null));
        $this->checkIn($session, $registration, $as)->assertStatus(201);
        $this->callOperationFromRead('PUT', '/api/v1/registrations/'.$registration->public_id.'/completion', ['status' => 'completed'], $as)->assertStatus(200);

        $this->callOperationFromRead('POST', '/api/v1/sessions/'.$session->public_id.'/submitAttendance', headers: $as)->assertStatus(200);

        $grants = fn (int $certificationKey): int => $this->stored(CertificationGrant::class)->whereIn('certification_holding_id', $this->stored(CertificationHolding::class)->where('person_id', $holder->id)->where('certification_id', $certificationKey)->pluck('id'))->count();
        $this->assertSame(1, $grants($notRenewed->id), 'Due for renewal, but not renewed by taking its program.');
        $this->assertSame(2, $grants($renewed->id), 'Renewed by taking its program.');
    }

    /**
     * A class taught by a person, with two people registered.
     *
     * @return array{0: Session, 1: Person}
     */
    private function taughtClass(): array
    {
        $session = $this->aClass();
        $teacher = $this->people->withSignIn();
        $this->teach($session, [$teacher]);
        $this->registered($session);
        $this->registered($session);

        return [$session, $teacher];
    }

    /**
     * Every operation of taking attendance on a class, each with the status a caller who may take it is
     * answered. The class's two registrations are used in turn: the first is checked in by the fixture,
     * so its check-in and completion can be changed, and the second checked in, and marked a no-show and
     * cleared, by the call.
     *
     * @param  Session  $session  The class, its day come.
     * @return array<string, array{0: \Closure(array<string, string>): TestResponse<Response>, 1: int}>
     */
    private function operations(Session $session): array
    {
        [$first, $second] = array_values($this->stored(Registration::class)->where('session_id', $session->id)->orderBy('id')->get()->all());
        $checkIns = $this->app->make(CheckIns::class);
        $checkIn = $checkIns->at($first) ?? $checkIns->checkIn($session, $first, false, true, ActedBy::system());
        $this->assertInstanceOf(CheckIn::class, $checkIn);
        $noShow = '/api/v1/registrations/'.$second->public_id.'/noShow';

        return [
            'listSessionRegistrations' => [fn (array $as): TestResponse => $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id.'/registrations', headers: $as), 200],
            'listSessionCheckIns' => [fn (array $as): TestResponse => $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id.'/checkIns', headers: $as), 200],
            'markRegistrationNoShow' => [fn (array $as): TestResponse => $this->callOperationFromRead('PUT', $noShow, headers: $as), 200],
            'clearRegistrationNoShow' => [fn (array $as): TestResponse => $this->callOperationFromRead('DELETE', $noShow, headers: $as), 200],
            'changeCheckIn' => [fn (array $as): TestResponse => $this->callOperationFromRead('PATCH', '/api/v1/checkIns/'.$checkIn->public_id, ['late' => true], $as), 200],
            'setRegistrationCompletion' => [fn (array $as): TestResponse => $this->callOperationFromRead('PUT', '/api/v1/registrations/'.$first->public_id.'/completion', ['status' => 'completed'], $as), 200],
            'clearRegistrationCompletion' => [fn (array $as): TestResponse => $this->callOperationFromRead('DELETE', '/api/v1/registrations/'.$first->public_id.'/completion', headers: $as), 200],
            'checkInRegistration' => [function (array $as) use ($session, $second): TestResponse {
                $response = $this->checkIn($session, $second, $as);
                if ($response->getStatusCode() === 201) {
                    $this->callOperationFromRead('DELETE', '/api/v1/checkIns/'.$response->json('id'), headers: $as)->assertStatus(204);
                }

                return $response;
            }, 201],
            'removeCheckIn' => [fn (array $as): TestResponse => $this->callOperationFromRead('DELETE', '/api/v1/checkIns/'.$checkIn->public_id, headers: $as), 204],
        ];
    }
}
