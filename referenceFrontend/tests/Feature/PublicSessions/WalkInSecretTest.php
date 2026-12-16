<?php

declare(strict_types=1);

namespace Tests\Feature\PublicSessions;

use App\Http\Controllers\Public\Sessions\ShowSession;
use App\Http\Controllers\Public\Sessions\WalkInCodes;
use App\Services\SignIn\SessionSignInStore;
use Carbon\CarbonImmutable;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response as PageResponse;
use Tests\Feature\Portal\PortalTestCase;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\CalendarAnswers as C;
use Tests\Support\MemoryLogger;
use Tests\Support\PricingLevelAnswers;

/**
 * The secret of a session walk-in code passes through the frontend's pages and is kept in the session
 * alone (docs/design.md EVT-40, SEC-18, SEC-19, LOG-3): after each outcome (open, not working,
 * registered, refused, signed in on the way) it is in no address a page goes on to, no page's markup or
 * headers, no field of the session's old input, no other key of the session, and no entry of the log.
 * The landing sends no referrer, and a person who signs in on the way keeps the code.
 */
final class WalkInSecretTest extends PortalTestCase
{
    /** The code's secret, as the card's address carries it. */
    private const string SECRET = 'aWalkInSecretNeverShownOfTwoHundredFiftySixBitsQrstu';

    /** The frontend's log. */
    private MemoryLogger $log;

    /** The session's id. */
    private string $sessionId;

    /** The code's id. */
    private string $codeId;

