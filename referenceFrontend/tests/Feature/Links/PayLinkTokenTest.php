<?php

declare(strict_types=1);

namespace Tests\Feature\Links;

use App\Services\Links\LinkTokens;
use App\Services\SignIn\SessionSignInStore;
use App\Support\SignIn\TokenGrant;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Request as SentRequest;
use Illuminate\Support\Facades\Http;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\Admin\MoneyAnswers as M;
use Tests\Support\IncludedPages;
use Tests\TestCase;

/**
 * A call from a pay link's page carries the link's token and never the token of the member signed in through the same
 * browser, and the exchange of the link carries neither, through the frontend's own transport whole over a faked HTTP
 * client (SEC-32).
 */
final class PayLinkTokenTest extends TestCase
{
    private const string MEMBER_TOKEN = 'theSignedInMembersOwnToken';

    private const string LINK_TOKEN = 'theLinksOwnTokenGivenOnce';

    private string $caseId;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->caseId = A::id('recoveryCase');
        $personId = A::id('signedIn');
        $this->withSession([SessionSignInStore::GRANT => (new TokenGrant(self::MEMBER_TOKEN, 'renewalValue', time() + 600))->toArray()]);
        $money = ['amount' => 2500, 'currency' => 'USD'];
        Http::fake(function (SentRequest $sent) use ($personId, $money): PromiseInterface {
            $path = (string) parse_url($sent->url(), PHP_URL_PATH);

            return match (true) {
                str_ends_with($path, '/linkSessions') => Http::response(['token' => self::LINK_TOKEN, 'expiresAt' => gmdate('Y-m-d\TH:i:s\Z', time() + 900), 'type' => 'payOverdue', 'recordId' => $this->caseId], 201),
                str_ends_with($path, '/recoveryCases/'.$this->caseId) => Http::response(IncludedPages::fold(['id' => $this->caseId, 'etag' => '"rf0ffe8cc283559f390a94ba96e74e4fd"', 'payer' => A::personSummary('signedIn', 'Sample Member'), 'type' => 'membershipTerm',
                    'forId' => A::id('membership'), 'words' => 'Monthly membership', 'cause' => 'tryAgainLater', 'state' => 'waitingOnMember', 'openedAt' => A::MOMENT,
                    'dueOn' => M::DAY, 'owed' => $money,
                    'lines' => [['etag' => '"r4fedfa648ab6b894fd4b58bb2d166a54"', 'invoiceId' => A::id('invoice'), 'lineId' => A::id('line'), 'words' => 'Monthly membership', 'owed' => $money]],
                    'charges' => [], 'nextRetryOn' => null, 'held' => false, 'closedAt' => null], ['lines', 'charges'])),
                str_ends_with($path, '/checkoutState') => Http::response(['etag' => '"r752106cb687845d52a3e84e707d98977"', 'state' => 'open', 'challenge' => null, 'pausedAt' => null, 'pauseCause' => null]),
                str_ends_with($path, '/tokens/current') => Http::response(A::currentToken($personId, A::id('thisBrowser'), [], 'Sample Member')),
                str_ends_with($path, '/organization') => Http::response(A::organization('UTC')),
                default => Http::response(A::refusal('notFound', 'Not scripted.'), 404),
            };
        });
    }

    public function test_a_links_page_opened_by_a_signed_in_member_calls_with_the_links_token_and_never_the_members(): void
    {
        $this->get('/pay?link=aPayLinkSecretOfAtLeastOneHundredTwentyEightBits0123')->assertRedirect('/pay/'.$this->caseId);
        $this->get('/pay/'.$this->caseId)->assertOk()->assertSee('Pay $25.00');

        Http::assertSent(static fn (SentRequest $sent): bool => str_ends_with($sent->url(), '/linkSessions') && ! $sent->hasHeader('Authorization'));
        Http::assertSent(fn (SentRequest $sent): bool => str_ends_with((string) parse_url($sent->url(), PHP_URL_PATH), '/recoveryCases/'.$this->caseId) && $sent->header('Authorization') === ['Bearer '.self::LINK_TOKEN]);
        Http::assertSent(static fn (SentRequest $sent): bool => str_ends_with($sent->url(), '/checkoutState') && $sent->header('Authorization') === ['Bearer '.self::LINK_TOKEN]);
        Http::assertNotSent(fn (SentRequest $sent): bool => (str_contains($sent->url(), '/recoveryCases/') || str_contains($sent->url(), '/linkSessions') || str_contains($sent->url(), '/checkoutState'))
            && $sent->header('Authorization') === ['Bearer '.self::MEMBER_TOKEN]);
        $this->assertSame(self::MEMBER_TOKEN, $this->app->make(SessionSignInStore::class)->grant()?->accessToken, 'The member stays signed in, apart.');
        $this->assertIsArray(session(LinkTokens::SESSION));
    }
}
