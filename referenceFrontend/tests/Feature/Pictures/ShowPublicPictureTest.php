<?php

declare(strict_types=1);

namespace Tests\Feature\Pictures;

use App\Http\Controllers\Pictures\ShowPublicPicture;
use App\Services\SignIn\SessionSignInStore;
use App\Support\SignIn\TokenGrant;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Request as SentRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\TestCase;

/**
 * The public address of an event's, a course's and an item's picture, the API's own path under the frontend's
 * address (docs/design.md SEC-62, EVT-38, SVC-1). It serves nobody in particular: whoever's browser asks, signed
 * in as an admin or not, the API is called with no person's token and the answer starts no session and sets no
 * cookie; an item's picture is kept a year by anyone, an event's or a course's by the browser alone. A draft's
 * picture, which the server gives an admin alone, is not found there and is found through the pictures' one
 * address by the admin's own credentials. The frontend's own transport is used whole, over a faked HTTP client,
 * so the test reads the Authorization header each call really sent.
 */
final class ShowPublicPictureTest extends TestCase
{
    private const string ADMIN_TOKEN = 'theSignedInAdminsOwnToken';

    private const string BYTES = "\x89PNG\r\n\x1a\nsample";

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        Http::fake(static function (SentRequest $sent): PromiseInterface {
            $path = (string) parse_url($sent->url(), PHP_URL_PATH);
            $picture = Http::response(self::BYTES, 200, ['Content-Type' => 'image/png', 'Content-Disposition' => 'attachment; filename="picture.png"']);
            $notFound = Http::response(A::refusal('notFound', 'There is no such picture.'), 404);

            return match (true) {
                $path === '/api/v1/events/'.A::id('fair').'/pictures/'.A::id('fairPic'), $path === '/api/v1/items/'.A::id('shelf').'/pictures/'.A::id('shelfPic') => $picture,
                $path === '/api/v1/events/'.A::id('draft').'/pictures/'.A::id('draftPic') => $sent->hasHeader('Authorization', 'Bearer '.self::ADMIN_TOKEN) ? $picture : $notFound,
                default => $notFound,
            };
        });
    }

    /**
     * Sign an admin in through the browser.
     */
    private function signInAsAdmin(): void
    {
        $this->withSession([SessionSignInStore::GRANT => (new TokenGrant(self::ADMIN_TOKEN, 'renewalValue', time() + 600))->toArray()]);
    }

    /**
     * Hold a picture passed on, kept as it should be, with no cookie.
     *
     * @param  TestResponse<Response>  $response  The answer.
     * @param  string  $kept  How it is kept.
     */
    private function assertPicture(TestResponse $response, string $kept): void
    {
        $response->assertOk();
        $this->assertSame(self::BYTES, $response->getContent());
        $response->assertHeader('Content-Type', 'image/png')->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertEqualsCanonicalizing(explode(', ', $kept), explode(', ', (string) $response->headers->get('Cache-Control')));
        $this->assertSame([], $response->headers->getCookies(), 'The answer starts no session and sets no cookie.');
    }

    public function test_the_public_address_reads_as_nobody_sets_no_cookie_and_keeps_an_items_picture_public_and_an_events_private(): void
    {
        $this->assertPicture($this->get('/events/'.A::id('fair').'/pictures/'.A::id('fairPic')), ShowPublicPicture::KEPT_PRIVATE);
        $this->signInAsAdmin();
        $this->assertPicture($this->get('/events/'.A::id('fair').'/pictures/'.A::id('fairPic')), ShowPublicPicture::KEPT_PRIVATE);
        $this->assertPicture($this->get('/items/'.A::id('shelf').'/pictures/'.A::id('shelfPic')), ShowPublicPicture::KEPT_PUBLIC);

        Http::assertSentCount(3);
        Http::assertNotSent(static fn (SentRequest $sent): bool => $sent->hasHeader('Authorization'));
    }

    public function test_a_drafts_picture_is_not_found_at_the_public_address_and_found_through_the_proxy_by_the_admin(): void
    {
        $this->signInAsAdmin();

        $refused = $this->get('/events/'.A::id('draft').'/pictures/'.A::id('draftPic'))->assertNotFound();
        $this->assertSame('', $refused->getContent());
        $this->assertTrue($refused->headers->hasCacheControlDirective('no-store'));
        $this->get('/photos/events/'.A::id('draft').'/pictures/'.A::id('draftPic'))->assertOk()->assertHeader('Content-Type', 'image/png');

        Http::assertSent(static fn (SentRequest $sent): bool => str_ends_with($sent->url(), '/api/v1/events/'.A::id('draft').'/pictures/'.A::id('draftPic')) && ! $sent->hasHeader('Authorization'));
        Http::assertSent(static fn (SentRequest $sent): bool => str_ends_with($sent->url(), '/api/v1/events/'.A::id('draft').'/pictures/'.A::id('draftPic')) && $sent->hasHeader('Authorization', 'Bearer '.self::ADMIN_TOKEN));
    }
}
