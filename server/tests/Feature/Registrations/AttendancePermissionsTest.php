<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Contracts\Events\Teaching;
use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\Permission;
use App\Enums\Certifications\GrantMethod;
use App\Enums\Certifications\RenewalMethod;
use App\Enums\Events\EventAudience;
use App\Enums\Events\EventRegistration;
use App\Models\Certifications\CertificationGrant;
use App\Models\Certifications\CertificationHolding;
use App\Models\Events\Event;
use App\Models\People\Person;
use App\Models\Registrations\EventCheckIn;
use App\Models\Registrations\Registration;
use App\Services\Certifications\CertificationHoldings;
use App\Services\Certifications\Certifications;
use App\Services\Events\EventBook;
use App\Services\Registrations\CheckIns;
use App\Support\ActedBy;
use App\Support\Certifications\CertificationFacts;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Database\Fixtures\EventFixture;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Who takes a class's attendance, what an instructor is given of a person, and the grants submission
 * makes (docs/design.md EVT-9, EVT-10, EVT-11, CERT-3, CERT-7, PRM-15, SEC-2): the critical test set. Each
 * operation answers an instructor of the class and refuses one of another class of the same course, a
 * caller with no live second factor and a personal token; after submission an instructor is refused and a
 * manager let through. The relationship `instructor` holds exactly where `teaching` counts the class. The
 * roster's row as an instructor reads it holds nothing more than taking attendance needs, and a caller who
 * does not teach the class is given only the people whose names they may see; no key reads a roster.
 * Nobody but an events admin marks their own completion. A grant follows a completion only once
 * attendance is submitted, with the class as its source, and only while a check-in stands; a manager's
 * mark after it grants at once and is announced once. A class renews only what its course renews.
 */
final class AttendancePermissionsTest extends AttendanceTestCase
{
    public function test_each_operation_answers_an_instructor_of_the_class(): void
    {
        [$event, $teacher] = $this->taughtClass();
        $this->travelTo($this->meetings($event)[0]->starts_at);
        [, $as] = $this->signedIn(person: $teacher);

        foreach ($this->operations($event) as $name => [$call, $status]) {
            $this->answered($call($as), $status, $name);
        }
        $this->callOperationFromRead('POST', '/api/v1/events/'.$event->public_id.'/submitAttendance', headers: $as)->assertStatus(200);
    }

    public function test_an_instructor_of_another_class_of_the_same_course_and_no_live_second_factor_are_refused(): void
    {
        [$event, $teacher] = $this->taughtClass();
        $sibling = $this->aClass(courseId: $this->courseOf($event)->public_id);
        $other = $this->people->withSignIn();
        $this->teach($sibling, [$other]);
        $this->travelTo($this->meetings($event)[0]->starts_at);
        [, $asOther] = $this->signedIn(person: $other);
        $lapsed = $this->callers->signedIn($teacher, secondFactor: false)['headers'];
        $operations = $this->operations($event);
        $before = $this->stored(EventCheckIn::class)->count();

        foreach ($operations as $name => [$call]) {
            $this->answered($call($asOther), 403, $name)->assertJsonPath('error.code', 'permissionMissing');
            $this->answered($call($lapsed), 403, $name)->assertJsonPath('error.code', 'secondFactorNeeded');
        }
        $this->callOperationFromRead('POST', '/api/v1/events/'.$event->public_id.'/submitAttendance', headers: $asOther)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->assertSame($before, $this->stored(EventCheckIn::class)->count());
        $this->assertNull($this->stored(Event::class)->whereKey($event->id)->sole()->attendance_submitted_at);
    }

