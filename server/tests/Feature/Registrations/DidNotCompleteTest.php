<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Enums\Catalogue\Permission;
use App\Models\Certifications\Certification;
use App\Models\Certifications\CertificationHolding;
use App\Models\Events\Event;
use App\Models\People\Person;
use App\Models\Registrations\Registration;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Did not complete (docs/design.md EVT-10, W-46): an instructor, or an admin who takes attendance, marks a
 * person who came as Did not complete, with a note for whoever teaches them next. The note is kept, the
 * submission grants nothing for it, the person reads that they did not complete the class and never the
 * note, and an admin who sees who is registered reads it. A later class of the course shows it on the
 * person's row to its instructor, and a caller who marks attendance without reading the roster, as a
 * check-in tablet's key, is given the row without the note. A person marked completed afterwards is
 * granted what the course gives. The clock stands still.
 */
final class DidNotCompleteTest extends AttendanceTestCase
{
    /** What taking a class's attendance asks, without reading the roster. */
    private const array MARKING = [Permission::EventsEventSubmitAttendance, Permission::EventsEventAttendanceEdit, Permission::EventsEventCheckInDelete, Permission::EventsEventCheckInEdit, Permission::EventsEventPurchaseView, Permission::EventsEventRegistrationView, Permission::EventsEventWaitlistEntryView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::EventsEventCheckInCreate, Permission::EventsEventRegistrationSearchView, Permission::EventsEventView, Permission::EventsCheckInSignatureRequestCreate];

    /** What managing events adds, so a mark after submission takes effect at once. */
    private const array MANAGING = [Permission::EventsEventCancel, Permission::EventsEventCreate, Permission::EventsEventEdit, Permission::EventsEventPublish, Permission::EventsEventRepeat, Permission::EventsEventAreaView, Permission::EventsEventChangeRequestListView, Permission::EventsEventPublisherEdit];

