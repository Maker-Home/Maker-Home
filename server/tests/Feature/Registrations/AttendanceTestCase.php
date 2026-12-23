<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Enums\Certifications\RenewalMethod;
use App\Enums\Sessions\ProgramAudience;
use App\Models\Certifications\Certification;
use App\Models\People\Person;
use App\Models\Programs\Program;
use App\Models\Registrations\Registration;
use App\Models\Sessions\Session;
use App\Services\Certifications\Certifications;
use App\Services\Programs\ProgramInstructors;
use App\Services\Sessions\SessionInstructors;
use App\Support\Certifications\CertificationDetails;
use Database\Fixtures\SessionFixture;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * The base of the tests of taking a session's attendance (EVT-9, EVT-10, CERT-3).
 *
 * It gives each test a free class for members of a program that grants certifications, its instructor, and people
 * registered and confirmed.
 */
abstract class AttendanceTestCase extends RegistrationsTestCase
{
    /**
     * A free class for members, of a new program, starting some days from now, that nobody teaches: its
     * instructor is taken off once it is published.
     *
     * @param  int  $days  How many days from now it starts.
     * @param  ?string  $programId  The id of its program; a new one when null.
     */
    protected function aClass(int $days = 3, ?string $programId = null): Session
    {
        $programId ??= $this->ground->membersProgram($this->money(0), 10)->id;

        return $this->sessions->withoutInstructors($this->sessions->event('Safety class one', [$this->category], SessionFixture::area($this->ground->area()), $this->at($days), ['programId' => $programId, 'audience' => ProgramAudience::Members]));
    }

    /**
     * A certification a program grants, or refreshes.
     *
     * @param  Program  $program  The program.
     * @param  bool  $refresher  Whether the program refreshes it, renewed by its refresher, rather than grants it.
     * @param  ?int  $validityDays  How many days a period lasts; null for none.
     */
    protected function certificationOf(Program $program, bool $refresher = false, ?int $validityDays = null): Certification
    {
        return $this->app->make(Certifications::class)->create(new CertificationDetails(
            'Sample certification '.bin2hex(random_bytes(3)),
            '',
            null,
            $validityDays,
            30,
            30,
            $refresher ? [RenewalMethod::RefresherProgram] : [],
            $refresher ? null : $program,
            $refresher ? $program : null,
        ));
    }

    /**
     * Make people teach a class, each put on its program's list of instructors first.
     *
     * @param  Session  $session  The class.
     * @param  list<Person>  $people  Who teaches it.
     */
    protected function teach(Session $session, array $people): void
    {
        $program = $this->programOf($session);
        if ($program->isClass()) {
            foreach ($people as $person) {
                $this->assertTrue($this->app->make(ProgramInstructors::class)->add(null, $program, $person));
            }
        }
        $this->assertTrue($this->app->make(SessionInstructors::class)->set($session, $people));
    }

    /**
     * A member registered for a class, and confirmed.
     *
     * @param  Session  $session  The class.
     * @param  ?Person  $person  Who; a new member when null.
     */
    protected function registered(Session $session, ?Person $person = null): Registration
    {
        $made = $this->registrations->registered($session, $person ?? $this->member(null));
        $registration = $made->registrations[0];
        $this->assertNotNull($registration->confirmed_at);

        return $registration;
    }

    /**
     * Check a registration in, as a caller.
     *
     * @param  Session  $session  The class.
     * @param  Registration  $registration  The registration.
     * @param  array<string, string>  $as  The caller's headers.
     * @param  array<string, mixed>  $more  More of the body.
     * @return TestResponse<Response>
     */
    protected function checkIn(Session $session, Registration $registration, array $as, array $more = []): TestResponse
    {
        return $this->callOperationFromRead('POST', '/api/v1/sessions/'.$session->public_id.'/checkIns', ['registrationId' => $registration->public_id, ...$more], $as);
    }

    /**
     * Hold an answer to a status, naming what was called when it differs.
     *
     * @param  TestResponse<Response>  $response  The answer.
     * @param  int  $status  The status it should have.
     * @param  string  $what  What was called.
     * @return TestResponse<Response>
     */
    protected function answered(TestResponse $response, int $status, string $what): TestResponse
    {
        $this->assertSame($status, $response->getStatusCode(), $what.': '.$response->getContent());

        return $response;
    }
}