    public function test_after_submission_an_instructor_is_refused_and_a_manager_let_through(): void
    {
        [$event, $teacher] = $this->taughtClass(meetings: 2);
        [$first, $last] = $this->meetings($event);
        $this->travelTo($last->starts_at);
        [, $asTeacher] = $this->signedIn(person: $teacher);
        $this->callOperationFromRead('POST', '/api/v1/events/'.$event->public_id.'/submitAttendance', headers: $asTeacher)->assertStatus(200);

        foreach ($this->operations($event) as $name => [$call]) {
            if (! str_starts_with($name, 'list')) {
                $this->answered($call($asTeacher), 409, $name)->assertJsonPath('error.code', 'attendanceSubmitted');
            }
        }

        $this->travelTo($last->ends_at->addMinute());
        [, $asTeacher] = $this->signedIn(person: $teacher);
        [, $manager] = $this->signedIn([Permission::EventsEventCancel, Permission::EventsEventCreate, Permission::EventsEventEdit, Permission::EventsEventPublish, Permission::EventsEventRepeat, Permission::EventsEventAreaView, Permission::EventsEventChangeRequestListView, Permission::EventsEventPublisherEdit, Permission::EventsEventSubmitAttendance, Permission::EventsEventAttendanceEdit, Permission::EventsEventCheckInDelete, Permission::EventsEventCheckInEdit, Permission::EventsEventPurchaseView, Permission::EventsEventRegistrationView, Permission::EventsEventWaitlistEntryView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::EventsEventCheckInCreate, Permission::EventsEventRegistrationSearchView, Permission::EventsEventRosterView, Permission::EventsEventView, Permission::EventsCheckInSignatureRequestCreate], person: $this->member(null));
        foreach ($this->operations($event) as $name => [$call, $status]) {
            $this->answered($call($asTeacher), 403, $name.': the class is done with, so the relationship holds no more')->assertJsonPath('error.code', 'permissionMissing');
            $this->answered($call($manager), $status, $name);
        }
        $this->assertSame($first->event_id, $event->id);
    }

    public function test_a_caller_who_does_not_teach_the_class_is_given_only_the_people_whose_names_they_may_see_and_one_who_teaches_it_every_one(): void
    {
        [$event, $teacher] = $this->taughtClass();
        $this->travelTo($this->meetings($event)[0]->starts_at);
        $operations = $this->operations($event);
        [, $blind] = $this->signedIn([Permission::EventsEventSubmitAttendance, Permission::EventsEventAttendanceEdit, Permission::EventsEventCheckInDelete, Permission::EventsEventCheckInEdit, Permission::EventsEventPurchaseView, Permission::EventsEventRegistrationView, Permission::EventsEventWaitlistEntryView, Permission::EventsEventCheckInCreate, Permission::EventsEventRegistrationSearchView, Permission::EventsEventRosterView, Permission::EventsEventView, Permission::EventsCheckInSignatureRequestCreate], person: $this->member(null));
        $checkIns = $this->stored(EventCheckIn::class)->count();
        $unknown = $this->callOperationFromRead('PUT', '/api/v1/eventRegistrations/'.$this->unknownId()->value.'/noShows/'.$this->meetings($event)[0]->public_id, headers: $blind)->assertStatus(403);

        $this->callOperation('GET', '/api/v1/events/'.$event->public_id.'/registrations', headers: $blind)->assertStatus(200)->assertJsonCount(0, 'items');
        $this->callOperation('GET', '/api/v1/events/'.$event->public_id.'/checkIns', headers: $blind)->assertStatus(200)->assertJsonCount(0, 'items');
        foreach ($operations as $name => [$call]) {
            if (str_starts_with($name, 'list')) {
                continue;
            }
            $answer = $call($blind);
            if ($name === 'checkInRegistration') {
                $this->answered($answer, 422, $name)->assertJsonPath('error.fields', ['eventRegistrationId' => 'It names no registration on record.']);

                continue;
            }
            $this->answered($answer, 403, $name)->assertJsonPath('error.code', 'permissionMissing');
            $this->assertSame(array_diff_key((array) $unknown->json('error'), ['requestId' => true]), array_diff_key((array) $answer->json('error'), ['requestId' => true]), "{$name} refuses a person not given exactly as an id that names nobody.");
        }
        $this->assertSame($checkIns, $this->stored(EventCheckIn::class)->count());
        $this->assertSame(0, $this->stored(Registration::class)->where('event_id', $event->id)->whereNotNull('completed_at')->count(), 'Nothing is marked.');

        [, $teacherWithRole] = $this->signedIn([Permission::EventsEventPurchaseView, Permission::EventsEventRegistrationView, Permission::EventsEventWaitlistEntryView, Permission::EventsEventRosterView], person: $teacher);
        $this->callOperation('GET', '/api/v1/events/'.$event->public_id.'/registrations', headers: $teacherWithRole)->assertStatus(200)->assertJsonCount(2, 'items');
        $this->callOperation('GET', '/api/v1/events/'.$event->public_id.'/checkIns', headers: $teacherWithRole)->assertStatus(200)->assertJsonCount(1, 'items');
    }

