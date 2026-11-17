<?php

declare(strict_types=1);

namespace Tests\Feature\Public;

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
 * The public address of an item's picture (docs/design.md SVC-1, POR-20, SEC-62) serves nobody in
 * particular: a member signed in through the browser is answered exactly as a visitor, with the picture
 * kept for a year, no cookie and no session, and the API is called with no token. A picture a visitor may
 * not read is not found for both. The frontend's own transport is used whole, over a faked HTTP client, so
 * the test reads the Authorization header each call really sent.
 */
final class StorePictureTest extends TestCase
{
    private const string MEMBER_TOKEN = 'theSignedInMembersOwnToken';

    private const string BYTES = "\x89PNG\r\n\x1a\nsample";

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        Http::fake(static function (SentRequest $sent): PromiseInterface {
            $path = (string) parse_url($sent->url(), PHP_URL_PATH);

            return str_ends_with($path, '/pictures/'.A::id('shelfPic'))
                ? Http::response(self::BYTES, 200, ['Content-Type' => 'image/png', 'Content-Disposition' => 'attachment; filename="picture.png"'])
                : Http::response(A::refusal('notFound', 'There is no such item.'), 404);
        });
    }

    /**
     * Ask for a picture at its public address.
     *
     * @param  string  $picture  The picture's id's word.
     * @return TestResponse<Response>
     */
    private function picture(string $picture): TestResponse
    {
        return $this->get('/store/pictures/'.A::id('shelf').'/'.A::id($picture));
    }

    public function test_a_signed_in_members_request_is_answered_as_a_visitors_kept_for_a_year_and_the_api_is_called_with_no_token(): void
    {
        $visitor = $this->picture('shelfPic')->assertOk();
        $this->withSession([SessionSignInStore::GRANT => (new TokenGrant(self::MEMBER_TOKEN, 'renewalValue', time() + 600))->toArray()]);
        $member = $this->picture('shelfPic')->assertOk();

        foreach ([$visitor, $member] as $answer) {
            $this->assertSame(self::BYTES, $answer->getContent());
            $answer->assertHeader('Content-Type', 'image/png')->assertHeader('Cache-Control', 'immutable, max-age=31536000, public');
            $this->assertSame([], $answer->headers->getCookies(), 'The answer starts no session and sets no cookie.');
        }
        $this->assertSame($visitor->headers->all('cache-control'), $member->headers->all('cache-control'));
        Http::assertSentCount(2);
        Http::assertSent(static fn (SentRequest $sent): bool => str_ends_with($sent->url(), '/api/v1/items/'.A::id('shelf').'/pictures/'.A::id('shelfPic')));
        Http::assertNotSent(static fn (SentRequest $sent): bool => $sent->hasHeader('Authorization'));
    }

    public function test_a_picture_a_visitor_may_not_read_is_not_found_for_a_member_too_and_nothing_is_kept(): void
    {
        $this->withSession([SessionSignInStore::GRANT => (new TokenGrant(self::MEMBER_TOKEN, 'renewalValue', time() + 600))->toArray()]);

        $answer = $this->picture('hiddenPic')->assertNotFound()->assertHeader('Cache-Control', 'no-store, private');

        $this->assertSame('', $answer->getContent());
        Http::assertNotSent(static fn (SentRequest $sent): bool => $sent->hasHeader('Authorization'));
    }
}
