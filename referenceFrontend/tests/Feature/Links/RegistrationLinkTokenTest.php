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
 * A call from the pages a registration's confirmation opens carries the link's token and never the token
 * of a person signed in through the same browser (docs/design.md SEC-32), the exchange of the link and the
 * public read of the session carry neither. The frontend's own transport is used whole, over a faked HTTP
 * client, so the test reads the Authorization header each call really sent.
 */
final class RegistrationLinkTokenTest extends TestCase
{
    private const string MEMBER_TOKEN = 'theSignedInMembersOwnToken';

    private const string MANAGE_TOKEN = 'theManageLinksOwnToken';

    private const string CONFIRM_TOKEN = 'theConfirmLinksOwnToken';

    private string $registrationId;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->registrationId = A::id('registration');
        $sessionId = A::id('event');
        $personId = A::id('signedIn');
        $this->withSession([SessionSignInStore::GRANT => (new TokenGrant(self::MEMBER_TOKEN, 'renewalValue', time() + 600))->toArray()]);
        $exchanges = 0;
        Http::fake(function (SentRequest $sent) use ($personId, $sessionId, &$exchanges): PromiseInterface {
            $path = (string) parse_url($sent->url(), PHP_URL_PATH);
            $exchange = static fn (string $token, string $type, string $recordId): PromiseInterface => Http::response(['token' => $token, 'expiresAt' => gmdate('Y-m-d\TH:i:s\Z', time() + 900), 'type' => $type, 'recordId' => $recordId], 201);

            return match (true) {
                str_ends_with($path, '/linkSessions') => ++$exchanges === 1
                    ? $exchange(self::MANAGE_TOKEN, 'manageRegistration', $this->registrationId)
                    : $exchange(self::CONFIRM_TOKEN, 'confirmRegistrationAddress', $this->registrationId),
                str_ends_with($path, '/registrations/'.$this->registrationId) => Http::response([
                    'id' => $this->registrationId,
                    'etag' => '"r8703b739bb601a49b823a927c81df38a"', 'session' => ['id' => $sessionId, 'etag' => '"rb1951d91a54907d079d1828aef62007f"', 'name' => 'Sample class'], 'person' => A::personSummary('visitor', 'Sample Visitor'),
                    'registeredBy' => null, 'registeredByIntegrationKey' => null, 'state' => 'confirmed', 'priceFor' => 'nonmember', 'price' => C::money(3500), 'invoiceId' => null, 'withoutCharge' => false,
                    'reason' => null, 'createdAt' => A::MOMENT, 'confirmedAt' => A::MOMENT, 'canceledAt' => null, 'pricingLevel' => PricingLevelAnswers::summary(), 'cancelReason' => null, 'fullRefundUntil' => null, 'mayCancel' => true, 'sessionStartsAt' => '2030-01-15T09:30:00Z', 'mayCancelUntil' => '2030-01-15T09:30:00Z', 'mayChangePricingLevel' => false, 'mayMessage' => false, 'mayMessageUntil' => null, 'messageCount' => 0, 'pricingLevelChangeUntil' => null, 'materialsFeeKeptFrom' => null, 'guestCount' => 0, 'restsOn' => [], 'linked' => [], 'noShow' => null, 'sessionReview' => null, 'passIssuedAt' => null, 'checkedInAt' => null, 'attendance' => null, 'completedAt' => null, 'notCompletedAt' => null]),
                str_ends_with($path, '/registrations/'.$this->registrationId.'/address-confirmation') => Http::response(['confirmedAt' => A::MOMENT, 'account' => 'created'], 200),
                str_ends_with($path, '/sessions/'.$sessionId) => Http::response(C::session('event', 'Sample class', new \DateTimeImmutable('+7 days'))),
                str_ends_with($path, '/tokens/current') => Http::response(A::currentToken($personId, A::id('thisBrowser'), [], 'Sample Member')),
                str_ends_with($path, '/organization') => Http::response(A::organization('UTC')),
                default => Http::response(A::refusal('notFound', 'Not scripted.'), 404),
            };
        });
    }

    public function test_the_registration_links_pages_call_with_the_links_token_and_never_the_members(): void
    {
        $this->get('/registrations/manage?secret=aManageLinkSecretOfAtLeastOneHundredTwentyEightBits0')->assertRedirect('/registrations/'.$this->registrationId);
        $this->get('/registrations/'.$this->registrationId)->assertOk()->assertSee('Sample Visitor');
        $this->get('/registrations/confirm-address?secret=aConfirmLinkSecretOfAtLeastOneHundredTwentyEightBits')->assertRedirect('/registrations/'.$this->registrationId.'/address-confirmation');
        $this->post('/registrations/'.$this->registrationId.'/address-confirmation')->assertRedirect('/registrations/'.$this->registrationId.'/address-confirmation');

        Http::assertSent(static fn (SentRequest $sent): bool => str_ends_with($sent->url(), '/linkSessions') && ! $sent->hasHeader('Authorization'));
        Http::assertSent(fn (SentRequest $sent): bool => str_ends_with((string) parse_url($sent->url(), PHP_URL_PATH), '/registrations/'.$this->registrationId) && $sent->header('Authorization') === ['Bearer '.self::MANAGE_TOKEN]);
        Http::assertSent(fn (SentRequest $sent): bool => str_ends_with($sent->url(), '/confirmAddress') && $sent->method() === 'POST' && $sent->header('Authorization') === ['Bearer '.self::CONFIRM_TOKEN]);
        Http::assertNotSent(static fn (SentRequest $sent): bool => (str_contains($sent->url(), '/registrations/') || str_contains($sent->url(), '/linkSessions') || str_contains($sent->url(), '/sessions/'))
            && $sent->header('Authorization') === ['Bearer '.self::MEMBER_TOKEN]);
        Http::assertSent(static fn (SentRequest $sent): bool => str_contains($sent->url(), '/sessions/') && ! $sent->hasHeader('Authorization'));
        $this->assertSame(self::MEMBER_TOKEN, $this->app->make(SessionSignInStore::class)->grant()?->accessToken, 'The member stays signed in, apart.');
    }
}