    public function test_nobody_but_an_events_admin_marks_their_own_completion(): void
    {
        $event = $this->aClass();
        $certification = $this->certificationOf($this->courseOf($event));
        $teacher = $this->member(null);
        $this->teach($event, [$teacher]);
        $own = $this->registered($event, $teacher);
        $meeting = $this->meetings($event)[0];
        $this->travelTo($meeting->starts_at);
        [, $as] = $this->signedIn(person: $teacher);
        $this->checkIn($event, $own, $meeting, $as)->assertStatus(201);
        $path = '/api/v1/eventRegistrations/'.$own->public_id.'/completion';

        $this->callOperationFromRead('PUT', $path, [], $as)->assertStatus(422)->assertJsonPath('error.code', 'ownRegistration')->assertJsonPath('error.message', 'An events admin marks your own completion.');
        $this->callOperationFromRead('DELETE', $path, headers: $as)->assertStatus(422)->assertJsonPath('error.code', 'ownRegistration');
        $this->assertNull($this->stored(Registration::class)->whereKey($own->id)->sole()->completed_at);
        [, $manager] = $this->signedIn([Permission::EventsEventCancel, Permission::EventsEventCreate, Permission::EventsEventEdit, Permission::EventsEventPublish, Permission::EventsEventRepeat, Permission::EventsEventAreaView, Permission::EventsEventChangeRequestListView, Permission::EventsEventPublisherEdit, Permission::EventsEventSubmitAttendance, Permission::EventsEventAttendanceEdit, Permission::EventsEventCheckInDelete, Permission::EventsEventCheckInEdit, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::EventsEventCheckInCreate, Permission::EventsEventRegistrationSearchView, Permission::EventsEventRosterView, Permission::EventsEventView, Permission::EventsCheckInSignatureRequestCreate], person: $teacher);
        $this->callOperationFromRead('PUT', $path, [], $manager)->assertStatus(200);
        $this->callOperationFromRead('POST', '/api/v1/events/'.$event->public_id.'/submitAttendance', headers: $manager)->assertStatus(200);
        $this->assertSame(1, $this->stored(CertificationHolding::class)->where('person_id', $teacher->id)->where('certification_id', $certification->id)->count(), 'Granted once an events admin marked it.');
    }

    public function test_a_managers_mark_after_submission_grants_everything_earned_at_once_announces_once_and_clearing_it_revokes_nothing(): void
    {
        $event = $this->aClass();
        $first = $this->certificationOf($this->courseOf($event));
        $second = $this->certificationOf($this->courseOf($event));
        $registration = $this->registered($event);
        $meeting = $this->meetings($event)[0];
        $this->travelTo($meeting->starts_at);
        [, $manager] = $this->signedIn([Permission::EventsEventCancel, Permission::EventsEventCreate, Permission::EventsEventEdit, Permission::EventsEventPublish, Permission::EventsEventRepeat, Permission::EventsEventAreaView, Permission::EventsEventChangeRequestListView, Permission::EventsEventPublisherEdit, Permission::EventsEventSubmitAttendance, Permission::EventsEventAttendanceEdit, Permission::EventsEventCheckInDelete, Permission::EventsEventCheckInEdit, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::EventsEventCheckInCreate, Permission::EventsEventRegistrationSearchView, Permission::EventsEventRosterView, Permission::EventsEventView, Permission::EventsCheckInSignatureRequestCreate], person: $this->member(null));
        $this->checkIn($event, $registration, $meeting, $manager)->assertStatus(201);
        $path = '/api/v1/eventRegistrations/'.$registration->public_id.'/completion';
        $this->callOperationFromRead('PUT', $path, [], $manager)->assertStatus(200);
        // As a mark that passed a submission left it: marked, earned, submitted, and nothing granted.
        DB::transaction(function () use ($event): void {
            $stored = $this->stored(Event::class)->whereKey($event->id)->sole();
            $stored->attendance_submitted_at = CarbonImmutable::now();
            $stored->save();
        });
        $held = fn (): array => $this->stored(CertificationHolding::class)->where('person_id', $registration->person_id)->orderBy('certification_id')->pluck('certification_id')->all();
        $this->assertSame([], $held());

        $this->callOperationFromRead('PUT', $path, ['certificationIds' => [$first->public_id, $second->public_id]], $manager)->assertStatus(200);

        $this->assertSame([$first->id, $second->id], $held(), 'Everything earned and not held is granted at once, not only what the call added.');
        $this->assertSame(1, $this->hooksOf('registration.completed', $registration->public_id));
        $this->callOperationFromRead('DELETE', $path, headers: $manager)->assertStatus(200)->assertJsonPath('completedAt', null);
        $this->assertSame([$first->id, $second->id], $held(), 'Clearing it revokes nothing.');
        $this->callOperationFromRead('PUT', $path, [], $manager)->assertStatus(200);
        $this->assertSame(1, $this->hooksOf('registration.completed', $registration->public_id), 'A completion is announced once.');
    }

