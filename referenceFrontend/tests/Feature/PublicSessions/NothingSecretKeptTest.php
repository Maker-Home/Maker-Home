<?php

declare(strict_types=1);

namespace Tests\Feature\PublicSessions;

use App\ApiClient\ApiTransport;
use App\Services\Api\BrowserHandle;
use App\Services\SignIn\SessionSignInStore;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Response;
use Illuminate\Session\EncryptedStore;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response as PageResponse;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\CalendarAnswers;
use Tests\Support\MemoryLogger;
use Tests\Support\PricingLevelAnswers;
use Tests\Support\RespondsTogetherInTurn;
use Tests\Support\RoutedApiTransport;
use Tests\TestCase;

/**
 * What a person types into the sign-in form on a session's page passes through and is kept nowhere
 * (docs/design.md LOG-3, SEC-18, SEC-19, D199): the form is an ordinary one to /sign-in/password that
 * comes back to the session, and neither the address nor the password typed is in the session's entry as
 * it is written to its store, in the log, in a page drawn after, the session's page opened in the modal
 * included, or in the fields the session flashes, whether the server signed the person in, refused, or
 * the call failed. A refusal is drawn on the session's page in the server's words, above an empty form.
 */
final class NothingSecretKeptTest extends TestCase
{
    /** A typed password. */
    private const string PASSWORD = 'anEventPagePasswordNeverKept';

    /** A typed address. */
    private const string ADDRESS = 'session.page.person@example.org';

    /** Where the frontend signs a person in with a password. */
    private const string PASSWORDS = '/api/v1/frontendSignIns/passwords';

    /** The token address. */
    private const string TOKEN_URL = 'https://api.mh.test/oauth/token';

    /** The browser handle the server answers a password with, which a sign-in it made is held by. */
    private const string NEW_HANDLE = 'aNewBrowserHandleOfFortyLettersAndDig456';

    /** The frontend's log. */
    private MemoryLogger $log;

    /** The API, scripted by route. */
    private RoutedApiTransport $api;

    /** The session's id. */
    private string $sessionId;

    public function test_a_refused_sign_in_comes_back_to_the_event_with_the_servers_words_above_an_empty_form_and_keeps_nothing_typed(): void
    {
        $this->api->respond('POST', self::PASSWORDS, 422, A::refusal('signInRefused', 'That address and password do not go together.'));

        $refused = $this->withCookie(BrowserHandle::COOKIE, 'aBrowserHandleOfFortyLettersAndDigits123')
            ->post('/sign-in/password', ['address' => self::ADDRESS, 'password' => self::PASSWORD, 'returnTo' => $this->path()]);
        $refused->assertStatus(303)->assertRedirect($this->path());
        $this->assertSame(['address' => self::ADDRESS, 'password' => self::PASSWORD], $this->api->callsTo('POST', self::PASSWORDS)[0]['body'], 'What was typed was passed on.');

        $page = $this->get($this->sessionPage($this->path()))->assertOk();
        $this->assertMatchesRegularExpression('#data-testid="signInError" data-code="signInRefused">\s*<h3 class="alert-title h4">That address and password do not go together.</h3>#', (string) $page->getContent());
        $this->assertStringContainsString('id="eventSignInAddress" name="address" value=""', (string) $page->getContent());
        $this->assertStringContainsString('id="eventSignInPassword" name="password" value=""', (string) $page->getContent());
        $modal = $this->get($this->sessionPage($this->path()), ['MH-Modal' => '1'])->assertOk();

        $this->assertNull(session(SessionSignInStore::GRANT));
        $this->assertKeptNowhere($refused, $page, $modal);
    }

    public function test_a_sign_in_that_succeeds_comes_back_to_the_event_and_keeps_nothing_typed(): void
    {
        Http::fake([self::TOKEN_URL => Http::response(['token_type' => 'Bearer', 'expires_in' => 600, 'access_token' => 'personToken', 'refresh_token' => 'renewalValue'])]);
        $this->api->respondWithHeaders('POST', self::PASSWORDS, 200, ['state' => 'signedIn'], ['MH-Browser-Session' => self::NEW_HANDLE]);
        $this->api->respond('POST', '/api/v1/frontendSignIns/codes', 200, ['code' => 'theCode', 'secondFactorSetUpDue' => false]);

        $signedIn = $this->post('/sign-in/password', ['address' => self::ADDRESS, 'password' => self::PASSWORD, 'returnTo' => $this->path()]);

        $signedIn->assertStatus(303)->assertRedirect($this->path());
        $this->assertSame('personToken', $this->app->make(SessionSignInStore::class)->grant()?->accessToken);
        $this->assertKeptNowhere($signedIn);
    }

