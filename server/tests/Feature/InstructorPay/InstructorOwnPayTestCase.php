<?php

declare(strict_types=1);

namespace Tests\Feature\InstructorPay;

use App\Http\Requests\InstructorPay\ListPersonTaughtSessionsRequest;
use App\Http\Requests\InstructorPay\ReadPersonInstructorPayRequest;
use App\Models\People\Person;
use App\Models\Sessions\Session;
use App\Services\Memberships\MembershipDays;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * The base of the tests of what an instructor sees of their own pay (docs/design.md INS-7): reading what a
 * person is owed and was paid, and the classes they taught, through the API.
 */
abstract class InstructorOwnPayTestCase extends PersonPaymentsTestCase
{
    /** The form requests the operations bind, forgotten after each call. */
    private const array FORM_REQUESTS = [ReadPersonInstructorPayRequest::class, ListPersonTaughtSessionsRequest::class];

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
     * The headers of an instructor signed in, who holds no role.
     *
     * @param  Person  $instructor  The instructor.
     * @return array<string, string>
     */
    protected function asInstructor(Person $instructor): array
    {
        return $this->signedIn(person: $instructor)[1];
    }

    /**
     * The calendar year a session's attendance was submitted in, where the organization is.
     *
     * @param  Session  $session  The class.
     */
    protected function yearOf(Session $session): int
    {
        $submitted = $this->fresh($session)->attendance_submitted_at;
        $this->assertNotNull($submitted);

        return (int) substr($this->app->make(MembershipDays::class)->dayOf($submitted), 0, 4);
    }
}
