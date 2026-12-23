<?php

declare(strict_types=1);

namespace Tests\Feature\Sessions;

use App\Contracts\SignIn\SignInSessionRepository;
use App\Enums\SignIn\SignInFactor;
use App\Models\People\Person;
use App\Models\Programs\Program;
use App\Services\Programs\ProgramInstructors;
use App\Support\Sessions\ProgramDetails;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * The base of the tests of an instructor's scheduling of a class (EVT-11, CERT-11).
 *
 * It gives each test a program, a person put on its list of instructors and signed in with a second factor just proven,
 * and the call that schedules a session of it.
 */
abstract class SessionSchedulingTestCase extends SessionsTestCase
{
    /**
     * A program for everyone, three hours long.
     */
    protected function program(): ProgramDetails
    {
        return $this->ground->twoPriceProgram($this->money(2000), $this->money(3500), $this->money(0));
    }

    /**
     * A person put on a program's list of instructors, as the programs part adds them, signed in with a
     * second factor just proven.
     *
     * @param  ProgramDetails  $program  The program.
     * @return array{0: Person, 1: array<string, string>} The person, and the header that names them.
     */
    protected function instructorOf(ProgramDetails $program): array
    {
        $person = $this->people->withSignIn();
        $this->assertTrue($this->app->make(ProgramInstructors::class)->add(null, $this->programRecord($program), $person));

        return [$person, $this->live($person)];
    }

    /**
     * A person signed in with a second factor just proven.
     *
     * @param  Person  $person  The person.
     * @return array<string, string> The header that names them.
     */
    protected function live(Person $person): array
    {
        $made = $this->callers->signedIn($person);
        $this->app->make(SignInSessionRepository::class)->verifyFactor($made['session'], SignInFactor::AuthenticatorCode);

        return $made['headers'];
    }

    /**
     * The stored record of a program.
     *
     * @param  ProgramDetails  $program  The program.
     */
    protected function programRecord(ProgramDetails $program): Program
    {
        return $this->stored(Program::class)->whereKey($program->key)->firstOrFail();
    }

    /**
     * Schedule a session of a program, with a key of its own.
     *
     * @param  ProgramDetails  $program  The program.
     * @param  array<string, mixed>  $body  The body.
     * @param  array<string, string>  $headers  Who calls.
     * @return TestResponse<Response>
     */
    protected function schedule(ProgramDetails $program, array $body, array $headers): TestResponse
    {
        return $this->callOperationFromRead('POST', '/api/v1/programs/'.$program->id.'/sessions', $body, [...$headers, 'Idempotency-Key' => 'class-'.self::idempotencyKey()]);
    }
}
