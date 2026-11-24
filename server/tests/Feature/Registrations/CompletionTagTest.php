<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Enums\Catalogue\Permission;
use App\Models\Certifications\Certification;
use App\Models\Certifications\CertificationGrant;
use App\Models\Certifications\CertificationHolding;
use App\Models\Events\Event;
use App\Models\People\Person;
use App\Models\Registrations\Registration;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * A mark of completion, and its clearing, take the tag of the person's row of the roster, the record the
 * mark is made from (docs/design.md API-26, EVT-10, CERT-3): an instructor of the class, who is not given the
 * registration's read, is asked it as an admin who takes attendance is. Each is refused without it and from a
 * tag another's change moved past, with nothing written, and taken from the row's, answering the row with its
 * new tag, which a second save takes with no read between. What the mark earns is earned, and granted, once.
 */
final class CompletionTagTest extends AttendanceTestCase
{
    /** What an admin who takes the attendance holds. */
    private const array TAKING = [Permission::EventsEventSubmitAttendance, Permission::EventsEventAttendanceEdit, Permission::EventsEventCheckInDelete, Permission::EventsEventCheckInEdit, Permission::EventsEventRosterView, Permission::EventsEventPurchaseView, Permission::EventsEventRegistrationView, Permission::EventsEventWaitlistEntryView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::EventsEventCheckInCreate, Permission::EventsEventRegistrationSearchView, Permission::EventsEventView, Permission::EventsCheckInSignatureRequestCreate];

    public function test_an_instructor_marks_and_clears_from_the_rosters_row_and_what_it_earns_is_earned_once(): void
    {
        $this->freezeTime();
        $event = $this->aClass();
        $certification = $this->certificationOf($this->courseOf($event));
        $teacher = $this->people->withSignIn();
        $this->teach($event, [$teacher]);
        [$registration] = $this->checkedIn($event, 1);
        [, $asTeacher] = $this->signedIn(person: $teacher);

        $this->markedAndClearedFromTheRow($event, $registration, $certification, $asTeacher, 'An instructor');
    }

    public function test_an_admin_marks_and_clears_from_the_rosters_row_and_after_submission_grants_once(): void
    {
        $this->freezeTime();
        $event = $this->aClass();
        $certification = $this->certificationOf($this->courseOf($event));
        [$before, $after] = $this->checkedIn($event, 2);
        [, $as] = $this->signedIn([...self::TAKING, Permission::EventsEventCancel, Permission::EventsEventCreate, Permission::EventsEventEdit, Permission::EventsEventPublish, Permission::EventsEventRepeat, Permission::EventsEventAreaView, Permission::EventsEventChangeRequestListView, Permission::EventsEventPublisherEdit]);

        $this->markedAndClearedFromTheRow($event, $before, $certification, $as, 'An admin');

        $this->callOperationFromRead('POST', '/api/v1/events/'.$event->public_id.'/submitAttendance', headers: $as)->assertStatus(200);
        $person = $this->stored(Person::class)->whereKey($after->person_id)->firstOrFail();
        $stale = $this->rowTag($event, $after, $as);
        $this->rename($after);
        $this->answered($this->mark($after, 'PUT', [...$as, 'If-Match' => $stale]), 412, 'From a stale tag')->assertJsonPath('error.code', 'changedSinceRead');
        $this->assertSame(0, $this->grantsOf($certification, $person), 'A refused mark grants nothing.');

        $marked = $this->answered($this->mark($after, 'PUT', [...$as, 'If-Match' => $this->rowTag($event, $after, $as)]), 200, 'From the row\'s tag');
        $this->assertSame(1, $this->grantsOf($certification, $person), 'A mark after submission grants it.');
        $this->answered($this->mark($after, 'PUT', [...$as, 'If-Match' => (string) $marked->json('etag')]), 200, 'Again from the answered tag');
        $this->assertSame(1, $this->grantsOf($certification, $person), 'It is granted once.');
    }

