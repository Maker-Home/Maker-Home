<?php

declare(strict_types=1);

namespace Tests\Feature\Demand;

use App\Contracts\SignIn\SignInSessionRepository;
use App\Enums\Catalogue\Permission;
use App\Enums\SignIn\SignInFactor;
use App\Http\Requests\Programs\ListProgramsRequest;
use App\Http\Requests\SessionRequests\RequestSessionRequest;
use App\Models\People\Person;
use App\Models\Programs\Program;
use App\Models\Sessions\Session;
use App\Services\Programs\ProgramInstructors;
use Carbon\CarbonImmutable;
use Database\Fixtures\ProgramFixture;
use Database\Fixtures\SessionFixture;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Registrations\WaitlistTestCase;

/**
 * What the tests of the demand for a program share (docs/design.md EVT-20, REP-10, EVT-17, CERT-8): a
 * program for everyone with its seats, its classes published each in an area of its own, a class filled by a member and
 * a member on its waiting list, asking for a program through the operation, an admin who reads the demand
 * for every program, a person on a program's list of instructors with a second factor live, and a program's
 * demand as the API gives it.
 */
abstract class DemandTestCase extends WaitlistTestCase
{
    /** The form requests the operations called here bind, forgotten after each call. */
    private const array FORM_REQUESTS = [RequestSessionRequest::class, ListProgramsRequest::class];

    /**
     * Call an operation, as the base class does, forgetting the form requests the call bound.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $uri  The path, with any query.
     * @param  ?array<string, mixed>  $body  The JSON body; null sends none.
     * @param  array<string, string>  $headers  Headers to send.
     * @return TestResponse<Response>
     */
    #[\Override]
    protected function callOperation(string $method, string $uri, ?array $body = null, array $headers = []): TestResponse
    {
        $response = parent::callOperation($method, $uri, $body, $headers);
        foreach (self::FORM_REQUESTS as $formRequest) {
            $this->app->forgetInstance($formRequest);
        }

        return $response;
    }

    /**
     * A program for everyone, free, with some seats.
     *
     * @param  int  $seats  Its seats.
     */
    protected function demandProgram(int $seats = 1): Program
    {
        return $this->app->make(ProgramFixture::class)->withTwoPrices(0, 0, 0, $seats);
    }

    /**
     * A session of a program, published, starting some hours from now, in an area of its own, that nobody
     * teaches: its instructor is taken off once it is published.
     *
     * @param  Program  $program  The program.
     * @param  int  $hours  How many hours from now it starts.
     */
    protected function classIn(Program $program, int $hours): Session
    {
        $start = CarbonImmutable::now()->addHours($hours)->startOfMinute()->toDateTimeImmutable();

        return $this->sessions->withoutInstructors($this->sessions->event('Class', [$this->category], SessionFixture::area($this->ground->area('Area '.$this->unknownId()->value)), $start, ['programId' => $program->public_id], minutes: 60));
    }

    /**
     * A class of a one-seat program, its seat taken by a member, with as many members on its waiting list
     * as asked, through the operation.
     *
     * @param  Program  $program  The program.
     * @param  int  $hours  How many hours from now it starts.
     * @param  int  $waiting  How many join its waiting list.
     */
    protected function filledClass(Program $program, int $hours, int $waiting): Session
    {
        $session = $this->classIn($program, $hours);
        $this->registrations->registered($session, $this->member());
        $this->work();
        for ($joined = 0; $joined < $waiting; $joined++) {
            [, $as] = $this->signedIn(person: $this->member());
            $this->join($session, ['quantity' => 1], $as)->assertStatus(201);
        }

        return $session;
    }

    /**
     * A person who asks for a program through the operation, signed in as themselves.
     *
     * @param  Program  $program  The program.
     * @param  array<string, mixed>  $more  More of the body: the days and the times.
     */
    protected function asked(Program $program, array $more = []): Person
    {
        [$person, $as] = $this->signedIn();
        $this->callOperationFromRead('POST', '/api/v1/people/'.$person->public_id.'/sessionRequests', ['programId' => $program->public_id, ...$more], [...$as, 'Idempotency-Key' => 'ask-'.$this->unknownId()->value])->assertStatus(201);

        return $person;
    }

    /**
     * An admin who reads every program and the demand for each, and the header that names them.
     *
     * @return array<string, string>
     */
    protected function demandAdmin(): array
    {
        return $this->signedIn([Permission::EventsProgramView, Permission::EventsDemandView])[1];
    }

    /**
     * A person on a program's list of instructors, signed in with a second factor just proven, and the
     * header that names them.
     *
     * @param  Program  $program  The program.
     * @return array{0: Person, 1: array<string, string>}
     */
    protected function teacherOf(Program $program): array
    {
        $person = $this->people->withSignIn();
        $this->assertTrue($this->app->make(ProgramInstructors::class)->add(null, $program, $person));
        $made = $this->callers->signedIn($person);
        $this->app->make(SignInSessionRepository::class)->verifyFactor($made['session'], SignInFactor::AuthenticatorCode);

        return [$person, $made['headers']];
    }

    /**
     * A program's demand as reading it by its id gives it to an admin who reads every one.
     *
     * @param  Program  $program  The program.
     * @param  ?array<string, string>  $as  Who calls; null for such an admin.
     * @return array<string, mixed>
     */
    protected function demandOf(Program $program, ?array $as = null): array
    {
        $demand = $this->callOperation('GET', '/api/v1/programs/'.$program->public_id, headers: $as ?? $this->demandAdmin())->assertStatus(200)->json('demand');
        $this->assertIsArray($demand);

        /** @var array<string, mixed> $demand */
        return $demand;
    }

    /**
     * How many statements some work runs.
     *
     * @param  \Closure(): mixed  $work  The work.
     */
    protected function statementsOf(\Closure $work): int
    {
        $count = 0;
        DB::listen(static function () use (&$count): void {
            $count++;
        });
        $before = $count;
        $work();

        return $count - $before;
    }
}
