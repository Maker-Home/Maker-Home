<?php

declare(strict_types=1);

namespace Tests\Feature\Rooms;

use App\Http\Requests\Rooms\ChangeRoomRequest;
use App\Http\Requests\Rooms\CreateRoomRequest;
use App\Services\Rooms\Rooms;
use Database\Fixtures\RoomFixture;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Memberships\MembershipsTestCase;

/**
 * The base of the rooms part's tests, on the memberships part's base: a person acting, real callers and
 * the real permission function over real roles. A test makes its own rooms, each named with a random
 * tail, so it reads only what it made.
 */
abstract class RoomsTestCase extends MembershipsTestCase
{
    /** The form requests an operation of the tag binds, forgotten after each call. */
    private const array FORM_REQUESTS = [CreateRoomRequest::class, ChangeRoomRequest::class];

    protected RoomFixture $rooms;

    protected Rooms $book;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->rooms = $this->app->make(RoomFixture::class);
        $this->book = $this->app->make(Rooms::class);
    }

    /**
     * Call an operation, as the base class does, forgetting the tag's form requests after it.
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
     * The ids of every room the list gives, page after page.
     *
     * @param  array<string, string>  $headers  Who asks.
     * @return list<string>
     */
    protected function listedIds(array $headers): array
    {
        $ids = [];
        $cursor = null;
        do {
            $page = $this->callOperation('GET', '/api/v1/rooms?limit=200'.($cursor === null ? '' : '&cursor='.$cursor), headers: $headers)->assertStatus(200);
            $ids = [...$ids, ...array_column((array) $page->json('items'), 'id')];
            $cursor = $page->json('nextCursor');
        } while (is_string($cursor));

        return $ids;
    }
}
