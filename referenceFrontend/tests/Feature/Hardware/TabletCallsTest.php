<?php

declare(strict_types=1);

namespace Tests\Feature\Hardware;

use App\Services\SignIn\SessionSignInStore;
use App\Support\FrontendWiring;
use App\Support\Hardware\HardwareKeys;
use App\Support\Hardware\TabletSigning;
use App\Support\SignIn\TokenGrant;
use Carbon\CarbonImmutable;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Request as SentRequest;
use Illuminate\Support\Facades\Http;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\CalendarAnswers as C;
use Tests\TestCase;

/**
 * Every call a check-in tablet makes is the tablet's (docs/design.md HW-11, HW-13, SEC-18), through the
 * frontend's own transport whole, over a faked HTTP client, with an admin signed in on the same browser:
 * its own read, the name search, a check-in by scan and by name, the request to sign, and the
 * signing page's reads and its Sign each carry the hardware's key and the frontend's key, and none carries
 * a person's token.
 */
final class TabletCallsTest extends TestCase
{
    /** The token of an admin signed in on the tablet's browser. */
    private const string ADMIN_TOKEN = 'theTokenOfAnAdminSignedInOnTheTablet';

    /** The class the tablet is pointed at. */
    private const string CLASS_WORD = 'woodClass';

    /** @var array<string, array{int, mixed}> The answer of each call, by its method and the end of its path. */
    private array $responses = [];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::now('UTC')->setTime(17, 50));
        $class = '/sessions/'.A::id(self::CLASS_WORD);
        $request = A::id('request');
        $this->responses = [
            'GET /integrationKeys/current' => [200, CheckInTabletTest::current(CheckInTabletTest::pointedAt())],
            'GET /organization' => [200, A::organization('UTC')],
            'GET /tokens/current' => [200, A::currentToken(A::id('signedIn'), A::id('thisBrowser'), [], 'Sample Admin')],
            'GET '.$class.'/registrationSearch' => [200, ['items' => [['etag' => '"rc18580bf79d31f874a7d7f00464a3b3d"', 'registrationId' => A::id('amy'), 'name' => 'Amy Arrived']]]],
            'POST '.$class.'/checkIns' => [201, CheckInTabletTest::checkInResponse(['etag' => '"r5c34b41316db831d1e7c7a235f2b1219"', 'checkedInAt' => null, 'toSign' => [['documentId' => A::id('liability'), 'title' => 'Liability agreement', 'stillToSign' => ['person'], 'signers' => ['person']]]])],
            'POST /checkIns/'.A::id('amyC').'/signatureRequests' => [201, CheckInTabletTest::madeRequest()],
            'GET /signatureRequests/'.$request => [200, self::signatureRequest('open')],
            'POST /signatureRequests/'.$request.'/agreementSignatures' => [200, self::signatureRequest('signed')],
        ];
        Http::fake(fn (SentRequest $sent): PromiseInterface => $this->respond($sent));
        $this->withSession([
            HardwareKeys::SESSION => CheckInTabletTest::kept(),
            SessionSignInStore::GRANT => (new TokenGrant(self::ADMIN_TOKEN, 'renewalValue', time() + 600))->toArray(),
        ]);
    }

    public function test_every_call_the_tablet_makes_carries_the_hardwares_key_and_the_frontends_key_and_no_persons_token(): void
    {
        $screen = '/hardware/tablet/'.A::id(self::CLASS_WORD);

        $this->get($screen)->assertOk();
        $this->post($screen, ['search' => 'amy arr'])->assertOk();
        $this->post($screen.'/scan', ['credential' => 'MHB1.aBadgesCodeAsScanned'])->assertRedirect($screen);
        $this->post($screen.'/registrations/'.A::id('amy').'/checkIn', ['idempotencyKey' => str_repeat('b', 32)])->assertRedirect($screen);
        $this->post($screen.'/checkIns/'.A::id('amyC').'/signatureRequests', ['idempotencyKey' => str_repeat('c', 32)])->assertRedirect('/hardware/sign/'.A::id('request'));
        $this->get('/hardware/sign/'.A::id('request'))->assertOk();
        $this->post('/hardware/sign/'.A::id('request').'/signature', self::press())->assertRedirect($screen);

        $this->assertNull(session(TabletSigning::SESSION), 'The document was signed through.');
        $this->assertEveryCallIsTheTablets(array_keys($this->responses), ['GET /tokens/current']);
    }

    public function test_every_call_of_sign_an_agreement_carries_the_hardwares_key_and_the_frontends_key_and_no_persons_token(): void
    {
        $this->responses['POST /hardware/current/signatureRequests'] = [201, TabletSignScreenTest::made()];
        $this->responses['GET /integrationKeys/current'] = [200, TabletSignScreenTest::current(null)];
        $agreements = '/hardware/tablet/'.A::id(self::CLASS_WORD).'/agreements';

        $this->get('/hardware/tablet')->assertOk();
        $this->post('/hardware/tablet/scan', ['credential' => 'MHB1.aBadgesCodeAsScanned'])->assertRedirect('/hardware/sign/'.A::id('request'));
        $this->responses['GET /integrationKeys/current'] = [200, TabletSignScreenTest::current(CheckInTabletTest::pointedAt())];
        $this->get($agreements)->assertOk();
        $this->post($agreements.'/scan', ['credential' => 'MHB1.aBadgesCodeAsScanned'])->assertRedirect('/hardware/sign/'.A::id('request'));

        $this->assertEveryCallIsTheTablets(['GET /integrationKeys/current', 'GET /organization', 'POST /hardware/current/signatureRequests'], []);
    }

    public function test_the_signing_page_reads_the_organization_and_the_request_on_the_tablets_client(): void
    {
        $this->withSession([TabletSigning::SESSION => ['id' => A::id('request'), 'secret' => CheckInTabletTest::requestSecret(), 'expiresAt' => CarbonImmutable::now()->getTimestamp() + 600, 'sessionId' => A::id(self::CLASS_WORD), 'until' => CarbonImmutable::now()->getTimestamp() + TabletSigning::WAIT_SECONDS]]);

        $this->get('/hardware/sign/'.A::id('request'))->assertOk()->assertSee('For Amy Arrived · Woodshop basics');

        $this->assertEveryCallIsTheTablets(['GET /organization', 'GET /signatureRequests/'.A::id('request')], []);
    }

    /**
     * Assert that each named call was made, and that every call made carried the tablet's key and the
     * frontend's key and no person's token.
     *
     * @param  list<string>  $made  The calls that must have been made, as method and the end of the path.
     * @param  list<string>  $unmade  Calls among those that need not have been made.
     */
    private function assertEveryCallIsTheTablets(array $made, array $unmade): void
    {
        $front = $this->app->make(FrontendWiring::class)->frontendKey();
        $sent = Http::recorded();
        $this->assertNotSame([], $sent);
        foreach ($sent as [$request]) {
            $this->assertInstanceOf(SentRequest::class, $request);
            $call = $request->method().' '.(string) parse_url($request->url(), PHP_URL_PATH);
            $this->assertSame([CheckInTabletTest::KEY], $request->header('MH-Caller-Key'), $call.' carries the tablet\'s key.');
            $this->assertSame([$front], $request->header('MH-Integration-Key'), $call.' carries the frontend\'s key.');
            $this->assertFalse($request->hasHeader('Authorization'), $call.' carries no person\'s token.');
        }
        foreach (array_diff($made, $unmade) as $call) {
            [$method, $end] = explode(' ', $call, 2);
            Http::assertSent(static fn (SentRequest $request): bool => $request->method() === $method && str_ends_with((string) parse_url($request->url(), PHP_URL_PATH), $end));
        }
    }

    /**
     * The request to sign, as reading it answers.
     *
     * @param  string  $status  How it stands.
     * @return array<string, mixed>
     */
    private static function signatureRequest(string $status): array
    {
        return [
            'id' => A::id('request'),
            'etag' => '"ree01f37720c6668521c5536536ba9737"', 'status' => $status, 'expiresAt' => CarbonImmutable::now('UTC')->addMinutes(10)->format(C::MOMENT),
            'agreement' => ['documentId' => 'agreementxxxxxxxxxxxxx', 'versionNumber' => 2, 'title' => 'Sample agreement', 'body' => 'The agreement.', 'bodyFormat' => 'plain', 'pdf' => null, 'files' => []],
            'place' => null, 'forName' => 'Amy Arrived', 'stillToSign' => $status === 'signed' ? [] : ['person'], 'signers' => ['person'],
            'session' => ['id' => A::id(self::CLASS_WORD), 'etag' => '"rfe7f735048d320dcc02c685f196382e1"', 'title' => 'Woodshop basics', 'startsAt' => CarbonImmutable::now('UTC')->setTime(18, 0)->format(C::MOMENT), 'toSign' => []],
        ];
    }

    /**
     * The signing form, as the page draws it, ticked and named.
     *
     * @return array<string, string>
     */
    private static function press(): array
    {
        return ['idempotencyKey' => str_repeat('d', 32), 'agreed' => '1', 'nameAsSigned' => 'Amy Arrived', 'documentId' => 'agreementxxxxxxxxxxxxx', 'versionNumber' => '2', 'signer' => 'person'];
    }

    /**
     * The scripted answer of a call.
     *
     * @param  SentRequest  $sent  The call.
     */
    private function respond(SentRequest $sent): PromiseInterface
    {
        $path = (string) parse_url($sent->url(), PHP_URL_PATH);
        foreach ($this->responses as $call => [$status, $body]) {
            [$method, $end] = explode(' ', $call, 2);
            if ($sent->method() === $method && str_ends_with($path, $end)) {
                return Http::response($body, $status);
            }
        }

        return Http::response(A::refusal('notFound', 'Not scripted.'), 404);
    }
}