    public function test_a_completion_needs_a_check_in_for_as_long_as_it_stands(): void
    {
        $event = $this->aClass();
        $certification = $this->certificationOf($this->courseOf($event));
        $undone = $this->registered($event);
        $neverCame = $this->registered($event);
        $meeting = $this->meetings($event)[0];
        $this->travelTo($meeting->starts_at);
        [, $as] = $this->signedIn([Permission::EventsEventSubmitAttendance, Permission::EventsEventAttendanceEdit, Permission::EventsEventCheckInDelete, Permission::EventsEventCheckInEdit, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::EventsEventCheckInCreate, Permission::EventsEventRegistrationSearchView, Permission::EventsEventRosterView, Permission::EventsEventView, Permission::EventsCheckInSignatureRequestCreate], person: $this->member(null));
        $made = $this->checkIn($event, $undone, $meeting, $as)->assertStatus(201);
        $this->callOperationFromRead('PUT', '/api/v1/eventRegistrations/'.$undone->public_id.'/completion', [], $as)->assertStatus(200);

        $this->callOperationFromRead('DELETE', '/api/v1/eventCheckIns/'.$made->json('id'), headers: $as)->assertStatus(204);

        $this->assertNull($this->stored(Registration::class)->whereKey($undone->id)->sole()->completed_at, 'Removing the last check-in clears the mark.');
        DB::transaction(function () use ($neverCame): void {
            $marked = $this->stored(Registration::class)->whereKey($neverCame->id)->sole();
            $marked->completed_at = CarbonImmutable::now();
            $marked->save();
        });
        $this->callOperationFromRead('POST', '/api/v1/events/'.$event->public_id.'/submitAttendance', headers: $as)->assertStatus(200);
        $this->assertSame(0, $this->stored(CertificationHolding::class)->where('certification_id', $certification->id)->count(), 'Only a registration checked in at a meeting completes.');
    }

    public function test_an_instructor_who_submits_after_the_class_has_ended_is_told_when(): void
    {
        $event = $this->aClass();
        $teacher = $this->member(null);
        $this->teach($event, [$teacher]);
        $this->registered($event);
        $this->travelTo($this->meetings($event)[0]->ends_at->addMinute());
        [, $as] = $this->signedIn(person: $teacher);

        $this->callOperationFromRead('POST', '/api/v1/events/'.$event->public_id.'/submitAttendance', headers: $as)->assertStatus(200)->assertJsonPath('attendanceSubmittedAt', fn (mixed $at): bool => is_string($at));
        $this->assertArrayNotHasKey('attendanceSubmittedAt', (array) $this->callOperation('GET', '/api/v1/events/'.$event->public_id, headers: $as)->json(), 'Their right ended with it.');
    }

