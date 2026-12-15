<?php

declare(strict_types=1);

namespace Tests\Feature\Reimbursements;

use App\Enums\Catalogue\Permission;
use App\Http\Requests\Reimbursements\ApproveReimbursementRequestRequest;
use App\Http\Requests\Reimbursements\CreateReimbursementRequestRequest;
use App\Http\Requests\Reimbursements\DeclineReimbursementRequestRequest;
use App\Http\Requests\Reimbursements\ListPersonReimbursementRequestsRequest;
use App\Http\Requests\Reimbursements\ListReimbursementRequestsRequest;
use App\Http\Requests\Reimbursements\VoidReimbursementRequestRequest;
use App\Models\People\Person;
use App\Models\Reimbursements\ReimbursementRequest;
use App\Models\Sessions\Session;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\InstructorPay\PersonPaymentsTestCase;
use Tests\Support\Files\LocalStorageInTest;

/**
 * The base of the tests of reimbursement requests (docs/design.md PAY-74 to PAY-79): a person asking, on a class
 * they teach or from Billing with no class, with the receipt as a picture, kept in a store of files of the test's
 * own, a treasurer who also answers requests, and approving, declining, withdrawing and voiding one through the
 * API.
 */
abstract class ReimbursementRequestsTestCase extends PersonPaymentsTestCase
{
    use LocalStorageInTest;

    /** The form requests the operations bind, forgotten after each call. */
    private const array FORM_REQUESTS = [CreateReimbursementRequestRequest::class, ApproveReimbursementRequestRequest::class, DeclineReimbursementRequestRequest::class, VoidReimbursementRequestRequest::class, ListReimbursementRequestsRequest::class, ListPersonReimbursementRequestsRequest::class];

