<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Models\Certifications\Certification;
use App\Models\Certifications\CertificationHolding;
use App\Models\People\Person;
use App\Models\Programs\Program;
use App\Models\Registrations\Registration;
use App\Models\Sessions\Session;
use App\Services\Certifications\CertificationHoldings;
use App\Services\Certifications\Certifications;
use App\Services\Programs\ProgramCertifications;
use App\Services\Programs\Programs;
use App\Services\Registrations\AttendanceSubmissions;
use App\Services\Registrations\CheckIns;
use App\Services\Registrations\Completions;
use App\Support\ActedBy;
use App\Support\Certifications\CertificationDetails;
use App\Support\Refusal;
use App\Support\Sessions\ProgramDetails;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * The base of the tests of a certification on its way (CERT-5).
 *
 * It gives each test programs that grant a certification and programs that require it, classes of them some days from
 * now, a person's own registration and cancel through the API, and a session's attendance taken and submitted.
 */
abstract class OnItsWayTestCase extends WaitlistTestCase
{
    /**
     * A program for everyone, with both prices the same and no materials fee, that requires a certification.
     *
     * @param  int  $price  Its prices, in minor units; 0 for free.
     * @param  ?Certification  $requires  What it requires; null for nothing.
     * @param  ?int  $seats  Its seats, where the program's twelve are changed.
     * @param  ?int  $cancelSecondsBefore  The hours before a class starts until which a cancel gives back everything, which each class of it takes; null for the setting.
     * @param  ?int  $cancellationFeePercent  The cancellation fee after that, in whole percent; null for the setting.
     */
    protected function program(int $price = 0, ?Certification $requires = null, ?int $seats = null, ?int $cancelSecondsBefore = null, ?int $cancellationFeePercent = null): ProgramDetails
    {
        $details = $this->ground->twoPriceProgram($this->money($price), $this->money($price), $this->money(0));
        $program = $this->programRecord($details);
        if ($seats !== null || $cancelSecondsBefore !== null || $cancellationFeePercent !== null) {
            DB::transaction(static function () use ($program, $seats, $cancelSecondsBefore, $cancellationFeePercent): void {
                $program->seats = $seats ?? $program->seats;
                $program->cancel_seconds_before = $cancelSecondsBefore;
                $program->cancellation_fee_percent = $cancellationFeePercent;
                $program->save();
            });
        }
        if ($requires !== null) {
            $this->app->make(ProgramCertifications::class)->setRequired($program, [$requires]);
        }

        return $details;
    }

    /**
     * A certification a program grants.
     *
     * @param  ProgramDetails  $program  The program.
     * @param  ?int  $validityDays  How many days a grant of it is current; null for always.
     */
    protected function grants(ProgramDetails $program, ?int $validityDays = null): Certification
    {
        return $this->app->make(Certifications::class)->create(new CertificationDetails('Sample safety '.bin2hex(random_bytes(3)), '', null, $validityDays, $validityDays === null ? 30 : 1, 30, [], $this->programRecord($program), null));
    }

    /**
     * Revoke a person's holding of a certification.
     *
     * @param  Person  $person  Who.
     * @param  Certification  $certification  What.
     */
    protected function revoke(Person $person, Certification $certification): void
    {
        $holding = $this->stored(CertificationHolding::class)->where('person_id', $person->id)->where('certification_id', $certification->id)->whereNull('revoked_at')->sole();
        $this->assertInstanceOf(CertificationHolding::class, $holding);
        $this->app->make(CertificationHoldings::class)->revoke($holding, ActedBy::system(), 'Sample reason.');
    }

    /**
     * A published session of a program, two hours long, starting some days from now.
     *
     * @param  ProgramDetails  $program  The program.
     * @param  int  $days  How many days from now it starts.
     * @param  int  $hour  The hour it starts, in UTC.
     */
    protected function classOf(ProgramDetails $program, int $days, int $hour = 16): Session
    {
        return $this->sessions->twoPriceClass($this->ground->area(), $this->category, $program, $this->at($days, $hour));
    }

    /**
     * Register a person for a session as they do it themselves, through the API.
     *
     * @param  Person  $person  Who.
     * @param  Session  $session  The session.
     * @param  array<string, string>  $as  Their headers.
     * @param  array<string, mixed>  $more  More of the body.
     * @return TestResponse<Response>
     */
    protected function register(Person $person, Session $session, array $as, array $more = []): TestResponse
    {
        return $this->callOperationFromRead('POST', '/api/v1/people/'.$person->public_id.'/registrations', ['sessionId' => $session->public_id, ...$this->shownTotal($session, $person, $more['attendeeIds'] ?? [], $more['code'] ?? null), ...$more], [...$as, 'Idempotency-Key' => 'register-'.self::idempotencyKey()]);
    }

    /**
     * Cancel a registration through the API.
     *
     * @param  Registration  $registration  The registration.
     * @param  array<string, string>  $as  The caller's headers.
     * @param  array<string, mixed>  $body  The body.
     * @return TestResponse<Response>
     */
    protected function cancel(Registration $registration, array $as, array $body = []): TestResponse
    {
        return $this->callOperationFromRead('POST', '/api/v1/registrations/'.$registration->public_id.'/cancel', $body, [...$as, 'Idempotency-Key' => 'cancel-'.self::idempotencyKey()]);
    }

    /**
     * A person's one registration for a session, as it is stored.
     *
     * @param  Session  $session  The session.
     * @param  Person  $person  The person.
     */
    protected function registrationOf(Session $session, Person $person): Registration
    {
        $registration = $this->stored(Registration::class)->where('session_id', $session->id)->where('person_id', $person->id)->sole();
        $this->assertInstanceOf(Registration::class, $registration);

        return $registration;
    }

    /**
     * Take a session's attendance once it has started: each registration given checked in and
     * marked completed, earning what its program grants; then submit it.
     *
     * @param  Session  $session  The class.
     * @param  list<Registration>  $completed  Who completed it.
     */
    protected function submit(Session $session, array $completed = []): void
    {
        $this->travelTo(CarbonImmutable::instance($session->starts_at)->addMinutes(30));
        $admin = $this->people->withSignIn();
        foreach ($completed as $registration) {
            $this->assertNotInstanceOf(Refusal::class, $this->app->make(CheckIns::class)->checkIn($session, $registration, false, true, ActedBy::system()));
            $this->assertNotInstanceOf(Refusal::class, $this->app->make(Completions::class)->set($registration, null, ActedBy::person($admin), true));
        }
        $this->assertInstanceOf(Session::class, $this->app->make(AttendanceSubmissions::class)->submit($session, ActedBy::person($admin)));
    }

    /**
     * The record of a program.
     *
     * @param  ProgramDetails  $details  The program.
     */
    private function programRecord(ProgramDetails $details): Program
    {
        $program = $this->app->make(Programs::class)->record($details->id);
        $this->assertInstanceOf(Program::class, $program);

        return $program;
    }
}