    public function test_a_sign_in_whose_call_fails_is_the_plain_error_page_and_keeps_nothing_typed(): void
    {
        config(['app.debug' => true]);
        $this->app->instance(ApiTransport::class, new class implements ApiTransport
        {
            use RespondsTogetherInTurn;

            /**
             * Fail.
             *
             * @param  string  $method  The HTTP method.
             * @param  string  $path  The path.
             * @param  array<string, string>  $query  The query's fields.
             * @param  array<string, mixed>|string|null  $body  The body.
             * @param  array<string, string>  $headers  The operation's headers.
             *
             * @throws \RuntimeException Always.
             */
            #[\Override]
            public function send(string $method, string $path, array $query, #[\SensitiveParameter] array|string|null $body, array $headers): Response
            {
                throw new \RuntimeException('The API failed in a test.');
            }
        });

        $failed = $this->post('/sign-in/password', ['address' => self::ADDRESS, 'password' => self::PASSWORD, 'returnTo' => $this->path()]);

        $failed->assertStatus(500)->assertSee('data-testid="errorPage"', false);
        $this->assertNotSame([], $this->log->entries(), 'The failure was reported.');
        $this->assertKeptNowhere($failed);
    }

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->log = new MemoryLogger;
        $this->app->instance(LoggerInterface::class, $this->log);
        $this->api = new RoutedApiTransport;
        $this->api->fallback('GET', '/api/v1/organization', 200, A::organization('UTC'));
        $this->api->fallback('GET', '/api/v1/categories', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/sessions', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/areaBusyTimes', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/checkoutState', 200, ['etag' => '"r951be3e8b2aebdff8be6f7858cf228b7"', 'state' => 'open', 'challenge' => null, 'pausedAt' => null, 'pauseCause' => null]);
        $this->sessionId = A::id('event');
        $starts = CarbonImmutable::now('UTC')->startOfDay()->addDays(7)->setTime(14, 0);
        $this->api->fallback('GET', '/api/v1/sessions/'.$this->sessionId, 200, CalendarAnswers::given([
            'id' => $this->sessionId,
            'etag' => '"r00734c1eccf7524a1fd1f718f1a9863b"', 'title' => 'Sample class', 'description' => 'A sample class.', 'type' => 'class', 'program' => ['id' => A::id('program'), 'etag' => '"r0e1f2a3b4c5d6e7f8a9b0c1d2e3f4a5c"', 'name' => 'Sample class'], 'categories' => [['id' => A::id('category'), 'etag' => '"rd8562cd3289114220fc4aef331a82f19"', 'name' => 'Sample category']], 'audience' => 'everyone',
            'place' => ['type' => 'area', 'area' => ['id' => A::id('area'), 'etag' => '"r2337b9f0a67cfd9ffbca4fa1124aec63"', 'name' => 'Area one'], 'address' => null, 'words' => null],
            'startsAt' => $starts->format('Y-m-d\TH:i:s\Z'), 'endsAt' => $starts->addHours(3)->format('Y-m-d\TH:i:s\Z'), 'startsOn' => $starts->format('Y-m-d'),
            'registration' => 'here', 'seats' => ['limit' => 8, 'left' => 8, 'status' => 'many', 'waitlistOpen' => false, 'reservedForWaitlistUntil' => null],
            'pricingLevels' => PricingLevelAnswers::one(['amount' => 0, 'currency' => 'USD'], ['amount' => 4000, 'currency' => 'USD'], null),
            'priceFor' => 'nonmember', 'asks' => [], 'ageLines' => [], 'whole' => true, 'agreementsAsked' => false, 'over' => false, 'move' => null, 'cancellation' => null,
            'effectiveTerms' => ['pricingLevelChangeAllowed' => false, 'keepsMaterialsFee' => false, 'cancelHoursBefore' => 24, 'cancellationFeePercent' => 100, 'registrationClosesHoursBefore' => 0], 'yours' => null,
        ]));
        $this->app->instance(ApiTransport::class, $this->api);
        Http::preventStrayRequests();
    }

    /**
     * The session's page's path.
     */
    private function path(): string
    {
        return '/sessions/'.$this->sessionId;
    }

    /**
     * Neither the address nor the password typed is in a page drawn, a page's headers, an entry of the
     * log, the session's entry as stored, or the session's flashed fields.
     *
     * @param  TestResponse<PageResponse>  ...$pages  The pages drawn.
     */
    private function assertKeptNowhere(TestResponse ...$pages): void
    {
        $stored = $this->storedEntry();
        $this->assertNotSame('', $stored, 'The session\'s entry was written, so it is searched.');
        foreach ([self::PASSWORD, self::ADDRESS] as $typed) {
            foreach ($pages as $page) {
                $this->assertStringNotContainsString($typed, (string) $page->getContent());
                $this->assertStringNotContainsString($typed, (string) $page->headers);
            }
            $this->assertStringNotContainsString($typed, $this->logged());
            $this->assertStringNotContainsString($typed, $stored);
            $this->assertStringNotContainsString($typed, serialize($this->app['session.store']->all()));
        }
        $this->assertSame([], $this->app['session.store']->getOldInput());
    }

    /**
     * Every entry of the log as text, an exception as it is reported with its trace.
     */
    private function logged(): string
    {
        $text = '';
        foreach ($this->log->entries() as $entry) {
            $text .= $entry['message']."\n";
            foreach ($entry['context'] as $field => $value) {
                $text .= $field.': '.($value instanceof \Throwable ? (string) $value : print_r($value, true))."\n";
            }
        }

        return $text;
    }

    /**
     * The session's entry as it was written to its store, decrypted.
     */
    private function storedEntry(): string
    {
        $session = $this->app->make('session.store');
        $this->assertInstanceOf(EncryptedStore::class, $session);
        $stored = $session->getHandler()->read($session->getId());
        if ($stored === false || $stored === '') {
            return '';
        }
        $entry = $session->getEncrypter()->decrypt($stored);
        $this->assertIsString($entry);

        return $entry;
    }
}