    public function test_the_relationship_holds_exactly_where_teaching_counts_the_class(): void
    {
        $teaching = $this->app->make(Teaching::class);
        $answers = $this->app->make(PermissionAnswer::class);
        $holds = function (Event $event, ?\Closure $then = null) use ($teaching, $answers): array {
            $teacher = $this->people->withSignIn();
            $this->teach($event, [$teacher]);
            if ($then !== null) {
                $event = $then($event);
            }
            $caller = $this->callers->caller($teacher);

            return [$teaching->teaches($teacher), $answers->forRecord($caller, [Permission::EventsEventSubmitAttendance, Permission::EventsEventMineSubmitAttendance, Permission::EventsEventCheckInCreate, Permission::EventsEventRegistrationSearchView, Permission::EventsEventRosterView, Permission::EventsEventView, Permission::EventsCheckInSignatureRequestCreate], $event) === true, $answers->forRecord($caller, [Permission::EventsEventRosterView, Permission::EventsEventRosterMineView], $event) === true];
        };
        $course = $this->ground->membersCourse($this->money(0), 10);

        $this->assertSame([true, true, true], $holds($this->aClass(meetings: 2)), 'A class with a meeting to come.');
        $cancel = function (Event $event): Event {
            $canceled = $this->app->make(EventBook::class)->cancel($event, 'The room flooded.');
            $this->assertInstanceOf(Event::class, $canceled);

            return $canceled;
        };
        $this->assertSame([false, false, false], $holds($this->aClass(), $cancel), 'A canceled class.');
        $draft = $this->events->event('A draft class', [$this->category], EventFixture::area($this->ground->area()), $this->at(5), ['courseId' => $course->id, 'audience' => EventAudience::Members], publish: false);
        $this->assertSame([false, false, false], $holds($draft), 'A draft.');
        $private = $this->events->event('A private class', [$this->category], EventFixture::area($this->ground->area()), $this->at(6), ['courseId' => $course->id, 'private' => true], publish: false);
        $this->assertSame([true, true, true], $holds($private), 'A private class counts as any other does.');
        $meetup = $this->events->event('A meetup', [$this->category], EventFixture::area($this->ground->area()), $this->at(7), ['registration' => EventRegistration::None]);
        $this->assertSame([false, false, false], $holds($meetup), 'An event nobody registers for here has no roster to take.');

        [$several, $teacher] = $this->taughtClass(meetings: 2);
        [$first, $last] = $this->meetings($several);
        $this->travelTo($first->ends_at->addMinute());
        $caller = $this->callers->caller($teacher);
        $this->assertSame([true, true], [$teaching->teaches($teacher), $answers->forRecord($caller, [Permission::EventsEventSubmitAttendance, Permission::EventsEventMineSubmitAttendance, Permission::EventsEventCheckInCreate, Permission::EventsEventRegistrationSearchView, Permission::EventsEventRosterView, Permission::EventsEventView, Permission::EventsCheckInSignatureRequestCreate], $several) === true], 'One meeting still to come.');
        $this->travelTo($last->ends_at->addMinute());
        $caller = $this->callers->caller($teacher);
        $this->assertSame([true, true], [$teaching->teaches($teacher), $answers->forRecord($caller, [Permission::EventsEventSubmitAttendance, Permission::EventsEventMineSubmitAttendance, Permission::EventsEventCheckInCreate, Permission::EventsEventRegistrationSearchView, Permission::EventsEventRosterView, Permission::EventsEventView, Permission::EventsCheckInSignatureRequestCreate], $several) === true], 'Over, with attendance still to submit.');
        $this->callOperationFromRead('POST', '/api/v1/events/'.$several->public_id.'/submitAttendance', headers: $this->signedIn(person: $teacher)[1])->assertStatus(200);
        $caller = $this->callers->caller($teacher);
        $this->assertSame([false, false, false], [$teaching->teaches($teacher), $answers->forRecord($caller, [Permission::EventsEventSubmitAttendance, Permission::EventsEventMineSubmitAttendance, Permission::EventsEventCheckInCreate, Permission::EventsEventRegistrationSearchView, Permission::EventsEventRosterView, Permission::EventsEventView, Permission::EventsCheckInSignatureRequestCreate], $several) === true, $answers->forRecord($caller, [Permission::EventsEventRosterView, Permission::EventsEventRosterMineView], $several) === true], 'Submitted and over.');
    }

