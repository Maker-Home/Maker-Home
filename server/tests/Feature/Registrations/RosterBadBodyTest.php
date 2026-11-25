<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Enums\Catalogue\Permission;
use App\Models\Registrations\EventCheckIn;
use Illuminate\Testing\TestResponse;

/**
 * The roster's older operations tell a caller not given a registration's person nothing by a bad body or
 * a bad query (docs/design.md SEC-10, R129): a caller who takes attendance and reads the roster, and may
 * not see the person's name, is answered for a real registration or check-in exactly as for an id that
 * names nothing, before the body is read.
 */
final class RosterBadBodyTest extends AttendanceTestCase
{
    public function test_a_bad_body_or_query_from_a_caller_not_given_the_person_is_answered_as_for_an_id_that_names_nothing(): void
    {
        $event = $this->aClass();
        $teacher = $this->people->withSignIn();
        $this->teach($event, [$teacher]);
        $registration = $this->registered($event);
        [$meeting] = $this->meetings($event);
        $this->travelTo($meeting->starts_at);
        $this->checkIn($event, $registration, $meeting, $this->signedIn(person: $teacher)[1])->assertStatus(201);
        $checkIn = $this->stored(EventCheckIn::class)->where('event_registration_id', $registration->id)->sole();
        [, $blind] = $this->signedIn([Permission::EventsEventSubmitAttendance, Permission::EventsEventAttendanceEdit, Permission::EventsEventCheckInDelete, Permission::EventsEventCheckInEdit, Permission::EventsEventRosterView, Permission::EventsEventCheckInCreate, Permission::EventsEventRegistrationSearchView, Permission::EventsEventView, Permission::EventsCheckInSignatureRequestCreate]);
        $meetingId = $meeting->public_id;
        $calls = [
            'markRegistrationNoShow' => [$registration->public_id, fn (string $id): TestResponse => $this->callOperation('PUT', '/api/v1/eventRegistrations/'.$id.'/noShows/'.$meetingId, ['nope' => true], $blind)],
            'clearRegistrationNoShow' => [$registration->public_id, fn (string $id): TestResponse => $this->callOperation('DELETE', '/api/v1/eventRegistrations/'.$id.'/noShows/'.$meetingId, ['nope' => true], $blind)],
            'clearRegistrationCompletion' => [$registration->public_id, fn (string $id): TestResponse => $this->callOperationFromRead('DELETE', '/api/v1/eventRegistrations/'.$id.'/completion', ['nope' => true], $blind)],
            'readEventRegistrationPhoto' => [$registration->public_id, fn (string $id): TestResponse => $this->callOperation('GET', '/api/v1/eventRegistrations/'.$id.'/photo?nope=1', headers: $blind)],
            'changeEventCheckIn' => [$checkIn->public_id, fn (string $id): TestResponse => $this->callOperation('PATCH', '/api/v1/eventCheckIns/'.$id, ['late' => 'nope'], $blind)],
            'removeEventCheckIn' => [$checkIn->public_id, fn (string $id): TestResponse => $this->callOperation('DELETE', '/api/v1/eventCheckIns/'.$id, ['nope' => true], $blind)],
        ];

        foreach ($calls as $which => [$real, $call]) {
            $unknown = $this->answered($call($this->unknownId()->value), 403, $which.', an unknown id');
            $refused = $this->answered($call($real), 403, $which.', a real id')->assertJsonPath('error.code', 'permissionMissing');
            $this->assertSame(array_diff_key((array) $unknown->json('error'), ['requestId' => true]), array_diff_key((array) $refused->json('error'), ['requestId' => true]), "{$which} tells nobody that the record exists.");
        }
        $this->travelBack();
    }
}
