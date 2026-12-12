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
 * The public address of the organization's logo (docs/design.md OPS-9) serves nobody in particular: a
 * member signed in through the browser is answered exactly as a visitor, with the logo kept for a year,
 * no cookie and no session, and the API is called with no token. An earlier logo, which the API no longer
 * gives, is not found for both. The frontend's own transport is used whole, over a faked HTTP client, so
 * the test reads the Authorization header each call really sent.
 */
final class OrganizationLogoTest extends TestCase
{
    private const string MEMBER_TOKEN = 'theSignedInMembersOwnToken';

    private const string BYTES = "\x89PNG\r\n\x1a\nsample";

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        Http::fake(static function (SentRequest $sent): PromiseInterface {
            $path = (string) parse_url($sent->url(), PHP_URL_PATH);

            return str_ends_with($path, '/organization/logos/'.A::id('logo'))
                ? Http::response(self::BYTES, 200, ['Content-Type' => 'image/png', 'Content-Disposition' => 'attachment; filename="logo.png"'])
                : Http::response(A::refusal('notFound', 'There is no such logo.'), 404);
        });
    }

    /**
     * Ask for a logo at its public address.
     *
     * @param  string  $logo  The logo's id's word.
     * @return TestResponse<Response>
     */
    private function logo(string $logo): TestResponse
    {
        return $this->get('/organization/logos/'.A::id($logo));
    }

    public function test_a_signed_in_members_request_is_answered_as_a_visitors_kept_for_a_year_and_the_api_is_called_with_no_token(): void
    {
        $visitor = $this->logo('logo')->assertOk();
        $this->withSession([SessionSignInStore::GRANT => (new TokenGrant(self::MEMBER_TOKEN, 'renewalValue', time() + 600))->toArray()]);
        $member = $this->logo('logo')->assertOk();

        foreach ([$visitor, $member] as $response) {
            $this->assertSame(self::BYTES, $response->getContent());
            $response->assertHeader('Content-Type', 'image/png')->assertHeader('Cache-Control', 'immutable, max-age=31536000, public');
            $this->assertSame([], $response->headers->getCookies(), 'The answer starts no session and sets no cookie.');
        }
        Http::assertSentCount(2);
        Http::assertSent(static fn (SentRequest $sent): bool => str_ends_with($sent->url(), '/api/v1/organization/logos/'.A::id('logo')));
        Http::assertNotSent(static fn (SentRequest $sent): bool => $sent->hasHeader('Authorization'));
    }

    public function test_an_earlier_logo_is_not_found_for_a_member_too_and_nothing_is_kept(): void
    {
        $this->withSession([SessionSignInStore::GRANT => (new TokenGrant(self::MEMBER_TOKEN, 'renewalValue', time() + 600))->toArray()]);

        $response = $this->logo('earlierLogo')->assertNotFound()->assertHeader('Cache-Control', 'no-store, private');

        $this->assertSame('', $response->getContent());
        Http::assertNotSent(static fn (SentRequest $sent): bool => $sent->hasHeader('Authorization'));
    }
}
