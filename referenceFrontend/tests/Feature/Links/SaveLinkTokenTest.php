<?php

declare(strict_types=1);

namespace Tests\Feature\Links;

use App\Services\SignIn\SessionSignInStore;
use App\Support\SignIn\TokenGrant;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Request as SentRequest;
use Illuminate\Support\Facades\Http;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\TestCase;

/**
 * A call from the page a link that saves a card opens, and from its press, carries the link's token and
 * never the token of the member signed in through the same browser (docs/design.md SEC-32, PAY-49), and
 * the exchange of the link carries neither. The frontend's own transport is used whole, over a faked HTTP client, so the
 * test reads the Authorization header each call really sent.
 */
final class SaveLinkTokenTest extends TestCase
{
    private const string MEMBER_TOKEN = 'theSignedInMembersOwnToken';

    private const string LINK_TOKEN = 'theLinksOwnTokenGivenOnce';

    private string $requestId;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->requestId = A::id('methodRequest');
        $personId = A::id('signedIn');
        $this->withSession([SessionSignInStore::GRANT => (new TokenGrant(self::MEMBER_TOKEN, 'renewalValue', time() + 600))->toArray()]);
        Http::fake(function (SentRequest $sent) use ($personId): PromiseInterface {
            $path = (string) parse_url($sent->url(), PHP_URL_PATH);

            return match (true) {
                str_ends_with($path, '/linkExchanges') => Http::response(['token' => self::LINK_TOKEN, 'expiresAt' => gmdate('Y-m-d\TH:i:s\Z', time() + 900), 'type' => 'saveMethod', 'recordId' => $this->requestId], 201),
                str_ends_with($path, '/paymentPlugins') => Http::response(['items' => [['id' => A::id('plugin'), 'name' => 'Sample payments', 'presents' => 'fields', 'savesMethod' => true]]]),
                str_ends_with($path, '/methodRequests/current/checkouts') => Http::response(A::refusal('overLimit', 'Too many cards have been tried from here just now.'), 429),
                str_ends_with($path, '/checkoutState') => Http::response(['state' => 'open', 'challenge' => null, 'pausedAt' => null, 'pauseCause' => null]),
                str_ends_with($path, '/tokens/current') => Http::response(A::currentToken($personId, A::id('thisBrowser'), [], 'Sample Member')),
                str_ends_with($path, '/organization') => Http::response(A::organization('UTC')),
                default => Http::response(A::refusal('notFound', 'Not scripted.'), 404),
            };
        });
    }

    public function test_the_page_and_its_press_call_with_the_links_token_and_never_the_members(): void
    {
        $this->get('/saveCard?link=aSaveLinkSecretOfAtLeastOneHundredTwentyEightBits0123')->assertRedirect('/saveCard/'.$this->requestId);
        $this->get('/saveCard/'.$this->requestId)->assertOk()->assertSee('data-testid="saveLinkSave"', false);
        $this->post('/saveCard/'.$this->requestId.'/checkouts')->assertRedirect('/saveCard/'.$this->requestId);

        Http::assertSent(static fn (SentRequest $sent): bool => str_ends_with($sent->url(), '/linkExchanges') && ! $sent->hasHeader('Authorization'));
        foreach (['/checkoutState', '/paymentPlugins', '/methodRequests/current/checkouts'] as $called) {
            Http::assertSent(static fn (SentRequest $sent): bool => str_ends_with($sent->url(), $called) && $sent->header('Authorization') === ['Bearer '.self::LINK_TOKEN]);
        }
        Http::assertNotSent(static fn (SentRequest $sent): bool => (str_contains($sent->url(), '/methodRequests') || str_contains($sent->url(), '/linkExchanges') || str_contains($sent->url(), '/checkoutState') || str_contains($sent->url(), '/paymentPlugins'))
            && $sent->header('Authorization') === ['Bearer '.self::MEMBER_TOKEN]);
        $this->assertSame(self::MEMBER_TOKEN, $this->app->make(SessionSignInStore::class)->grant()?->accessToken, 'The member stays signed in, apart.');
    }
}
