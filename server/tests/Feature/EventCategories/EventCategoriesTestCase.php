<?php

declare(strict_types=1);

namespace Tests\Feature\EventCategories;

use App\Http\Requests\EventCategories\ChangeEventCategoryRequest;
use App\Http\Requests\EventCategories\CreateEventCategoryRequest;
use Database\Fixtures\EventCategoryFixture;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Memberships\MembershipsTestCase;

/**
 * The base of the categories of event part's tests, on the memberships part's base: a person acting, real
 * callers and the real permission function over real roles. A test makes its own categories, each named
 * with a random tail, so it reads only what it made.
 */
abstract class EventCategoriesTestCase extends MembershipsTestCase
{
    /** The form requests an operation of the tag binds, forgotten after each call. */
    private const array FORM_REQUESTS = [CreateEventCategoryRequest::class, ChangeEventCategoryRequest::class];

    protected EventCategoryFixture $categories;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->categories = $this->app->make(EventCategoryFixture::class);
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
     * Every category the public list gives, page after page.
     *
     * @param  array<string, string>  $headers  Who asks; nobody when empty.
     * @return list<array<string, mixed>>
     */
    protected function listed(array $headers = []): array
    {
        $items = [];
        $cursor = null;
        do {
            $page = $this->callOperation('GET', '/api/v1/eventCategories?limit=200'.($cursor === null ? '' : '&cursor='.$cursor), headers: $headers)->assertStatus(200);
            foreach ((array) $page->json('items') as $item) {
                $this->assertIsArray($item);
                $items[] = $item;
            }
            $cursor = $page->json('nextCursor');
        } while (is_string($cursor));

        return $items;
    }
}
