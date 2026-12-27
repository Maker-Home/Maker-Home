<?php

declare(strict_types=1);

namespace Tests\Feature\InstructorPay;

use App\Http\Requests\InstructorPay\ListAllPersonPaymentsRequest;
use App\Http\Requests\InstructorPay\ListPersonPersonEarningsRequest;
use App\Http\Requests\InstructorPay\RecordPersonPaymentRequest;
use App\Http\Requests\InstructorPay\VoidPersonPaymentRequest;
use App\Models\InstructorPay\PersonEarning;
use App\Models\People\Person;
use App\Models\Sessions\Session;
use App\Services\Memberships\MembershipDays;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * The base of the tests of the person payments: a class paid a flat fee, its attendance submitted and its lines
 * approved by the treasurer, and recording a payment, voiding one and reading them through the API (INS-6).
 */
abstract class PersonPaymentsTestCase extends EarningsTestCase
{
    /** The form requests the operations bind, forgotten after each call. */
    private const array FORM_REQUESTS = [RecordPersonPaymentRequest::class, VoidPersonPaymentRequest::class, ListAllPersonPaymentsRequest::class, ListPersonPersonEarningsRequest::class];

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
     * @return array{0: Session, 1: PersonEarning} The class and its line.
     */
    protected function taughtLine(Person $teacher, int $fee = 5000, bool $approved = true): array
    {
        $session = $this->aClass();
        $this->teach($session, [$teacher]);
        $this->arrange($session, ['type' => 'flat', 'amount' => $this->amount($fee)]);
        $this->submitLast($session, $teacher);
        $this->freezeTime();
        $line = $this->earningsOf($session)[$teacher->id][0];
        if ($approved) {
            $this->approveLine($line);
        }

        return [$session, $line];
    }

    /**
     * Approve a line as a treasurer.
     *
     * @param  PersonEarning  $line  The line.
     */
    protected function approveLine(PersonEarning $line): void
    {
        [, $as] = $this->treasurer();
        $this->callOperationFromRead('POST', '/api/v1/personEarnings/'.$line->public_id.'/approve', headers: $as)->assertStatus(200);
    }

    /**
     * The states of the lines a person payment covers, as the treasurer reads them in its list of lines, the oldest
     * first; the payment itself carries none.
     *
     * @param  string  $paymentId  The payment's id.
     * @return list<string>
     */
    protected function earningStates(string $paymentId): array
    {
        [, $as] = $this->treasurer();

        return array_column((array) $this->callOperation('GET', '/api/v1/personPayments/'.$paymentId.'/earnings', headers: $as)->assertStatus(200)->json('items'), 'state');
    }

    /**
     * Record a person payment through the operation.
     *
     * @param  Person  $instructor  Whom it was paid to.
     * @param  list<PersonEarning|string>  $lines  The lines, or the ids sent for them.
     * @param  array<string, string>  $as  The caller's headers.
     * @param  array<string, mixed>  $fields  Fields that stand in for the usual ones, or that are added.
     * @return TestResponse<Response>
     */
    protected function record(Person $instructor, array $lines, array $as, array $fields = []): TestResponse
    {
        $body = [
            'personId' => $instructor->public_id,
            'earningIds' => array_map(static fn (PersonEarning|string $line): string => $line instanceof PersonEarning ? $line->public_id : $line, $lines),
            'method' => 'check',
            'reference' => '1042',
            'paidOn' => $this->today(),
            'note' => 'Handed over at the shop.',
            ...$fields,
        ];

        return $this->callOperationFromRead('POST', '/api/v1/personPayments', $body, $as);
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
        return $this->callOperationFromRead('POST', '/api/v1/personPayments/'.$paymentId.'/void', ['reason' => 'Recorded against the wrong instructor.'], $as);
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
     * @param  PersonEarning  $line  The line.
     * @return array<string, mixed>
     */
    protected function readLine(PersonEarning $line): array
    {
        $session = $this->stored(Session::class)->whereKey($line->session_id)->sole();

        return $this->listedLine($session, $line);
    }
}