    /**
     * Keep files in a store of the test's own, as a receipt needs one.
     */
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        // The fake payment plugin a seat is paid with is read beside the store of files.
        $this->useLocalStorageRoot([$this->folders->root]);
        $this->placeLocalStorage();
    }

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
     * A treasurer who also answers reimbursement requests.
     *
     * @param  ?Person  $person  Who; a new person when null.
     * @return array{0: Person, 1: array<string, string>}
     */
    #[\Override]
    protected function treasurer(?Person $person = null): array
    {
        return $this->signedIn([Permission::MoneyPersonEarningView, Permission::MoneyPersonPaymentView, Permission::MoneyPersonEarningApprove, Permission::MoneyPersonEarningCorrect, Permission::MoneyPersonPaymentCreate, Permission::MoneyPersonPaymentVoid, Permission::MoneyPayArrangementDelete, Permission::MoneyPayArrangementEdit, Permission::MoneyReimbursementRequestView, Permission::MoneyReimbursementRequestApprove, Permission::EventsProgramView, Permission::EventsSessionView, Permission::EventsSessionPublisherView, Permission::MembersPersonView, Permission::MembersPersonPhotoView], person: $person);
    }

    /**
     * A class taught by one person, paid a flat fee, not submitted.
     *
     * @return array{0: Session, 1: Person} The class and its instructor.
     */
    protected function teachingClass(): array
    {
        $session = $this->aClass();
        $teacher = $this->people->withSignIn();
        $this->teach($session, [$teacher]);
        $this->arrange($session, ['type' => 'flat', 'amount' => $this->amount(5000)]);

        return [$session, $teacher];
    }

    /**
     * Ask for a reimbursement for oneself, naming a class where one is given, paid out unless the fields say
     * otherwise, with a new key unless one is given.
     *
     * @param  ?Session  $session  The class; null for an ask from Billing that names none.
     * @param  Person  $person  Who asks.
     * @param  array<string, mixed>  $fields  Fields that stand in for the usual ones.
     * @param  ?string  $key  The idempotency key; a new one when null, none when empty.
     * @param  ?array<string, string>  $as  The caller's headers; the person's own when null.
     * @return TestResponse<Response>
     */
    protected function ask(?Session $session, Person $person, array $fields = [], ?string $key = null, ?array $as = null): TestResponse
    {
        $as ??= $this->signedIn(person: $person)[1];
        $key ??= $this->unknownId()->value;
        $body = [
            'amount' => $this->amount(4250),
            'description' => 'Plywood and glue for the students',
            'method' => 'paidOut',
            ...($session === null ? [] : ['sessionId' => $session->public_id]),
            'receiptsBase64' => [base64_encode(self::png())],
            ...$fields,
        ];

        return $this->callOperation('POST', '/api/v1/people/'.$person->public_id.'/reimbursementRequests', $body, $key === '' ? $as : [...$as, 'Idempotency-Key' => $key]);
    }

    /**
     * Ask, and answer the request made.
     *
     * @param  ?Session  $session  The class; null for none.
     * @param  Person  $person  Who asks.
     * @param  int  $amount  What is asked, in minor units.
     * @param  string  $method  The way asked for.
     */
    protected function asked(?Session $session, Person $person, int $amount = 4250, string $method = 'paidOut'): ReimbursementRequest
    {
        $id = (string) $this->ask($session, $person, ['amount' => $this->amount($amount), 'method' => $method])->assertStatus(201)->json('id');

        return $this->request($id);
    }

    /**
     * A request as it is stored now.
     *
     * @param  string  $id  Its id.
     */
    protected function request(string $id): ReimbursementRequest
    {
        return $this->stored(ReimbursementRequest::class)->where('public_id', $id)->sole();
    }

    /**
     * Approve a request through the operation.
     *
     * @param  ReimbursementRequest  $request  The request.
     * @param  array<string, mixed>  $body  The amount and the reason, where given.
     * @param  array<string, string>  $as  The caller's headers.
     * @return TestResponse<Response>
     */
    protected function approve(ReimbursementRequest $request, array $body, array $as): TestResponse
    {
        return $this->callOperationFromRead('POST', '/api/v1/reimbursementRequests/'.$request->public_id.'/approve', $body, $as);
    }

    /**
     * Decline a request through the operation.
     *
     * @param  ReimbursementRequest  $request  The request.
     * @param  array<string, string>  $as  The caller's headers.
     * @return TestResponse<Response>
     */
    protected function decline(ReimbursementRequest $request, array $as): TestResponse
    {
        return $this->callOperationFromRead('POST', '/api/v1/reimbursementRequests/'.$request->public_id.'/decline', ['reason' => 'The receipt is for a personal purchase.'], $as);
    }

    /**
     * Void a request through the operation, with a new key.
     *
     * @param  ReimbursementRequest  $request  The request.
     * @param  array<string, string>  $as  The caller's headers.
     * @return TestResponse<Response>
     */
    protected function voidRequest(ReimbursementRequest $request, array $as): TestResponse
    {
        return $this->callOperationFromRead('POST', '/api/v1/reimbursementRequests/'.$request->public_id.'/void', ['reason' => 'Approved twice by mistake.'], [...$as, 'Idempotency-Key' => $this->unknownId()->value]);
    }

    /**
     * Withdraw a request through the operation, as the person who asked.
     *
     * @param  ReimbursementRequest  $request  The request.
     * @param  Person  $person  Who withdraws it.
     * @return TestResponse<Response>
     */
    protected function withdraw(ReimbursementRequest $request, Person $person): TestResponse
    {
        [, $as] = $this->signedIn(person: $person);

        return $this->callOperationFromRead('DELETE', '/api/v1/reimbursementRequests/'.$request->public_id, headers: $as);
    }

    /**
     * A small whole PNG picture.
     */
    protected static function png(): string
    {
        $chunk = static fn (string $type, string $data): string => pack('N', strlen($data)).$type.$data.pack('N', crc32($type.$data));

        return "\x89PNG\r\n\x1A\n".$chunk('IHDR', pack('NNCCCCC', 2, 2, 8, 2, 0, 0, 0)).$chunk('IDAT', (string) gzcompress(str_repeat("\0\xFF\x80\x00\xFF\x80\x00", 2))).$chunk('IEND', '');
    }
}