    private const string NOTE = 'Left before the router practice. Needs the hands-on part again.';

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
    }

    public function test_the_note_is_kept_nothing_is_granted_and_the_person_reads_the_mark_without_the_note(): void
    {
        [$event, $certification, $registration, $person, $as] = $this->checkedInClass();

        $this->mark($registration, ['status' => 'incomplete', 'note' => self::NOTE], $as)->assertStatus(200)
            ->assertJsonPath('completionNote', self::NOTE)->assertJsonPath('completedAt', null)->assertJsonPath('notCompletedAt', fn (mixed $at): bool => is_string($at));
        [, $own] = $this->signedIn(person: $person);
        $mine = fn (): array => (array) $this->callOperation('GET', '/api/v1/eventRegistrations/'.$registration->public_id, headers: $own)->assertStatus(200)->json();
        $this->assertNull($mine()['notCompletedAt'], 'The mark shows to the person once attendance is submitted.');
        $this->callOperationFromRead('POST', '/api/v1/events/'.$event->public_id.'/submitAttendance', headers: $as)->assertStatus(200);

        $this->assertSame(0, $this->stored(CertificationHolding::class)->where('certification_id', $certification->id)->where('person_id', $person->id)->count(), 'Nothing is granted.');
        $this->assertSame(self::NOTE, $this->stored(Registration::class)->whereKey($registration->id)->value('completion_note'));
        $this->assertIsString($mine()['notCompletedAt']);
        $this->assertArrayNotHasKey('completionNote', $mine(), 'The person never reads the note.');
        $this->callOperation('GET', '/api/v1/eventRegistrations/'.$registration->public_id, headers: $as)->assertStatus(200)->assertJsonPath('completionNote', self::NOTE);
    }

    public function test_a_note_is_required_and_no_certification_goes_with_it(): void
    {
        [, , $registration, , $as] = $this->checkedInClass();

        $this->mark($registration, ['status' => 'incomplete'], $as)->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
        $this->mark($registration, ['status' => 'incomplete', 'note' => self::NOTE, 'certificationIds' => []], $as)->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
        $this->assertNull($this->stored(Registration::class)->whereKey($registration->id)->value('not_completed_at'), 'Nothing is marked.');
    }

    public function test_a_later_class_of_the_course_shows_the_note_to_its_instructor_and_not_to_a_caller_without_the_roster(): void
    {
        [$event, , $registration, $person, $as] = $this->checkedInClass();
        $this->mark($registration, ['status' => 'incomplete', 'note' => self::NOTE], $as)->assertStatus(200);
        $this->callOperationFromRead('POST', '/api/v1/events/'.$event->public_id.'/submitAttendance', headers: $as)->assertStatus(200);
        $later = $this->aClass(days: 10, courseId: $this->courseOf($event)->public_id);
        $again = $this->registered($later, $person);
        $teacher = $this->people->withSignIn();
        $this->teach($later, [$teacher]);
        [$meeting] = $this->meetings($later);
        $this->travelTo($meeting->starts_at);
        [, $asTeacher] = $this->signedIn(person: $teacher);

        $rows = (array) $this->callOperation('GET', '/api/v1/events/'.$later->public_id.'/registrations', headers: $asTeacher)->assertStatus(200)->json('items');
        $this->assertSame(self::NOTE, $rows[0]['notCompletedBefore']['note'] ?? null);
        $this->assertSame($event->public_id, $rows[0]['notCompletedBefore']['event']['id'] ?? null);
        [, $blind] = $this->signedIn(self::MARKING);
        $this->checkIn($later, $again, $meeting, $blind)->assertStatus(201);
        $row = (array) $this->mark($again, ['status' => 'incomplete', 'note' => 'Again.'], $blind)->assertStatus(200)->json();
        $this->assertIsString($row['notCompletedAt']);
        $this->assertArrayNotHasKey('completionNote', $row);
        $this->assertArrayNotHasKey('notCompletedBefore', $row);
    }

    public function test_a_person_marked_completed_after_did_not_complete_is_granted_what_the_course_gives(): void
    {
        [$event, $certification, $registration, $person, $as] = $this->checkedInClass();
        $this->mark($registration, ['status' => 'incomplete', 'note' => self::NOTE], $as)->assertStatus(200);
        $this->callOperationFromRead('POST', '/api/v1/events/'.$event->public_id.'/submitAttendance', headers: $as)->assertStatus(200);
        [, $managing] = $this->signedIn([...self::MARKING, Permission::EventsEventRosterView, ...self::MANAGING]);

        $this->mark($registration, ['status' => 'completed'], $managing)->assertStatus(200)->assertJsonPath('notCompletedAt', null)->assertJsonPath('completionNote', null);

        $this->assertSame(1, $this->stored(CertificationHolding::class)->where('certification_id', $certification->id)->where('person_id', $person->id)->count(), 'Granted at once.');
    }

    /**
     * A class whose course grants a certification, at the start of its one meeting, with a member
     * registered and checked in by an admin who takes attendance and reads the roster.
     *
     * @return array{0: Event, 1: Certification, 2: Registration, 3: Person, 4: array<string, string>} The class, the certification, the registration, its person and the admin's headers.
     */
    private function checkedInClass(): array
    {
        $event = $this->aClass();
        $certification = $this->certificationOf($this->courseOf($event));
        $person = $this->member(null);
        $registration = $this->registered($event, $person);
        [$meeting] = $this->meetings($event);
        $this->travelTo($meeting->starts_at);
        [, $as] = $this->signedIn([...self::MARKING, Permission::EventsEventRosterView]);
        $this->checkIn($event, $registration, $meeting, $as)->assertStatus(201);

        return [$event, $certification, $registration, $person, $as];
    }

    /**
     * Mark a registration, with the tag of what the caller reads of it.
     *
     * @param  Registration  $registration  The registration.
     * @param  array<string, mixed>  $body  The mark.
     * @param  array<string, string>  $as  The caller's headers.
     * @return TestResponse<Response>
     */
    private function mark(Registration $registration, array $body, array $as): TestResponse
    {
        return $this->callOperationFromRead('PUT', '/api/v1/eventRegistrations/'.$registration->public_id.'/completion', $body, $as);
    }
}