    public function test_the_roster_as_an_instructor_reads_it_holds_only_what_taking_attendance_needs(): void
    {
        [$event, $teacher] = $this->taughtClass();
        $this->travelTo($this->meetings($event)[0]->starts_at);
        [, $as] = $this->signedIn(person: $teacher);

        $rows = (array) $this->callOperation('GET', '/api/v1/events/'.$event->public_id.'/registrations', headers: $as)->assertStatus(200)->json('items');

        $this->assertCount(2, $rows);
        foreach ($rows as $row) {
            $this->assertSame(['id', 'etag', 'person', 'state', 'toSign', 'guestCount', 'passIssuedAt', 'hasPhoto', 'attendance', 'checkedInAt', 'completedAt', 'earnedCertifications', 'noShowMeetingIds', 'emailHint', 'guardianOnRecord', 'pricingLevel'], array_keys((array) $row));
            $this->assertSame(['id', 'etag', 'name'], array_keys((array) $row['person']));
        }
        [, $member] = $this->signedIn(person: $this->member(null));
        [, $eventsRole] = $this->signedIn([Permission::EventsEventPurchaseView, Permission::EventsEventRegistrationView, Permission::EventsEventWaitlistEntryView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::EventsEventRosterView], person: $this->member(null));
        foreach (['purchases', 'waitlistEntries', 'accessRecords'] as $list) {
            $path = '/api/v1/events/'.$event->public_id.'/'.$list;
            $asMember = $this->callOperation('GET', $path, headers: $member);
            $this->callOperation('GET', $path, headers: $as)->assertStatus($asMember->getStatusCode())->assertJsonPath('error.code', $asMember->json('error.code'));
            $this->assertSame(403, $asMember->getStatusCode(), $list);
            if ($list !== 'accessRecords') {
                $this->callOperation('GET', $path, headers: $eventsRole)->assertStatus(200);
            }
        }
        $this->callOperation('GET', '/api/v1/events/'.$event->public_id, headers: $as)->assertStatus(200)->assertJsonMissingPath('state')->assertJsonMissingPath('onlineLink');
        $whole = (array) $this->callOperation('GET', '/api/v1/events/'.$event->public_id.'/registrations', headers: $eventsRole)->assertStatus(200)->json('items.0');
        $this->assertArrayHasKey('createdAt', $whole, 'A caller who holds the permission to see who is registered reads the row whole.');
    }

    public function test_a_completion_grants_its_certifications_with_the_class_as_their_source_once_attendance_is_submitted(): void
    {
        $event = $this->aClass();
        $course = $this->courseOf($event);
        $first = $this->certificationOf($course);
        $second = $this->certificationOf($course);
        $all = $this->registered($event);
        $some = $this->registered($event);
        $notCompleted = $this->registered($event);
        $cleared = $this->registered($event);
        $meeting = $this->meetings($event)[0];
        $this->travelTo($meeting->starts_at);
        [, $as] = $this->signedIn([Permission::EventsEventSubmitAttendance, Permission::EventsEventAttendanceEdit, Permission::EventsEventCheckInDelete, Permission::EventsEventCheckInEdit, Permission::CertificationsCertificationHoldingView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::EventsEventCheckInCreate, Permission::EventsEventRegistrationSearchView, Permission::EventsEventRosterView, Permission::EventsEventView, Permission::EventsCheckInSignatureRequestCreate], person: $this->member(null));
        foreach ([$all, $some, $notCompleted, $cleared] as $registration) {
            $this->checkIn($event, $registration, $meeting, $as)->assertStatus(201);
        }
        $complete = fn (Registration $registration, ?array $ids): TestResponse => $this->callOperationFromRead('PUT', '/api/v1/eventRegistrations/'.$registration->public_id.'/completion', $ids === null ? [] : ['certificationIds' => $ids], $as);
        $complete($all, null)->assertStatus(200)->assertJsonCount(2, 'earnedCertifications');
        $complete($some, [$second->public_id])->assertStatus(200)->assertJsonPath('earnedCertifications.0.id', $second->public_id);
        $complete($cleared, null)->assertStatus(200);
        $this->callOperationFromRead('DELETE', '/api/v1/eventRegistrations/'.$cleared->public_id.'/completion', headers: $as)->assertStatus(200)->assertJsonPath('completedAt', null);
        $complete($notCompleted, [$this->unknownId()->value])->assertStatus(422)->assertJsonPath('error.fields', ['certificationIds.0' => 'It is not a certification this class\'s course grants.']);
        $this->assertSame(0, $this->stored(CertificationHolding::class)->whereIn('certification_id', [$first->id, $second->id])->count(), 'Nothing is granted before submission.');

        $this->callOperationFromRead('POST', '/api/v1/events/'.$event->public_id.'/submitAttendance', headers: $as)->assertStatus(200);

        $held = fn (Registration $registration): array => $this->stored(CertificationHolding::class)->where('person_id', $registration->person_id)->orderBy('certification_id')->pluck('certification_id')->all();
        $this->assertSame([$first->id, $second->id], $held($all));
        $this->assertSame([$second->id], $held($some));
        $this->assertSame([], $held($notCompleted));
        $this->assertSame([], $held($cleared));
        $grant = $this->stored(CertificationGrant::class)->whereIn('certification_holding_id', $this->stored(CertificationHolding::class)->where('person_id', $all->person_id)->pluck('id'))->firstOrFail();
        $this->assertSame($event->id, $grant->event_id);
        $this->assertSame('class', $grant->method->value);
        $holding = $this->stored(CertificationHolding::class)->where('person_id', $all->person_id)->where('certification_id', $first->id)->sole();
        $this->callOperation('GET', '/api/v1/certificationHoldings/'.$holding->public_id, headers: $as)->assertStatus(200)
            ->assertJsonPath('lastGrant.sourceEvent', ['id' => $event->public_id, 'title' => $course->name]);
    }

