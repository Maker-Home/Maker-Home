<?php

declare(strict_types=1);

namespace Tests\Feature\InstructorPay;

use App\Http\Requests\InstructorPay\AnswerInstructorEarningQuestionRequest;
use App\Http\Requests\InstructorPay\ListPersonTaughtEventsRequest;
use App\Http\Requests\InstructorPay\QuestionInstructorEarningRequest;
use App\Http\Requests\InstructorPay\ReadPersonInstructorPayRequest;
use App\Models\Events\Event;
use App\Models\InstructorPay\InstructorEarning;
use App\Models\People\Person;
use App\Services\Memberships\MembershipDays;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * The base of the tests of what an instructor sees of their own pay and of their questions on it
 * (docs/design.md INS-7): questioning a line and answering the question, reading what a person is owed and
 * was paid, and the classes they taught, through the API.
 */
abstract class InstructorEarningQuestionsTestCase extends InstructorPaymentsTestCase
{
    /** The form requests the operations bind, forgotten after each call. */
    private const array FORM_REQUESTS = [QuestionInstructorEarningRequest::class, AnswerInstructorEarningQuestionRequest::class, ReadPersonInstructorPayRequest::class, ListPersonTaughtEventsRequest::class];

    /** What the instructor asks in these tests. */
    protected const string NOTE = 'The class ran half an hour over. Should the second hour count?';

    /** What the treasurer answers in these tests. */
    protected const string ANSWER = 'It counts. The line is approved as it stands.';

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
     * Question a line through the operation.
     *
     * @param  InstructorEarning  $line  The line.
     * @param  array<string, string>  $as  The caller's headers.
     * @param  string  $note  What is asked.
     * @return TestResponse<Response>
     */
    protected function ask(InstructorEarning $line, array $as, string $note = self::NOTE): TestResponse
    {
        return $this->callOperationFromRead('PUT', '/api/v1/instructorEarnings/'.$line->public_id.'/question', ['note' => $note], $as);
    }

    /**
     * Answer a line's question through the operation.
     *
     * @param  InstructorEarning  $line  The line.
     * @param  array<string, string>  $as  The caller's headers.
     * @return TestResponse<Response>
     */
    protected function answer(InstructorEarning $line, array $as): TestResponse
    {
        return $this->callOperationFromRead('PUT', '/api/v1/instructorEarnings/'.$line->public_id.'/question/answer', ['note' => self::ANSWER], $as);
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
     * The calendar year a class's attendance was submitted in, where the organization is.
     *
     * @param  Event  $event  The class.
     */
    protected function yearOf(Event $event): int
    {
        $submitted = $this->fresh($event)->attendance_submitted_at;
        $this->assertNotNull($submitted);

        return (int) substr($this->app->make(MembershipDays::class)->dayOf($submitted), 0, 4);
    }
}
