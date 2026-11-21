<?php

declare(strict_types=1);

namespace Tests\Feature\InstructorPay;

use App\Http\Requests\InstructorPay\ListInstructorPaymentsRequest;
use App\Http\Requests\InstructorPay\ListPersonInstructorEarningsRequest;
use App\Http\Requests\InstructorPay\RecordInstructorPaymentRequest;
use App\Http\Requests\InstructorPay\VoidInstructorPaymentRequest;
use App\Models\Events\Event;
use App\Models\InstructorPay\InstructorEarning;
use App\Models\People\Person;
use App\Services\Memberships\MembershipDays;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * The base of the tests of the payments to instructors (docs/design.md INS-6): a class paid a flat fee,
 * its attendance submitted and its lines approved by the treasurer; recording a payment, voiding one and
 * reading them through the API.
 */
abstract class InstructorPaymentsTestCase extends EarningsTestCase
{
    /** The form requests the operations bind, forgotten after each call. */
    private const array FORM_REQUESTS = [RecordInstructorPaymentRequest::class, VoidInstructorPaymentRequest::class, ListInstructorPaymentsRequest::class, ListPersonInstructorEarningsRequest::class];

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
     * A class paid a flat fee for the class, taught by one person, its attendance submitted, its line
     * approved by a treasurer where asked; the clock stopped again after.
     *
     * @param  Person  $teacher  Who teaches it.
     * @param  int  $fee  The fee, in minor units.
     * @param  bool  $approved  Whether its line is approved.
     * @return array{0: Event, 1: InstructorEarning} The class and its line.
     */
    protected function taughtLine(Person $teacher, int $fee = 5000, bool $approved = true): array
    {
        $event = $this->aClass();
        $this->teach($event, [$teacher]);
        $this->arrange($event, ['type' => 'flat', 'amount' => $this->amount($fee), 'per' => 'class']);
        $this->submitLast($event, $teacher);
        $this->freezeTime();
        $line = $this->earningsOf($event)[$teacher->id][0];
        if ($approved) {
            $this->approveLine($line);
        }

        return [$event, $line];
    }

    /**
     * Approve a line as a treasurer.
     *
     * @param  InstructorEarning  $line  The line.
     */
    protected function approveLine(InstructorEarning $line): void
    {
        [, $as] = $this->treasurer();
        $this->callOperationFromRead('PUT', '/api/v1/instructorEarnings/'.$line->public_id.'/approval', headers: $as)->assertStatus(200);
    }

    /**
     * Record a payment to an instructor through the operation.
     *
     * @param  Person  $instructor  Whom it was paid to.
     * @param  list<InstructorEarning|string>  $lines  The lines, or the ids sent for them.
     * @param  array<string, string>  $as  The caller's headers.
     * @param  array<string, mixed>  $fields  Fields that stand in for the usual ones, or that are added.
     * @return TestResponse<Response>
     */
    protected function record(Person $instructor, array $lines, array $as, array $fields = []): TestResponse
    {
        $body = [
            'personId' => $instructor->public_id,
            'earningIds' => array_map(static fn (InstructorEarning|string $line): string => $line instanceof InstructorEarning ? $line->public_id : $line, $lines),
            'method' => 'check',
            'reference' => '1042',
            'paidOn' => $this->today(),
            'note' => 'Handed over at the shop.',
            ...$fields,
        ];

        return $this->callOperationFromRead('POST', '/api/v1/instructorPayments', $body, $as);
    }

    /**
     * Void a payment through the operation.
     *
     * @param  string  $paymentId  The payment's id.
     * @param  array<string, string>  $as  The caller's headers.
     * @return TestResponse<Response>
     */
    protected function voidPayment(string $paymentId, array $as): TestResponse
    {
        return $this->callOperationFromRead('POST', '/api/v1/instructorPayments/'.$paymentId.'/void', ['reason' => 'Recorded against the wrong instructor.'], $as);
    }

    /**
     * Today, in the organization's time zone.
     */
    protected function today(): string
    {
        return $this->app->make(MembershipDays::class)->today();
    }

    /**
     * A line as the treasurer reads it in the list of every line.
     *
     * @param  InstructorEarning  $line  The line.
     * @return array<string, mixed>
     */
    protected function readLine(InstructorEarning $line): array
    {
        $event = $this->stored(Event::class)->whereKey($line->event_id)->sole();

        return $this->listedLine($event, $line);
    }
}