    public function test_completing_a_classs_refresher_renews_a_certification_held_and_due(): void
    {
        $event = $this->aClass(days: 3);
        $refreshed = $this->certificationOf($this->courseOf($event), refresher: true, validityDays: 30);
        $holder = $this->member(null);
        $this->assertNotInstanceOf(Refusal::class, $this->app->make(CertificationHoldings::class)->grant($holder, $refreshed, GrantMethod::Hand, ActedBy::system(), 'Checked by hand.'));
        $registration = $this->registered($event, $holder);
        $meeting = $this->meetings($event)[0];
        $this->travelTo($meeting->starts_at);
        [, $as] = $this->signedIn([Permission::EventsEventSubmitAttendance, Permission::EventsEventAttendanceEdit, Permission::EventsEventCheckInDelete, Permission::EventsEventCheckInEdit, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::EventsEventCheckInCreate, Permission::EventsEventRegistrationSearchView, Permission::EventsEventRosterView, Permission::EventsEventView, Permission::EventsCheckInSignatureRequestCreate]);
        $this->checkIn($event, $registration, $meeting, $as)->assertStatus(201);
        $this->callOperationFromRead('PUT', '/api/v1/eventRegistrations/'.$registration->public_id.'/completion', [], $as)->assertStatus(200);

        $this->callOperationFromRead('POST', '/api/v1/events/'.$event->public_id.'/submitAttendance', headers: $as)->assertStatus(200);

        $holding = $this->stored(CertificationHolding::class)->where('person_id', $holder->id)->where('certification_id', $refreshed->id)->sole();
        $grants = $this->stored(CertificationGrant::class)->where('certification_holding_id', $holding->id)->orderBy('id')->get();
        $this->assertCount(2, $grants, 'Due for renewal within its window, so the refresher renews it.');
        $this->assertSame($event->id, $grants->last()?->event_id);
    }

    public function test_a_class_renews_a_certification_its_course_grants_only_where_it_is_renewed_by_taking_the_course(): void
    {
        $event = $this->aClass(days: 3);
        $course = $this->courseOf($event);
        $notRenewed = $this->certificationOf($course, validityDays: 30);
        $renewed = $this->app->make(Certifications::class)->create(new CertificationFacts('Sample certification '.bin2hex(random_bytes(3)), '', null, 30, 30, 30, [RenewalMethod::Course], $course, null, true));
        $holder = $this->member(null);
        foreach ([$notRenewed, $renewed] as $certification) {
            $this->assertNotInstanceOf(Refusal::class, $this->app->make(CertificationHoldings::class)->grant($holder, $certification, GrantMethod::Hand, ActedBy::system(), 'Checked by hand.'));
        }
        $registration = $this->registered($event, $holder);
        $meeting = $this->meetings($event)[0];
        $this->travelTo($meeting->starts_at);
        [, $as] = $this->signedIn([Permission::EventsEventSubmitAttendance, Permission::EventsEventAttendanceEdit, Permission::EventsEventCheckInDelete, Permission::EventsEventCheckInEdit, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::EventsEventCheckInCreate, Permission::EventsEventRegistrationSearchView, Permission::EventsEventRosterView, Permission::EventsEventView, Permission::EventsCheckInSignatureRequestCreate], person: $this->member(null));
        $this->checkIn($event, $registration, $meeting, $as)->assertStatus(201);
        $this->callOperationFromRead('PUT', '/api/v1/eventRegistrations/'.$registration->public_id.'/completion', [], $as)->assertStatus(200);

        $this->callOperationFromRead('POST', '/api/v1/events/'.$event->public_id.'/submitAttendance', headers: $as)->assertStatus(200);

        $grants = fn (int $certificationKey): int => $this->stored(CertificationGrant::class)->whereIn('certification_holding_id', $this->stored(CertificationHolding::class)->where('person_id', $holder->id)->where('certification_id', $certificationKey)->pluck('id'))->count();
        $this->assertSame(1, $grants($notRenewed->id), 'Due for renewal, but not renewed by taking its course.');
        $this->assertSame(2, $grants($renewed->id), 'Renewed by taking its course.');
    }

