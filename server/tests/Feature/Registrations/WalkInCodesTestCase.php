<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Enums\Sessions\ProgramAudience;
use App\Http\Requests\PagedListRequest;
use App\Http\Requests\Purchases\ReadPurchaseRequest;
use App\Http\Requests\Registrations\ReadWalkInCodeRequest;
use App\Http\Requests\SessionPurchases\StartSessionPurchaseRequest;
use App\Models\People\Person;
use App\Models\Sessions\Session;
use App\Support\Sessions\PricingLevelInput;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\FirstParty\MarkedFrontends;

/**
 * The base of the tests of walk-in codes (EVT-40).
 *
 * It gives each test a class with its instructor, and the press, the list and the read through the API.
 */
abstract class WalkInCodesTestCase extends AttendanceTestCase
{
    /** The form requests the operations bind, forgotten after each call. */
    private const array FORM_REQUESTS = [ReadWalkInCodeRequest::class, PagedListRequest::class, StartSessionPurchaseRequest::class, ReadPurchaseRequest::class];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->app->make(MarkedFrontends::class)->onFile('https://members.example.org');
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
     * A class some days from now and a person who teaches it.
     *
     * @param  int  $days  How many days from now it starts.
     * @return array{0: Session, 1: Person}
     */
    protected function taughtClass(int $days = 3): array
    {
        $session = $this->aClass($days);
        $teacher = $this->people->withSignIn();
        $this->teach($session, [$teacher]);

        return [$session, $teacher];
    }

    /**
     * A session for everyone, with a price, published, and a person who teaches it, so a visitor's purchase of
     * a seat stays open until it is paid.
     *
     * @return array{0: Session, 1: Person}
     */
    protected function taughtPaidSession(): array
    {
        $published = $this->programmedSession('Sample event for anyone '.$this->unknownId()->value, [new PricingLevelInput(null, null, null, $this->money(2500), $this->money(4000), null, null)], 5, ProgramAudience::Everyone, true, [], $this->at(10));
        $teacher = $this->people->withSignIn();
        $this->teach($published, [$teacher]);

        return [$published, $teacher];
    }

    /**
     * Write a record's columns by hand, through its audited model, as nothing in the system writes them yet.
     *
     * @param  class-string<Model>  $model  The record's model.
     * @param  int  $key  Its row key.
     * @param  array<string, mixed>  $values  The columns to write.
     */
    protected function byHand(string $model, int $key, array $values): void
    {
        DB::transaction(static function () use ($model, $key, $values): void {
            $record = $model::query()->whereKey($key)->firstOrFail();
            $record->forceFill($values);
            $record->save();
        });
    }

    /**
     * Press Add a walk-in.
     *
     * @param  Session  $session  The session.
     * @param  array<string, string>  $as  The caller's headers.
     * @param  ?string  $key  The idempotency key; a new one when null.
     * @param  ?array<string, mixed>  $body  A body; none when null.
     * @return TestResponse<Response>
     */
    protected function press(Session $session, array $as, ?string $key = null, ?array $body = null): TestResponse
    {
        return $this->callOperationFromRead('POST', '/api/v1/sessions/'.$session->public_id.'/walkInCodes', $body, [...$as, 'Idempotency-Key' => $key ?? 'walk-in-'.self::idempotencyKey()]);
    }

    /**
     * List a session's codes.
     *
     * @param  Session  $session  The session.
     * @param  array<string, string>  $as  The caller's headers.
     * @return TestResponse<Response>
     */
    protected function listed(Session $session, array $as): TestResponse
    {
        return $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id.'/walkInCodes', headers: $as);
    }

    /**
     * Read a code with a secret, as anyone.
     *
     * @param  string  $id  The code's id.
     * @param  string  $secret  The secret sent.
     * @return TestResponse<Response>
     */
    protected function read(string $id, string $secret): TestResponse
    {
        return $this->callOperation('GET', '/api/v1/walkInCodes/'.$id.'?secret='.urlencode($secret));
    }

    /**
     * Where a code stands, read with its secret.
     *
     * @param  TestResponse<Response>  $made  The answer of the press that made it.
     */
    protected function statusOf(TestResponse $made): string
    {
        return (string) $this->read((string) $made->json('id'), (string) $made->json('secret'))->assertStatus(200)->json('status');
    }
}
