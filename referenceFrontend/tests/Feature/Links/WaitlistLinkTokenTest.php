<?php

declare(strict_types=1);

namespace Tests\Feature\Links;

use App\Services\SignIn\SessionSignInStore;
use App\Support\SignIn\TokenGrant;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Request as SentRequest;
use Illuminate\Support\Facades\Http;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\CalendarAnswers as C;
use Tests\Support\CreditAnswers;
use Tests\TestCase;

/**
 * A call from the pages a waiting list's link opens carries the link's token, or no token at all, and
 * never the token of a person signed in through the same browser (docs/design.md SEC-32): the exchange,
 * the public read of the session and the purchase's own calls carry none, and reading the place, taking the
 * seat and leaving carry the link's. The frontend's own transport is used whole, over a faked HTTP client,
 * so the test reads the Authorization header each call really sent.
 */
final class WaitlistLinkTokenTest extends TestCase
{
    private const string MEMBER_TOKEN = 'theSignedInMembersOwnToken';

    private const string LINK_TOKEN = 'theWaitlistLinksOwnToken';

    private string $entryId;

    private string $sessionId;

    private string $purchaseId;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->entryId = A::id('entry');
        $this->sessionId = A::id('event');
        $this->purchaseId = A::id('purchase');
        $personId = A::id('signedIn');
        $this->withSession([SessionSignInStore::GRANT => (new TokenGrant(self::MEMBER_TOKEN, 'renewalValue', time() + 600))->toArray()]);
        $money = C::money(0);
        $purchase = CreditAnswers::purchase([
            'id' => $this->purchaseId,
            'etag' => '"rbede5e04e7ddc21faaffc58472d3cf23"', 'type' => 'registration', 'state' => 'open', 'expiresAt' => gmdate('Y-m-d\TH:i:s\Z', time() + 600),
            'subject' => ['type' => 'event', 'id' => $this->sessionId, 'etag' => '"r3bd1122526dde93865d439a69c91a13e"', 'name' => 'Sample class'], 'quantity' => 1,
            'price' => ['lines' => [], 'beforeTax' => $money, 'tax' => $money, 'total' => $money],
            'discountCodeApplied' => false, 'paymentUnderWay' => false, 'savesMethod' => false, 'checkoutUse' => 'singlePayments', 'agreements' => [], 'checkoutId' => null, 'made' => [], 'unfulfilledReason' => null, 'refund' => null,
            'createdAt' => A::MOMENT, 'completedAt' => null, 'canceledAt' => null,
        ]);
        $entry = ['id' => $this->entryId, 'etag' => '"r8cb445c169fb1b8f47299a1b7de6487f"', 'session' => ['id' => $this->sessionId, 'etag' => '"r3bd1122526dde93865d439a69c91a13e"', 'name' => 'Sample class'], 'quantity' => 1, 'state' => 'offered', 'position' => 1,
            'offerExpiresAt' => gmdate('Y-m-d\TH:i:s\Z', time() + 1800), 'offerShared' => false, 'createdAt' => A::MOMENT];
        Http::fake(function (SentRequest $sent) use ($personId, $purchase, $entry): PromiseInterface {
            $path = (string) parse_url($sent->url(), PHP_URL_PATH);

            return match (true) {
                str_ends_with($path, '/linkSessions') => Http::response(['token' => self::LINK_TOKEN, 'expiresAt' => gmdate('Y-m-d\TH:i:s\Z', time() + 900), 'type' => 'waitlistEntry', 'recordId' => $this->entryId], 201),
                str_ends_with($path, '/sessionWaitlistEntries/'.$this->entryId.'/purchases') => Http::response(['purchase' => $purchase, 'secret' => 'aWaitlistPurchaseSecretOfAtLeastOneHundredTwentyEight'], 201),
                str_ends_with($path, '/sessionWaitlistEntries/'.$this->entryId) => Http::response($sent->method() === 'DELETE' ? [...array_diff_key($entry, ['position' => true, 'offerExpiresAt' => true]), 'state' => 'left'] : $entry),
                str_ends_with($path, '/purchases/'.$this->purchaseId.'/complete') => Http::response([...$purchase, 'state' => 'completed', 'completedAt' => A::MOMENT]),
                str_ends_with($path, '/sessions/'.$this->sessionId) => Http::response(C::session('event', 'Sample class', new \DateTimeImmutable('+7 days'))),
                str_ends_with($path, '/tokens/current') => Http::response(A::currentToken($personId, A::id('thisBrowser'), [], 'Sample Member')),
                str_ends_with($path, '/organization') => Http::response(A::organization('UTC')),
                default => Http::response(A::refusal('notFound', 'Not scripted.'), 404),
            };
        });
    }

    public function test_the_waitlist_links_pages_call_with_the_links_token_or_none_and_never_the_members(): void
    {
        $this->get('/waitlist/open?secret=aWaitlistLinkSecretOfAtLeastOneHundredTwentyEightBits00')->assertRedirect('/waitlist/'.$this->entryId);
        $this->get('/waitlist/'.$this->entryId)->assertOk()->assertSee('A seat is held for you until');
        $this->post('/waitlist/'.$this->entryId.'/purchases', ['etag' => '"r0a0b0c0d0e0f00112233445566778899"', 'idempotencyKey' => str_repeat('d', 32), 'name' => 'Sample Visitor'])->assertRedirect('/sessions/'.$this->sessionId);
        $this->delete('/waitlist/'.$this->entryId, ['etag' => '"r0a0b0c0d0e0f00112233445566778899"'])->assertRedirect('http://localhost/waitlist/'.$this->entryId);

        Http::assertSent(static fn (SentRequest $sent): bool => str_ends_with($sent->url(), '/linkSessions') && ! $sent->hasHeader('Authorization'));
        foreach (['GET', 'POST', 'DELETE'] as $method) {
            Http::assertSent(fn (SentRequest $sent): bool => str_contains($sent->url(), '/sessionWaitlistEntries/'.$this->entryId) && $sent->method() === $method && $sent->header('Authorization') === ['Bearer '.self::LINK_TOKEN]);
        }
        Http::assertSent(fn (SentRequest $sent): bool => str_ends_with($sent->url(), '/purchases/'.$this->purchaseId.'/complete') && ! $sent->hasHeader('Authorization'));
        Http::assertSent(static fn (SentRequest $sent): bool => str_contains($sent->url(), '/sessions/') && ! $sent->hasHeader('Authorization'));
        Http::assertNotSent(static fn (SentRequest $sent): bool => (str_contains($sent->url(), '/sessionWaitlistEntries/') || str_contains($sent->url(), '/purchases/') || str_contains($sent->url(), '/linkSessions') || str_contains($sent->url(), '/sessions/'))
            && $sent->header('Authorization') === ['Bearer '.self::MEMBER_TOKEN]);
        $this->assertSame(self::MEMBER_TOKEN, $this->app->make(SessionSignInStore::class)->grant()?->accessToken, 'The member stays signed in, apart.');
    }
}
