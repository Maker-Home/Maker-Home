<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Enums\Catalogue\Permission;
use App\Models\Registrations\CheckIn;
use Illuminate\Testing\TestResponse;

/**
 * The roster's older operations and a bad body or query (docs/design.md SEC-10, R129): a write on a
 * registration or a check-in is judged by its own permission, so a caller who holds it is told of a bad
 * body, and of an id that names nothing as not found; so is the read of a registration's photo, whose
 * refusal of a photo the caller may not see is its own operation's (RosterPhotoTest).
 */
final class RosterBadBodyTest extends AttendanceTestCase
{
    public function test_a_bad_body_or_query_is_refused_as_bad_to_a_caller_who_reads_the_registration_and_an_unknown_id_is_not_found(): void
    {
        $session = $this->aClass();
        $teacher = $this->people->withSignIn();
        $this->teach($session, [$teacher]);
        $registration = $this->registered($session);
        $this->travelTo($session->starts_at);
        $this->checkIn($session, $registration, $this->signedIn(person: $teacher)[1])->assertStatus(201);
        $checkIn = $this->stored(CheckIn::class)->where('registration_id', $registration->id)->sole();
        [, $blind] = $this->signedIn([Permission::EventsSessionSubmitAttendance, Permission::EventsAttendanceEdit, Permission::EventsCheckInDelete, Permission::EventsCheckInEdit, Permission::EventsRosterView, Permission::EventsCheckInCreate, Permission::EventsRegistrationSearchView, Permission::EventsSessionView, Permission::EventsCheckInSignatureRequestCreate]);
        $calls = [
            'markRegistrationNoShow' => [$registration->public_id, fn (string $id): TestResponse => $this->callOperation('PUT', '/api/v1/registrations/'.$id.'/noShow', ['nope' => true], $blind)],
            'clearRegistrationNoShow' => [$registration->public_id, fn (string $id): TestResponse => $this->callOperation('DELETE', '/api/v1/registrations/'.$id.'/noShow', ['nope' => true], $blind)],
            'clearRegistrationCompletion' => [$registration->public_id, fn (string $id): TestResponse => $this->callOperationFromRead('DELETE', '/api/v1/registrations/'.$id.'/completion', ['nope' => true], $blind)],
            'changeCheckIn' => [$checkIn->public_id, fn (string $id): TestResponse => $this->callOperation('PATCH', '/api/v1/checkIns/'.$id, ['late' => 'nope'], $blind)],
            'removeCheckIn' => [$checkIn->public_id, fn (string $id): TestResponse => $this->callOperation('DELETE', '/api/v1/checkIns/'.$id, ['nope' => true], $blind)],
        ];

        foreach ($calls as $which => [$real, $call]) {
            $this->answered($call($this->unknownId()->value), 404, $which.', an unknown id')->assertJsonPath('error.code', 'notFound');
            $this->answered($call($real), 400, $which.', a real id')->assertJsonPath('error.code', 'invalidArgument');
        }
        $photo = fn (string $id): TestResponse => $this->callOperation('GET', '/api/v1/registrations/'.$id.'/photo?nope=1', headers: $blind);
        $this->answered($photo($this->unknownId()->value), 404, 'readRegistrationPhoto, an unknown id')->assertJsonPath('error.code', 'notFound');
        $this->answered($photo($registration->public_id), 400, 'readRegistrationPhoto, a real id: the registration is read by its own permission, so a bad query is told')->assertJsonPath('error.code', 'invalidArgument');
        $this->travelBack();
    }
}
