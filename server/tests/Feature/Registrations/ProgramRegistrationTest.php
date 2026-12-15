<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Enums\Catalogue\Permission;
use App\Enums\Sessions\SessionRegistration;

/**
 * How a person comes is the program's (docs/design.md EVT-1, EVT-28): a program is not set to take no
 * registration while a coming published session of it holds a registration that is not canceled, and the
 * refusal names that session's day; once the registration is canceled the change is taken, and the session
 * answers its program's at once.
 */
final class ProgramRegistrationTest extends RegistrationsTestCase
{
    public function test_a_program_is_not_set_to_no_registration_while_a_coming_session_holds_one(): void
    {
        $session = $this->membersClass(price: 0);
        $member = $this->member(null);
        $registration = $this->registrations->registered($session, $member)->registrations[0];
        $program = $this->programOf($session);
        [$admin, $as] = $this->signedIn([Permission::EventsProgramEdit]);

        $refused = $this->callOperationFromRead('PATCH', '/api/v1/programs/'.$program->public_id, ['registration' => 'none'], $as)
            ->assertStatus(422)->assertJsonPath('error.code', 'programHasRegistrations')->assertJsonStructure(['error' => ['fields' => ['registration']]]);
        $this->assertStringContainsString($this->at(10)->format('F j'), (string) $refused->json('error.message'), 'It names the session by its day.');
        $this->assertSame(SessionRegistration::Here, $this->programOf($session)->registration, 'Nothing is changed.');

        $this->registrations->canceled($registration, $admin);
        $this->callOperationFromRead('PATCH', '/api/v1/programs/'.$program->public_id, ['registration' => 'none'], $as)->assertStatus(200)->assertJsonPath('registration', 'none');
        [, $memberAs] = $this->signedIn(person: $member);
        $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id, headers: $memberAs)->assertStatus(200)->assertJsonPath('registration', 'none')->assertJsonPath('seats.status', 'notNeeded');
    }
}