    /**
     * A class taught by a person, with two people registered, and the meetings planned.
     *
     * @param  int  $meetings  How many meetings it has.
     * @return array{0: Event, 1: Person}
     */
    private function taughtClass(int $meetings = 1): array
    {
        $event = $this->aClass(meetings: $meetings);
        $teacher = $this->people->withSignIn();
        $this->teach($event, [$teacher]);
        $this->registered($event);
        $this->registered($event);

        return [$event, $teacher];
    }

    /**
     * Every operation of taking attendance on a class, each with the status a caller who may take it is
     * answered. The class's two registrations are used in turn: the first is checked in by the fixture,
     * so its check-in and completion can be changed, and the second checked in, and marked a no-show and
     * cleared at the meeting, by the call.
     *
     * @param  Event  $event  The class, its meeting's day come.
     * @return array<string, array{0: \Closure(array<string, string>): TestResponse<Response>, 1: int}>
     */
    private function operations(Event $event): array
    {
        [$first, $second] = array_values($this->stored(Registration::class)->where('event_id', $event->id)->orderBy('id')->get()->all());
        $meeting = $this->meetings($event)[0];
        $checkIns = $this->app->make(CheckIns::class);
        $checkIn = $checkIns->at($first, $meeting) ?? $checkIns->checkIn($event, $first, $meeting, false, true, ActedBy::system());
        $this->assertInstanceOf(EventCheckIn::class, $checkIn);
        $noShow = '/api/v1/eventRegistrations/'.$second->public_id.'/noShows/'.$meeting->public_id;

        return [
            'listEventRegistrations' => [fn (array $as): TestResponse => $this->callOperation('GET', '/api/v1/events/'.$event->public_id.'/registrations', headers: $as), 200],
            'listEventCheckIns' => [fn (array $as): TestResponse => $this->callOperation('GET', '/api/v1/events/'.$event->public_id.'/checkIns', headers: $as), 200],
            'markRegistrationNoShow' => [fn (array $as): TestResponse => $this->callOperationFromRead('PUT', $noShow, headers: $as), 200],
            'clearRegistrationNoShow' => [fn (array $as): TestResponse => $this->callOperationFromRead('DELETE', $noShow, headers: $as), 200],
            'changeEventCheckIn' => [fn (array $as): TestResponse => $this->callOperationFromRead('PATCH', '/api/v1/eventCheckIns/'.$checkIn->public_id, ['late' => true], $as), 200],
            'setRegistrationCompletion' => [fn (array $as): TestResponse => $this->callOperationFromRead('PUT', '/api/v1/eventRegistrations/'.$first->public_id.'/completion', [], $as), 200],
            'clearRegistrationCompletion' => [fn (array $as): TestResponse => $this->callOperationFromRead('DELETE', '/api/v1/eventRegistrations/'.$first->public_id.'/completion', headers: $as), 200],
            'checkInRegistration' => [function (array $as) use ($event, $second, $meeting): TestResponse {
                $response = $this->checkIn($event, $second, $meeting, $as);
                if ($response->getStatusCode() === 201) {
                    $this->callOperationFromRead('DELETE', '/api/v1/eventCheckIns/'.$response->json('id'), headers: $as)->assertStatus(204);
                }

                return $response;
            }, 201],
            'removeEventCheckIn' => [fn (array $as): TestResponse => $this->callOperationFromRead('DELETE', '/api/v1/eventCheckIns/'.$checkIn->public_id, headers: $as), 204],
        ];
    }
}