    /**
     * Mark a registration completed and clear it as a caller who reads the roster: refused without a tag and
     * from a stale one with nothing written, taken from the row's tag with what is earned written once,
     * answering the row as the roster now gives it, whose tag the next save takes with no read between.
     *
     * @param  Event  $event  The class, at its meeting.
     * @param  Registration  $registration  A registration checked in.
     * @param  Certification  $certification  The certification its course grants.
     * @param  array<string, string>  $as  The caller's headers.
     * @param  string  $who  Who the caller is, for the messages.
     */
    private function markedAndClearedFromTheRow(Event $event, Registration $registration, Certification $certification, array $as, string $who): void
    {
        $this->answered($this->mark($registration, 'PUT', $as), 428, "{$who} without a tag")->assertJsonPath('error.code', 'ifMatchNeeded');
        $this->assertSame([null, 0], $this->earned($registration, $certification), "{$who}: nothing is written without a tag.");
        $stale = $this->rowTag($event, $registration, $as);
        $this->rename($registration);
        $this->answered($this->mark($registration, 'PUT', [...$as, 'If-Match' => $stale]), 412, "{$who} from a stale tag")->assertJsonPath('error.code', 'changedSinceRead');
        $this->assertSame([null, 0], $this->earned($registration, $certification), "{$who}: nothing is written from a stale tag.");

        $marked = $this->answered($this->mark($registration, 'PUT', [...$as, 'If-Match' => $this->rowTag($event, $registration, $as)]), 200, "{$who} from the row's tag");
        $this->assertSame($this->rowTag($event, $registration, $as), $marked->json('etag'), "{$who} is answered the row with the tag the roster now gives.");
        $again = $this->answered($this->mark($registration, 'PUT', [...$as, 'If-Match' => (string) $marked->json('etag')]), 200, "{$who} again from the answered tag");
        $this->assertSame(1, $this->earned($registration, $certification)[1], "{$who}: it is earned once.");

        $this->answered($this->mark($registration, 'DELETE', [...$as, 'If-Match' => (string) $again->json('etag')]), 200, "{$who} clears from the answered tag");
        $this->assertSame([null, 0], $this->earned($registration, $certification), "{$who}: the clearing takes back what was earned.");
    }

    /**
     * Registrations for a class, each checked in at its one meeting by an admin who takes attendance, the
     * clock at the meeting's start.
     *
     * @param  Event  $event  The class.
     * @param  int  $count  How many.
     * @return list<Registration>
     */
    private function checkedIn(Event $event, int $count): array
    {
        $registrations = array_map(fn (int $one): Registration => $this->registered($event), range(1, $count));
        [$meeting] = $this->meetings($event);
        $this->travelTo($meeting->starts_at);
        [, $as] = $this->signedIn(self::TAKING);
        foreach ($registrations as $registration) {
            $this->checkIn($event, $registration, $meeting, $as)->assertStatus(201);
        }

        return $registrations;
    }

    /**
     * The tag of a registration's row of the roster, as the caller is given it.
     *
     * @param  Event  $event  The class.
     * @param  Registration  $registration  The registration.
     * @param  array<string, string>  $as  The caller's headers.
     */
    private function rowTag(Event $event, Registration $registration, array $as): string
    {
        $rows = (array) $this->callOperation('GET', '/api/v1/events/'.$event->public_id.'/registrations?limit=200', headers: $as)->assertStatus(200)->json('items');
        $row = array_values(array_filter($rows, static fn (mixed $row): bool => is_array($row) && ($row['id'] ?? null) === $registration->public_id));
        $this->assertCount(1, $row, 'The roster gives the caller the row.');

        return (string) $row[0]['etag'];
    }

    /**
     * Mark a registration completed, with every certification its course grants, or clear it.
     *
     * @param  Registration  $registration  The registration.
     * @param  string  $method  PUT to mark it, DELETE to clear it.
     * @param  array<string, string>  $headers  The caller's headers, with any tag.
     * @return TestResponse<Response>
     */
    private function mark(Registration $registration, string $method, array $headers): TestResponse
    {
        return $this->callOperation($method, '/api/v1/eventRegistrations/'.$registration->public_id.'/completion', $method === 'PUT' ? [] : null, $headers);
    }

    /**
     * When a registration was marked completed, and how many times it earned a certification.
     *
     * @param  Registration  $registration  The registration.
     * @param  Certification  $certification  The certification.
     * @return array{0: ?string, 1: int}
     */
    private function earned(Registration $registration, Certification $certification): array
    {
        $completed = DB::table('event_registrations')->where('id', $registration->id)->value('completed_at');

        return [is_string($completed) ? $completed : null, DB::table('event_registration_certifications')->where('event_registration_id', $registration->id)->where('certification_id', $certification->id)->count()];
    }

    /**
     * How many grants a person holds of a certification.
     *
     * @param  Certification  $certification  The certification.
     * @param  Person  $person  The person.
     */
    private function grantsOf(Certification $certification, Person $person): int
    {
        $holdings = $this->stored(CertificationHolding::class)->where('certification_id', $certification->id)->where('person_id', $person->id)->pluck('id')->all();

        return $this->stored(CertificationGrant::class)->whereIn('certification_holding_id', $holdings)->count();
    }

    /**
     * Rename the person registered, as another admin would, so their row of the roster moves its tag.
     *
     * @param  Registration  $registration  The registration.
     */
    private function rename(Registration $registration): void
    {
        DB::transaction(function () use ($registration): void {
            $person = $this->stored(Person::class)->whereKey($registration->person_id)->firstOrFail();
            $person->display_name = 'Renamed '.bin2hex(random_bytes(3));
            $person->save();
        });
    }
}