    /** @var array<string, mixed> The session, as readSession and the code's read answer it. */
    private array $session;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->log = new MemoryLogger;
        $this->app->instance(LoggerInterface::class, $this->log);
        $this->sessionId = A::id('event');
        $this->codeId = A::id('walkInCode');
        $starts = CarbonImmutable::now('UTC')->startOfDay()->addDays(7)->setTime(14, 0);
        $this->session = C::session('event', 'Sample class', $starts, [
            'dateOfBirthAsked' => false, 'pricingLevels' => PricingLevelAnswers::one(C::money(0), C::money(0), null),
        ]);
        $this->api->fallback('GET', '/api/v1/sessions/'.$this->sessionId, 200, $this->session);
    }

    public function test_straight_after_the_landing_the_secret_is_kept_in_the_codes_place_alone(): void
    {
        $this->scriptCode('open');

        $landed = $this->land();

        $this->assertKeptNowhere($landed);
        $this->assertSame(self::SECRET, session(WalkInCodes::SESSION)[$this->sessionId]['secret'] ?? null);
    }

    public function test_an_open_code_lands_on_the_events_page_with_no_referrer_and_its_secret_kept_in_the_session_alone(): void
    {
        $this->scriptCode('open');

        $landed = $this->land()->assertRedirect('/sessions/'.$this->sessionId)->assertHeader('Referrer-Policy', 'no-referrer');
        $page = $this->get($this->sessionPage('/sessions/'.$this->sessionId))->assertOk()->assertSee(ShowSession::WALK_IN_LINE);
        $modal = $this->get($this->sessionPage('/sessions/'.$this->sessionId), ['MH-Modal' => '1'])->assertOk();

        $this->assertKeptNowhere($landed, $page, $modal);
        $this->assertSame(self::SECRET, session(WalkInCodes::SESSION)[$this->sessionId]['secret'] ?? null, 'The secret is kept for the calls that register.');
    }

    public function test_a_code_that_does_not_work_keeps_its_secret_nowhere(): void
    {
        $this->scriptCode('used');

        $landed = $this->get('/walk-in?code='.$this->codeId.'&secret='.self::SECRET)->assertOk()->assertSee('data-testid="walkInNotWorking"', false)->assertHeader('Referrer-Policy', 'no-referrer');

        $this->assertKeptNowhere($landed);
        $this->assertNull(session(WalkInCodes::SESSION));
    }

    public function test_a_member_who_registers_with_the_code_keeps_its_secret_nowhere_and_the_code_is_forgotten(): void
    {
        $this->signInAsMember();
        $this->scriptCode('open', ['price' => ['amount' => 0, 'currency' => 'USD'], 'yours' => ['mayRegister' => true, 'missing' => null, 'toSign' => [], 'others' => []]]);
        $landed = $this->land();
        $this->api->respond('POST', '/api/v1/people/'.$this->personId.'/registrations', 201, ['registrations' => [self::registration()], 'charge' => null]);

        $pressed = $this->post('/sessions/'.$this->sessionId.'/registrations', ['idempotencyKey' => str_repeat('d', 32), 'walkInAmount' => '0 USD'])->assertStatus(303);
        $this->registered();
        $this->scriptCode('used', ['yours' => ['mayRegister' => false, 'missing' => ['code' => 'alreadyRegistered', 'words' => 'You are registered already.'], 'toSign' => [], 'others' => []]]);
        $page = $this->get($this->sessionPage('/sessions/'.$this->sessionId))->assertOk()->assertSee(ShowSession::ON_ROSTER);

        $this->assertKeptNowhere($landed, $pressed, $page);
        $this->assertSame([], session(WalkInCodes::SESSION));
    }

    public function test_a_refused_code_keeps_its_secret_nowhere_and_is_forgotten(): void
    {
        $this->scriptCode('open');
        $landed = $this->land();
        $this->api->respond('POST', '/api/v1/sessions/'.$this->sessionId.'/purchases', 422, A::refusal('walkInCodeRefused', 'This code no longer works. Ask the instructor for a new one.'));

        $pressed = $this->post('/sessions/'.$this->sessionId.'/purchases', ['idempotencyKey' => str_repeat('a', 32), 'name' => 'Sample Person', 'email' => 'person@example.org', 'emailConfirmation' => 'person@example.org'])->assertStatus(303);
        $page = $this->get($this->sessionPage('/sessions/'.$this->sessionId))->assertOk()->assertSee('Ask the instructor for a new one.');

        $this->assertSame(['id' => $this->codeId, 'secret' => self::SECRET], $this->api->callsTo('POST', '/api/v1/sessions/'.$this->sessionId.'/purchases')[0]['body']['walkInCode'] ?? null);
        $this->assertKeptNowhere($landed, $pressed, $page);
        $this->assertSame([], session(WalkInCodes::SESSION));
    }

    public function test_a_person_who_signs_in_on_the_way_keeps_the_code_and_its_secret_is_kept_nowhere_else(): void
    {
        $this->scriptCode('open', ['yours' => ['mayRegister' => true, 'missing' => null, 'toSign' => [], 'others' => []]]);
        $landed = $this->land();
        Http::fake(['https://api.mh.test/oauth/token' => Http::response(['token_type' => 'Bearer', 'expires_in' => 600, 'access_token' => 'personToken', 'refresh_token' => 'renewalValue'])]);
        $this->api->respondWithHeaders('POST', '/api/v1/frontendSignIns/passwords', 200, ['state' => 'signedIn'], ['MH-Browser-Session' => 'aNewBrowserHandleOfFortyLettersAndDig456']);
        $this->api->respond('POST', '/api/v1/frontendSignIns/codes', 200, ['code' => 'theCode', 'secondFactorSetUpDue' => false]);

        $signedIn = $this->post('/sign-in/password', ['address' => 'member@example.org', 'password' => 'aPasswordTyped', 'returnTo' => '/sessions/'.$this->sessionId])
            ->assertStatus(303)->assertRedirect('/sessions/'.$this->sessionId);
        $this->assertNotNull($this->app->make(SessionSignInStore::class)->grant());
        $this->assertSame(['id' => $this->codeId, 'secret' => self::SECRET], array_intersect_key(session(WalkInCodes::SESSION)[$this->sessionId] ?? [], ['id' => 1, 'etag' => '"r074728cf518334af5e17d3b9aa60d181"', 'secret' => 1]), 'The code is kept across the sign-in.');
        $this->api->respond('GET', '/api/v1/tokens/current', 200, A::currentToken($this->personId, $this->signInSessionId));
        $this->api->respond('GET', '/api/v1/people/'.$this->personId, 200, self::personResponse($this->personId, self::agreementsIncluded([])));
        $page = $this->get($this->sessionPage('/sessions/'.$this->sessionId))->assertOk()->assertSee(ShowSession::WALK_IN_LINE);

        $this->assertStringContainsString('>Register</button>', (string) $page->getContent(), 'The member registers there with the code.');
        $this->assertKeptNowhere($landed, $signedIn, $page);
    }

    /**
     * Open the code's address, as the card draws it.
     *
     * @return TestResponse<PageResponse>
     */
    private function land(): TestResponse
    {
        return $this->get('/walk-in?code='.$this->codeId.'&secret='.self::SECRET)->assertStatus(303);
    }

    /**
     * Script the code's read.
     *
     * @param  string  $status  How it stands.
     * @param  array<string, mixed>  $fields  Fields in place of the defaults.
     */
    private function scriptCode(string $status, array $fields = []): void
    {
        $this->api->fallback('GET', '/api/v1/walkInCodes/'.$this->codeId, 200, [
            'id' => $this->codeId,
            'etag' => '"rd95b929fd662979c98c73bb15251ad88"', 'sessionId' => $this->sessionId, 'createdAt' => A::MOMENT,
            'expiresAt' => CarbonImmutable::now('UTC')->addMinutes(10)->format('Y-m-d\TH:i:s\Z'), 'status' => $status, 'session' => $this->session, ...$fields,
        ]);
    }

    /**
     * Script the session as the server answers it once the member is registered.
     */
    private function registered(): void
    {
        $starts = CarbonImmutable::now('UTC')->startOfDay()->addDays(7)->setTime(14, 0);
        $this->session = C::session('event', 'Sample class', $starts, [
            'priceFor' => 'member', 'pricingLevels' => PricingLevelAnswers::one(C::money(0), C::money(0), null),
            'yours' => ['registration' => C::yoursRegistration(A::id('registration')), 'mayRegister' => false, 'missing' => null, 'toSign' => [],
                'paymentUnderWay' => false, 'waitlistEntry' => null, 'mayMoveOrCancel' => false, 'mayMessage' => false, 'maySetLinks' => false, 'mayTakeAttendance' => false, 'maySubmitAttendance' => false],
        ]);
        $this->api->fallback('GET', '/api/v1/sessions/'.$this->sessionId, 200, $this->session);
    }

    /**
     * A confirmed registration as the server answers it.
     *
     * @return array<string, mixed>
     */
    private static function registration(): array
    {
        return [
            'id' => A::id('registration'),
            'etag' => '"rdf645ff6253e95168a266c70478a6bc2"', 'session' => ['id' => A::id('event'), 'etag' => '"rd906088cc8ca4faef968ce9b559e01dc"', 'name' => 'Sample class'],
            'person' => A::personSummary('signedIn', 'Sample Member'), 'registeredBy' => A::personSummary('signedIn', 'Sample Member'), 'registeredByIntegrationKey' => null,
            'state' => 'confirmed', 'priceFor' => 'member', 'price' => C::money(0), 'invoiceId' => null, 'withoutCharge' => false,
            'reason' => null, 'createdAt' => A::MOMENT, 'confirmedAt' => A::MOMENT, 'canceledAt' => null, 'pricingLevel' => PricingLevelAnswers::summary(), 'cancelReason' => null, 'fullRefundUntil' => null,
            'mayCancel' => true, 'sessionStartsAt' => '2030-01-15T09:30:00Z', 'mayCancelUntil' => '2030-01-15T09:30:00Z', 'mayChangePricingLevel' => false, 'mayMessage' => false, 'mayMessageUntil' => null, 'messageCount' => 0, 'pricingLevelChangeUntil' => null, 'materialsFeeKeptFrom' => null, 'guestCount' => 0, 'restsOn' => [], 'linked' => [], 'noShow' => null, 'sessionReview' => null, 'passIssuedAt' => null, 'checkedInAt' => null, 'attendance' => null, 'completedAt' => null, 'notCompletedAt' => null,
        ];
    }

    /**
     * The secret is in no address a page went on to, no page's markup or headers, the session's old
     * input, any key of the session but the codes kept, or the log.
     *
     * @param  TestResponse<PageResponse>  ...$pages  The answers given.
     */
    private function assertKeptNowhere(TestResponse ...$pages): void
    {
        foreach ($pages as $page) {
            $this->assertStringNotContainsString(self::SECRET, (string) $page->headers->get('Location'), 'Not in an address gone on to.');
            $this->assertStringNotContainsString(self::SECRET, (string) $page->headers, 'Not in a header.');
            $this->assertStringNotContainsString(self::SECRET, (string) $page->getContent(), 'Not in a page.');
        }
        $sessionStore = $this->app['session.store']->all();
        $this->assertStringNotContainsString(self::SECRET, serialize($this->app['session.store']->getOldInput()), 'Not in the old input.');
        Arr::forget($sessionStore, WalkInCodes::SESSION);
        $this->assertStringNotContainsString(self::SECRET, serialize($sessionStore), 'Not in the session but where the code is kept.');
        $logged = '';
        foreach ($this->log->entries() as $entry) {
            $logged .= $entry['message']."\n".print_r($entry['context'], true);
        }
        $this->assertStringNotContainsString(self::SECRET, $logged, 'Not in the log.');
    }
}
