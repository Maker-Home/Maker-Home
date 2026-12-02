<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Enums\Events\EventAudience;
use App\Http\Requests\EventPurchases\StartEventPurchaseRequest;
use App\Http\Requests\PagedListRequest;
use App\Http\Requests\Purchases\ReadPurchaseRequest;
use App\Http\Requests\Registrations\ReadEventWalkInCodeRequest;
use App\Models\Events\Event;
use App\Models\People\Person;
use App\Services\Events\EventBook;
use App\Support\Events\EventInput;
use App\Support\Events\MeetingInput;
use App\Support\Events\PricingLevelInput;
use App\Support\System\SystemSettings;
use Database\Fixtures\EventFixture;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * The base of the tests of event walk-in codes (docs/design.md EVT-40): a class with its instructor, and
 * the press, the list and the read through the API.
 */
abstract class EventWalkInCodesTestCase extends AttendanceTestCase
{
    /** The form requests the operations bind, forgotten after each call. */
    private const array FORM_REQUESTS = [ReadEventWalkInCodeRequest::class, PagedListRequest::class, StartEventPurchaseRequest::class, ReadPurchaseRequest::class];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->settings->set(SystemSettings::FRONTEND_ADDRESS, 'https://members.example.org');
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
     * @return array{0: Event, 1: Person}
     */
    protected function taughtClass(int $days = 3): array
    {
        $event = $this->aClass($days);
        $teacher = $this->people->withSignIn();
        $this->teach($event, [$teacher]);

        return [$event, $teacher];
    }

    /**
     * An event for everyone, with a price, published, and a person who teaches it, so a visitor's purchase of
     * a seat stays open until it is paid.
     *
     * @return array{0: Event, 1: Person}
     */
    protected function taughtPaidEvent(): array
    {
        $start = $this->at(10);
        $book = $this->app->make(EventBook::class);
        $event = $book->create(new EventInput(
            pricingLevels: [new PricingLevelInput(null, null, null, $this->money(2500), $this->money(4000), null, null)],
            sent: ['title', 'categoryIds', 'whoCanCome', 'seats', 'pricingLevels'],
            title: 'Sample event for anyone',
            categoryIds: [$this->category->id],
            audience: EventAudience::Everyone,
            seats: 5,
        ), null, EventFixture::area($this->ground->area()), [new MeetingInput(null, $start, $start->modify('+2 hours'))]);
        $this->assertInstanceOf(Event::class, $event);
        $published = $book->publish($event);
        $this->assertInstanceOf(Event::class, $published);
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
     * @param  Event  $event  The event.
     * @param  array<string, string>  $as  The caller's headers.
     * @param  ?string  $key  The idempotency key; a new one when null.
     * @param  ?array<string, mixed>  $body  A body; none when null.
     * @return TestResponse<Response>
     */
    protected function press(Event $event, array $as, ?string $key = null, ?array $body = null): TestResponse
    {
        return $this->callOperationFromRead('POST', '/api/v1/events/'.$event->public_id.'/walkInCodes', $body, [...$as, 'Idempotency-Key' => $key ?? 'walk-in-'.$this->unknownId()->value]);
    }

    /**
     * List an event's codes.
     *
     * @param  Event  $event  The event.
     * @param  array<string, string>  $as  The caller's headers.
     * @return TestResponse<Response>
     */
    protected function listed(Event $event, array $as): TestResponse
    {
        return $this->callOperation('GET', '/api/v1/events/'.$event->public_id.'/walkInCodes', headers: $as);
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
        return $this->callOperation('GET', '/api/v1/eventWalkInCodes/'.$id.'?secret='.urlencode($secret));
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
