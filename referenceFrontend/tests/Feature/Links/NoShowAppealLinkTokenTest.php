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
use Tests\Support\PricingLevelAnswers;
use Tests\TestCase;

/**
 * The pages a no-show's appeal link opens, in a browser where another person is signed in, call with the
 * link's token and never with that person's (docs/design.md EVT-22, SEC-32): the appeal is sent as the
 * link, the exchange and the public read of the class carry no token, and the person stays signed in. The
 * frontend's own transport is used whole, over a faked HTTP client, so the test reads the Authorization
 * header each call really sent.
 */
final class NoShowAppealLinkTokenTest extends TestCase
{
    private const string MEMBER_TOKEN = 'theSignedInMembersOwnToken';

    private const string LINK_TOKEN = 'theAppealLinksOwnToken';

    private string $registrationId;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->registrationId = A::id('missed');
        $sessionId = A::id('missedEvent');
        $this->withSession([SessionSignInStore::GRANT => (new TokenGrant(self::MEMBER_TOKEN, 'renewalValue', time() + 600))->toArray()]);
        Http::fake(function (SentRequest $sent) use ($sessionId): PromiseInterface {
            $path = (string) parse_url($sent->url(), PHP_URL_PATH);
            $ended = (new \DateTimeImmutable('-3 days'))->setTime(18, 0);

            return match (true) {
                str_ends_with($path, '/linkSessions') => Http::response(['token' => self::LINK_TOKEN, 'expiresAt' => gmdate('Y-m-d\TH:i:s\Z', time() + 900), 'type' => 'noShowAppeal', 'recordId' => $this->registrationId], 201),
                str_ends_with($path, '/registrations/'.$this->registrationId) => Http::response([
                    'id' => $this->registrationId,
                    'etag' => '"rf635d72300520d6ce0df21aa32dbc1dd"', 'session' => ['id' => $sessionId, 'etag' => '"r32f9b16f70d7cb476336621fff51b3dc"', 'name' => 'Sample laser class'], 'person' => A::personSummary('missing', 'Sample Missing'),
                    'registeredBy' => null, 'registeredByIntegrationKey' => null, 'state' => 'confirmed', 'priceFor' => 'member', 'price' => C::money(0), 'invoiceId' => null, 'withoutCharge' => false,
                    'reason' => null, 'createdAt' => A::MOMENT, 'confirmedAt' => A::MOMENT, 'canceledAt' => null, 'pricingLevel' => PricingLevelAnswers::summary(), 'cancelReason' => null, 'fullRefundUntil' => null, 'mayCancel' => false, 'sessionStartsAt' => '2030-01-15T09:30:00Z', 'mayCancelUntil' => '2030-01-15T09:30:00Z', 'mayChangePricingLevel' => false, 'mayMessage' => false, 'mayMessageUntil' => null, 'messageCount' => 0, 'pricingLevelChangeUntil' => null, 'materialsFeeKeptFrom' => null, 'guestCount' => 0, 'restsOn' => [], 'linked' => [],
                    'noShow' => ['counts' => true, 'step' => 1, 'acknowledgedAt' => null, 'excusedAt' => null, 'appealUntil' => gmdate('Y-m-d\TH:i:s\Z', time() + 4 * 86400), 'appeal' => null],
                    'sessionReview' => null, 'passIssuedAt' => null, 'checkedInAt' => null, 'attendance' => 'noShow', 'completedAt' => null, 'notCompletedAt' => null]),
                str_ends_with($path, '/registrations/'.$this->registrationId.'/noShowAppeals') => Http::response([
                    'id' => A::id('appeal'),
                    'etag' => '"rc59ae4fa42e66f91fc89ea1a356e3b40"', 'person' => A::personSummary('missing', 'Sample Missing'),
                    'registration' => ['id' => $this->registrationId, 'etag' => '"rf635d72300520d6ce0df21aa32dbc1dd"', 'session' => ['id' => $sessionId, 'etag' => '"r32f9b16f70d7cb476336621fff51b3dc"', 'name' => 'Sample laser class'], 'endsOn' => $ended->format('Y-m-d')],
                    'status' => 'pending', 'reason' => 'My car broke down.', 'appealedAt' => A::MOMENT, 'declinedBy' => null, 'declinedAt' => null, 'declineReason' => null], 201),
                str_ends_with($path, '/sessions/'.$sessionId) => Http::response(C::session('missedEvent', 'Sample laser class', $ended)),
                str_ends_with($path, '/tokens/current') => Http::response(A::currentToken(A::id('signedIn'), A::id('thisBrowser'), [], 'Sample Member')),
                str_ends_with($path, '/organization') => Http::response(A::organization('UTC')),
                default => Http::response(A::refusal('notFound', 'Not scripted.'), 404),
            };
        });
    }

    public function test_the_appeal_is_sent_as_the_link_and_the_signed_in_person_is_left_untouched(): void
    {
        $this->get('/no-show-appeals/open?secret=anAppealLinkSecretOfAtLeastOneHundredTwentyEightBits00')->assertRedirect('/no-show-appeals/'.$this->registrationId);
        $this->get('/no-show-appeals/'.$this->registrationId)->assertOk()->assertSee('Sample laser class');
        $this->post('/no-show-appeals/'.$this->registrationId, ['reason' => 'My car broke down.', 'idempotencyKey' => str_repeat('a', 32)])->assertRedirect('/no-show-appeals/'.$this->registrationId);

        Http::assertSent(static fn (SentRequest $sent): bool => str_ends_with($sent->url(), '/linkSessions') && ! $sent->hasHeader('Authorization'));
        Http::assertSent(fn (SentRequest $sent): bool => str_ends_with($sent->url(), '/noShowAppeals') && $sent->method() === 'POST' && $sent->header('Authorization') === ['Bearer '.self::LINK_TOKEN]);
        Http::assertSent(fn (SentRequest $sent): bool => str_ends_with($sent->url(), '/registrations/'.$this->registrationId) && $sent->header('Authorization') === ['Bearer '.self::LINK_TOKEN]);
        Http::assertNotSent(static fn (SentRequest $sent): bool => (str_contains($sent->url(), '/registrations/') || str_contains($sent->url(), '/linkSessions') || str_contains($sent->url(), '/sessions/'))
            && $sent->header('Authorization') === ['Bearer '.self::MEMBER_TOKEN]);
        Http::assertSent(static fn (SentRequest $sent): bool => str_contains($sent->url(), '/sessions/') && ! $sent->hasHeader('Authorization'));
        $this->assertSame(self::MEMBER_TOKEN, $this->app->make(SessionSignInStore::class)->grant()?->accessToken, 'The member stays signed in, apart.');
    }
}
