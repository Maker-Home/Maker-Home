<?php

declare(strict_types=1);

namespace Tests\Feature\Signing;

use App\Services\SignIn\SessionSignInStore;
use App\Support\SignIn\TokenGrant;
use Carbon\CarbonImmutable;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Request as SentRequest;
use Illuminate\Support\Facades\Http;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\TestCase;

/**
 * Each call of the pages that sign the waiver carries its own credential alone (docs/design.md AGR-6,
 * SEC-32), with a member signed in through the same browser: a code's read and its press carry the code's
 * secret and no token at all; a link's exchange carries no token, and its read and press carry the link's
 * token and no secret; the agreement's text is read with no token. None carries the member's token. The
 * frontend's own transport is used whole, over a faked HTTP client, so the test reads the Authorization
 * header each call really sent.
 */
final class SigningCredentialTest extends TestCase
{
    private const string MEMBER_TOKEN = 'theSignedInMembersOwnToken';

    private const string LINK_TOKEN = 'theSigningLinksOwnToken';

    private const string SECRET = 'aSigningCodeSecretNeverShownOfTwoHundredFiftySixBitsQrstuv';

    private string $requestId;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->requestId = A::id('signatureRequest');
        $personId = A::id('signedIn');
        $this->withSession([SessionSignInStore::GRANT => (new TokenGrant(self::MEMBER_TOKEN, 'renewalValue', time() + 600))->toArray()]);
        $request = [
            'id' => $this->requestId, 'status' => 'open', 'expiresAt' => gmdate('Y-m-d\TH:i:s\Z', time() + 600),
            'agreement' => ['key' => 'waiver', 'versionNumber' => 2, 'name' => 'Sample waiver'], 'forName' => 'Sample Person', 'stillToSign' => ['person'], 'signers' => ['person'],
            'event' => ['id' => A::id('event'), 'title' => 'Sample class', 'startsAt' => CarbonImmutable::now('UTC')->addDays(7)->format('Y-m-d\TH:i:s\Z')],
        ];
        Http::fake(function (SentRequest $sent) use ($personId, $request): PromiseInterface {
            $path = (string) parse_url($sent->url(), PHP_URL_PATH);

            return match (true) {
                str_ends_with($path, '/linkExchanges') => Http::response(['token' => self::LINK_TOKEN, 'expiresAt' => gmdate('Y-m-d\TH:i:s\Z', time() + 900), 'type' => 'signatureRequest', 'recordId' => $this->requestId], 201),
                str_ends_with($path, '/signatureRequests/'.$this->requestId) => Http::response($request),
                str_ends_with($path, '/signatureRequests/'.$this->requestId.'/agreementSignatures') => Http::response(['status' => 'signed'] + $request),
                str_ends_with($path, '/agreements/waiver/versions/2') => Http::response(['agreementKey' => 'waiver', 'number' => 2, 'text' => 'The waiver.', 'takesEffectAt' => A::MOMENT, 'signAgainBy' => null, 'current' => true]),
                str_ends_with($path, '/tokens/current') => Http::response(A::currentToken($personId, A::id('thisBrowser'), [], 'Sample Member')),
                str_ends_with($path, '/organization') => Http::response(A::organization('UTC')),
                default => Http::response(A::refusal('notFound', 'Not scripted.'), 404),
            };
        });
    }

    public function test_a_codes_calls_carry_its_secret_and_no_token(): void
    {
        $this->get('/sign?request='.$this->requestId.'&secret='.self::SECRET)->assertRedirect('/sign/'.$this->requestId);
        $this->get('/sign/'.$this->requestId)->assertOk()->assertSee('The waiver.');
        $this->post('/sign/'.$this->requestId.'/signature', ['idempotencyKey' => str_repeat('c', 32), 'agreementKey' => 'waiver', 'versionNumber' => '2', 'agreed' => '1', 'nameAsSigned' => 'Sample Person'])
            ->assertRedirect('/sign/'.$this->requestId);

        $reads = $this->sentTo('GET', '/signatureRequests/'.$this->requestId);
        $this->assertCount(2, $reads);
        foreach ($reads as $read) {
            $this->assertFalse($read->hasHeader('Authorization'), 'A code\'s read carries no token.');
            $this->assertStringContainsString('secret='.self::SECRET, $read->url());
        }
        $signs = $this->sentTo('POST', '/agreementSignatures');
        $this->assertCount(1, $signs);
        $this->assertFalse($signs[0]->hasHeader('Authorization'), 'A code\'s press carries no token.');
        $this->assertSame(self::SECRET, $signs[0]->data()['secret'] ?? null);
        $this->assertTextAndNoMemberToken();
    }

    public function test_a_links_calls_carry_its_token_and_no_secret(): void
    {
        $this->get('/sign/open?secret=aSigningLinkSecretOfAtLeastOneHundredTwentyEightBitsWxyz012')->assertRedirect('/sign/'.$this->requestId);
        $this->get('/sign/'.$this->requestId)->assertOk()->assertSee('The waiver.');
        $this->post('/sign/'.$this->requestId.'/signature', ['idempotencyKey' => str_repeat('c', 32), 'agreementKey' => 'waiver', 'versionNumber' => '2', 'agreed' => '1', 'nameAsSigned' => 'Sample Person'])
            ->assertRedirect('/sign/'.$this->requestId);

        $this->assertFalse($this->sentTo('POST', '/linkExchanges')[0]->hasHeader('Authorization'), 'The exchange carries no token.');
        $read = $this->sentTo('GET', '/signatureRequests/'.$this->requestId);
        $this->assertCount(1, $read);
        $this->assertSame(['Bearer '.self::LINK_TOKEN], $read[0]->header('Authorization'));
        $this->assertStringNotContainsString('secret=', $read[0]->url());
        $signs = $this->sentTo('POST', '/agreementSignatures');
        $this->assertCount(1, $signs);
        $this->assertSame(['Bearer '.self::LINK_TOKEN], $signs[0]->header('Authorization'));
        $this->assertArrayNotHasKey('secret', $signs[0]->data());
        $this->assertTextAndNoMemberToken();
    }

    /**
     * The agreement's text was read with no token, no call of these pages carried the member's, and the
     * member stays signed in, apart.
     */
    private function assertTextAndNoMemberToken(): void
    {
        $texts = $this->sentTo('GET', '/agreements/waiver/versions/2');
        $this->assertCount(1, $texts);
        $this->assertFalse($texts[0]->hasHeader('Authorization'), 'The text is read with no token.');
        Http::assertNotSent(static fn (SentRequest $sent): bool => (str_contains($sent->url(), '/signatureRequests/') || str_contains($sent->url(), '/linkExchanges') || str_contains($sent->url(), '/agreements/'))
            && $sent->header('Authorization') === ['Bearer '.self::MEMBER_TOKEN]);
        $this->assertSame(self::MEMBER_TOKEN, $this->app->make(SessionSignInStore::class)->grant()?->accessToken);
    }

    /**
     * The calls sent whose path ends as given.
     *
     * @param  string  $method  The method.
     * @param  string  $ending  How the path ends.
     * @return list<SentRequest>
     */
    private function sentTo(string $method, string $ending): array
    {
        return array_values(array_map(static fn (array $pair): SentRequest => $pair[0], Http::recorded(static fn (SentRequest $sent): bool => $sent->method() === $method && str_ends_with((string) parse_url($sent->url(), PHP_URL_PATH), $ending))->all()));
    }
}
