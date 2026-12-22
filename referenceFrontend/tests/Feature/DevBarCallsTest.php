<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\ApiClient\ApiClient;
use App\ApiClient\ApiTransport;
use App\Contracts\AuthorizationServer;
use App\Enums\EnvironmentName;
use App\Http\Middleware\ContentSecurityHeaders;
use App\Services\Api\ApiCallLog;
use App\Services\Api\ApiCallStarts;
use App\Services\Api\KeptApiCalls;
use App\Services\Api\RecordingApiTransport;
use App\Services\DevBar\DevBarChoice;
use App\Services\SignIn\SessionSignInStore;
use App\Support\SignIn\TokenGrant;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Session\EncryptedStore;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Tests\Support\GivenResponses;
use Tests\Support\ScriptedApi;
use Tests\TestCase;

/**
 * A call the development bar lists, opened (docs/design.md D275, R665): its line is a link to a page of
 * the frontend's own that shows its request and its response whole, each with its headers and its body,
 * and the modal shows the same page. What is kept of the call holds no credential: the headers that carry
 * a token, a key or a cookie are kept as "hidden", and the values of the fields that hold a password, a
 * code, a token, a key or a secret are masked, in a body, nested and in a list, and in a query. A body that
 * is not text is not kept, and one over the bound is cut and says so. A call is kept on the frontend's
 * own server, for the session that made it alone, for a short time and up to a number, and signing out
 * drops it. Outside development a call's line is recorded, nothing of it is kept and the page does not
 * exist.
 */
final class DevBarCallsTest extends TestCase
{
    /** The path every call of these tests is made to. */
    private const string PATH = '/api/v1/people/PersonId/notes';

    /** The address of the token address, faked. */
    private const string TOKEN_URL = 'https://api.mh.test/oauth/token';

    /** The transport the calls are answered by. */
    private GivenResponses $responses;

    /** @var list<array{0: string, 1: string, 2: array<string, string>, 3: array<string, mixed>|string|null, 4: array<string, string>}> The calls the page makes. */
    private array $calls = [];

    /** @var array<string, string> Each secret the calls carry, by what it is. */
    private array $secrets = [];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        config(['session.kept_api_calls' => sys_get_temp_dir().'/keptApiCalls-'.bin2hex(random_bytes(8))]);
        $this->app->instance(EnvironmentName::class, EnvironmentName::Local);
        $this->withSession([SessionSignInStore::GRANT => (new TokenGrant('access', 'refresh', time() + 600))->toArray()]);
        foreach (['authorization', 'cookie', 'setCookie', 'integrationKey', 'password', 'code', 'token', 'key', 'secret', 'querySecret'] as $what) {
            $this->secrets[$what] = $what.'Secret'.bin2hex(random_bytes(6));
        }
        $this->responses = new GivenResponses([
            'Authorization' => 'Bearer '.$this->secrets['authorization'],
            'Cookie' => 'session='.$this->secrets['cookie'],
            'MH-Integration-Key' => $this->secrets['integrationKey'],
        ]);
        Route::middleware('web')->get('/aPageThatCalls', function (): string {
            $recorder = new RecordingApiTransport($this->responses, $this->app->make(ApiCallLog::class), $this->app->make(ApiCallStarts::class));
            foreach ($this->calls as [$method, $path, $query, $body, $headers]) {
                $recorder->send($method, $path, $query, $body, $headers);
            }

            return Blade::render('<x-feature::shell.dev-bar />');
        });
    }

    public function test_a_call_opened_shows_its_request_and_its_response_and_no_credential_anywhere_it_is_kept_or_drawn(): void
    {
        $this->responses->give(201, ['Content-Type' => 'application/json', 'Set-Cookie' => 'mhOther='.$this->secrets['setCookie'].'; Secure', 'MH-Request-Id' => 'serverIdOfTheCall'],
            (string) json_encode(['id' => 'NoteId', 'etag' => '"ra8c8a2fe229c0764503db6d8937893fc"', 'text' => '<script>alert("drawn")</script>', 'grant' => ['accessToken' => $this->secrets['token']]]));
        $this->calls[] = ['POST', self::PATH, ['limit' => '5', 'secret' => $this->secrets['querySecret']], [
            'note' => 'aVisibleNote',
            'password' => $this->secrets['password'],
            'confirm' => ['oneTimeCode' => $this->secrets['code']],
            'pairs' => [['token' => $this->secrets['token']], ['ApiKey' => $this->secrets['key']], ['nested' => ['Secret' => $this->secrets['secret']]]],
        ], ['Idempotency-Key' => 'theIdempotencyKey']];

        $bar = (string) $this->get('/aPageThatCalls')->assertOk()->getContent();
        $this->assertStringContainsString('href="'.$this->opened($bar)[0].'" data-mh-modal data-mh-page data-testid="devBarCallOpenId"><code>serverIdOfTheCall</code></a>', $bar, 'The request id opens the call too.');
        $page = $this->get($this->opened($bar)[0])->assertOk();
        $this->assertStringContainsString('no-store', (string) $page->headers->get('Cache-Control'), 'The page is never stored.');
        $html = (string) $page->getContent();
        $modal = (string) $this->withHeader('MH-Modal', '1')->get($this->opened($bar)[0])->assertOk()->getContent();

        $this->assertStringContainsString('data-mh-modal-body', $html, 'The modal takes the same page.');
        $this->assertStringContainsString('>Request</h2>', $html);
        $this->assertStringContainsString('>Response</h2>', $html);
        $this->assertStringContainsString('POST '.self::PATH.'?limit=5&amp;secret=hidden</code>', $html, 'The query with its values, the secret masked.');
        $this->assertStringContainsString('<code>201 Created</code>, ', $html);
        $this->assertStringContainsString('<dt>Authorization</dt>', $html);
        $this->assertStringContainsString('<dd>Bearer hidden</dd>', $html, 'The scheme stays readable.');
        $this->assertStringContainsString('<dt>Cookie</dt>', $html);
        $this->assertStringContainsString('<dt>Set-Cookie</dt>', $html);
        $this->assertStringContainsString('<dd>theIdempotencyKey</dd>', $html, 'A header that holds no credential is shown.');
        $this->assertStringContainsString('<dd>serverIdOfTheCall</dd>', $html);
        $this->assertStringContainsString('&quot;note&quot;: &quot;aVisibleNote&quot;', $html, 'A JSON body is shown indented.');
        $this->assertStringContainsString('&quot;password&quot;: &quot;hidden&quot;', $html, 'A masked field keeps its name and shows a value was there.');
        $this->assertStringContainsString('&lt;script&gt;alert(\&quot;drawn\&quot;)&lt;/script&gt;', $html, 'Markup in a response is drawn as text.');
        $this->assertStringNotContainsString('<script>alert', $html);
        $this->assertStringContainsString('data-mh-devbar-copy="devCallResponseBody"', $html, 'Each body has its Copy button.');
        $this->assertStringContainsString('data-mh-devbar-copy="devCallRequestBody"', $html);
        $kept = $this->keptText();
        $this->assertStringContainsString('aVisibleNote', $kept, 'The kept record was read.');
        foreach ($this->secrets as $what => $secret) {
            $this->assertStringNotContainsString($secret, $html, "The page holds no {$what}.");
            $this->assertStringNotContainsString($secret, $modal, "The modal's page holds no {$what}.");
            $this->assertStringNotContainsString($secret, $bar, "The bar holds no {$what}.");
            $this->assertStringNotContainsString($secret, $kept, "What is kept holds no {$what}.");
            $this->assertStringNotContainsString($secret, (string) json_encode($this->app->make('session.store')->all()), "The session holds no {$what}.");
        }
    }

    public function test_a_refused_call_opened_shows_its_refusal_s_code_and_message(): void
    {
        $this->responses->give(422, ['Content-Type' => 'application/json'], (string) json_encode(['error' => ['code' => 'invalidField', 'message' => 'The note is too long.', 'devMessage' => 'Too long.', 'fields' => ['password' => 'Use at least twelve characters.']]]));
        $this->calls[] = ['POST', self::PATH, [], ['password' => $this->secrets['password']], []];

        $html = (string) $this->get($this->opened((string) $this->get('/aPageThatCalls')->getContent())[0])->assertOk()->getContent();

        $this->assertStringContainsString('&quot;code&quot;: &quot;invalidField&quot;', $html);
        $this->assertStringContainsString('The note is too long.', $html);
        $this->assertStringContainsString('&quot;password&quot;: &quot;Use at least twelve characters.&quot;', $html, 'A refusal\'s fields show.');
        $this->assertStringContainsString('<code>422 Unprocessable Content</code>', $html);
        $this->assertStringNotContainsString($this->secrets['password'], $html);
    }

    public function test_another_session_cannot_read_a_call_the_session_that_made_it_can(): void
    {
        $this->responses->give(200, ['Content-Type' => 'application/json'], '{"items":[]}');
        $this->calls[] = ['GET', self::PATH, [], null, []];
        $link = $this->opened((string) $this->get('/aPageThatCalls')->getContent())[0];
        $own = $this->app->make('session.store')->all();

        $this->flushSession();
        $other = $this->get($link);
        $this->session($own);
        $again = $this->get($link);

        $other->assertNotFound()->assertSee('This call is no longer kept.')->assertSee('data-testid="devCallNotFound"', false);
        $again->assertOk()->assertSee('data-testid="devCall"', false);
        $this->get('/development/calls/'.bin2hex(random_bytes(16)))->assertNotFound()->assertSee('This call is no longer kept.');
    }

    public function test_a_call_past_its_time_or_past_the_number_kept_is_not_found(): void
    {
        config(['frontend.dev_bar_calls_kept' => 2]);
        foreach (range(1, 3) as $number) {
            $this->responses->give(200, ['Content-Type' => 'application/json'], '{"number":'.$number.'}');
            $this->calls[] = ['GET', self::PATH, ['page' => (string) $number], null, []];
        }
        $links = $this->opened((string) $this->get('/aPageThatCalls')->getContent());

        $this->assertCount(3, $links);
        $this->get($links[0])->assertNotFound();
        $this->get($links[1])->assertOk();
        $this->get($links[2])->assertOk();
        $this->assertCount(2, $this->keptFiles(), 'The oldest is gone from the store.');
        $this->travel(29)->minutes();
        $this->get($links[2])->assertOk();
        $this->travel(2)->minutes();
        $this->get($links[2])->assertNotFound();
        $this->assertSame([], $this->keptFiles(), 'Gone from the store at its end.');
    }

    public function test_a_body_over_the_bound_is_cut_and_says_so_and_a_file_s_body_is_not_kept(): void
    {
        config(['frontend.dev_bar_body_most_bytes' => 100]);
        $this->app->forgetInstance(ApiCallLog::class);
        $long = str_repeat('a', 250).'theEndOfTheBody';
        $photo = "\x89PNG\r\n\x1a\n".random_bytes(64).'photoMarker';
        $this->responses->give(200, ['Content-Type' => 'text/plain'], $long);
        $this->responses->give(200, ['Content-Type' => 'image/png'], $photo);
        $this->calls[] = ['GET', self::PATH, [], null, []];
        $this->calls[] = ['PUT', self::PATH, [], $photo, ['Content-Type' => 'image/png']];
        $links = $this->opened((string) $this->get('/aPageThatCalls')->getContent());

        $cut = (string) $this->get($links[0])->assertOk()->getContent();
        $file = (string) $this->get($links[1])->assertOk()->getContent();

        $this->assertStringContainsString(str_repeat('a', 100).'</code>', $cut);
        $this->assertStringContainsString('Cut short: the last 165 bytes are not kept.', $cut);
        $this->assertStringNotContainsString('theEndOfTheBody', $cut);
        $this->assertSame(2, substr_count($file, 'This body is not kept, since it is not text that can be read here: image/png, '.strlen($photo).' bytes.'), 'The request\'s and the response\'s.');
        $this->assertStringNotContainsString('photoMarker', $file);
        $this->assertStringNotContainsString('photoMarker', $this->keptText());
    }

    public function test_a_call_made_before_a_redirect_opens_the_same_way(): void
    {
        $api = (new ScriptedApi)
            ->always('GET', '/api/v1/categories', 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => null])
            ->always('GET', '/api/v1/announcements', 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => null])
            ->always('GET', '/api/v1/sessions', 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => null])
            ->always('GET', '/api/v1/areaBusyTimes', 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => null])
            ->always('GET', '/api/v1/mailingLists', 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => null])
            ->always('GET', '/api/v1/organization', 200, ['etag' => '"ra856beffb3057acb98efa5afcc9d15c2"', 'name' => 'Sample organization', 'timeZone' => 'UTC', 'currency' => 'USD', 'securityContact' => null, 'headline' => '', 'introduction' => '', 'reasonsToJoin' => null, 'aboutTeaching' => null, 'aboutMembership' => null, 'postalAddress' => [], 'ageBands' => [0, 16, 18], 'notSet' => [], 'waitlistMode' => 'everyone', 'calendarFeedUrl' => 'https://server.example.org/api/v1/calendarFeed', 'readsAccessCards' => false, 'challengeRequired' => false, 'referralsOn' => false, 'doorUnlockMaxSeconds' => 28800, 'gravatarEnabled' => true, 'feedbackButton' => true, 'adminMessageSender' => 'The admins', 'sessionTerms' => ['registrationClosesHoursBefore' => 0, 'pricingLevelChangeAllowed' => false, 'cancelHoursBefore' => 24, 'cancellationFeePercent' => 100, 'keepsMaterialsFee' => false, 'reviewsAsked' => true], 'firstTermStartsWithinDays' => 60, 'adminMessageSentAs' => 'organization']);
        $this->app->instance(ApiTransport::class, $api);
        Route::middleware('web')->post('/aFormThatRedirects', function (): RedirectResponse {
            $this->app->make(ApiClient::class)->readOrganization();

            return redirect('/aPageThatCalls');
        });

        $this->post('/aFormThatRedirects')->assertRedirect('/aPageThatCalls');
        $page = (string) $this->get('/aPageThatCalls')->assertOk()->getContent();
        $group = (int) strpos($page, 'The form that sent you here');
        $this->assertGreaterThan(0, $group, 'The calls made before the redirect stand under their own group.');
        $start = (int) strpos($page, '<tr class="mh-devbar__call', $group);
        $line = substr($page, $start, (int) strpos($page, '</tr>', $start) - $start);
        $this->assertLessThan((int) strpos($page, 'This page'), $start, 'The first line is the call made before the redirect.');

        $opened = $this->get($this->opened($line)[0])->assertOk();

        $opened->assertSee('<h1 class="mh-modal__title" id="devCallTitle">readOrganization</h1>', false);
        $opened->assertSee('GET /api/v1/organization</code>', false);
    }

    public function test_signing_out_drops_the_calls_the_session_kept(): void
    {
        Route::middleware('web')->post('/aSignOut', static function (Request $request): RedirectResponse {
            $request->session()->invalidate();

            return redirect('/aPageThatCalls');
        });
        $this->responses->give(200, ['Content-Type' => 'application/json'], '{}');
        $this->calls[] = ['GET', self::PATH, [], null, []];
        $link = $this->opened((string) $this->get('/aPageThatCalls')->getContent())[0];
        $this->assertCount(1, $this->keptFiles());

        $this->post('/aSignOut')->assertRedirect();

        $this->assertSame([], $this->keptFiles(), 'Its calls are gone from the store.');
        $this->assertNull(session(KeptApiCalls::SESSION_KEY));
        $this->get($link)->assertNotFound();
    }

    public function test_the_call_that_fetches_a_sign_in_s_token_is_not_listed_and_not_kept(): void
    {
        Http::fake([self::TOKEN_URL => Http::response(['token_type' => 'Bearer', 'expires_in' => 600, 'access_token' => $this->secrets['token'], 'refresh_token' => $this->secrets['key']])]);
        Route::middleware('web')->get('/aTokenFetched', function (): string {
            $grant = $this->app->make(AuthorizationServer::class)->exchange('theCode', 'theVerifierOfTheSignInThatIsLongEnough', 'http://localhost/sign-in/return');

            return ($grant instanceof TokenGrant ? 'fetched' : 'refused').Blade::render('<x-feature::shell.dev-bar />');
        });

        $page = (string) $this->get('/aTokenFetched')->assertOk()->getContent();

        Http::assertSentCount(1);
        $this->assertStringStartsWith('fetched', $page);
        $this->assertStringContainsString('No API calls', $page);
        $this->assertSame([], $this->keptFiles());
        $this->assertNull(session(KeptApiCalls::SESSION_KEY));
    }

    public function test_the_page_s_policy_is_the_policy_every_page_has(): void
    {
        $this->responses->give(200, ['Content-Type' => 'application/json'], '{}');
        $this->calls[] = ['GET', self::PATH, [], null, []];
        $link = $this->opened((string) $this->get('/aPageThatCalls')->getContent())[0];

        $page = $this->get($link)->assertOk();
        $home = $this->get('/components');

        $this->assertSame(ContentSecurityHeaders::POLICY, $page->headers->get(ContentSecurityHeaders::HEADER));
        $this->assertSame($home->headers->get(ContentSecurityHeaders::HEADER), $page->headers->get(ContentSecurityHeaders::HEADER));
        $html = (string) $page->getContent();
        $this->assertStringContainsString('<script src="/assets/devBar.js?v=', $html);
        $this->assertDoesNotMatchRegularExpression('/<script(?![^>]*\bsrc="\/(?!\/))/', $html, 'No inline script, and none from another host.');
        $this->assertStringNotContainsString(' style=', $html);
    }

    public function test_a_production_site_keeps_a_call_for_the_session_and_serves_its_page_as_a_development_one_does(): void
    {
        $this->app->instance(EnvironmentName::class, EnvironmentName::Production);
        $this->responses->give(200, ['Content-Type' => 'application/json'], '{"etag":"\\"r3a9c1e5b7d2f4a6c8e0b1d3f5a7c9e2b\\"","status":"ok"}');
        $this->app->instance(ApiTransport::class, $this->responses);
        $this->withSession([DevBarChoice::CHECKED => true]);
        Route::middleware('web')->get('/aProductionPage', function (): string {
            $this->app->make(ApiClient::class)->readHealth();

            return 'drawn';
        });

        $this->withCookie(DevBarChoice::COOKIE, DevBarChoice::ON)->get('/aProductionPage')->assertOk()->assertSee('drawn');

        $shown = $this->app->make(ApiCallLog::class)->shown();
        $this->assertCount(1, $shown);
        $this->assertNotNull($shown[0]->keptId, 'The line is given an id to open.');
        $this->assertCount(1, $this->keptFiles(), 'The call is kept for the session.');
        $this->responses->give(200, ['Content-Type' => 'application/json'], '{"etag":"\\"ra856beffb3057acb98efa5afcc9d15c2\\"","name":"Sample organization","timeZone":"UTC","currency":"USD","securityContact":null}');
        $this->get('/development/calls/'.$shown[0]->keptId)->assertOk()->assertSee('GET /api/v1/health');
    }

    /**
     * The addresses the bar's lines open, in order.
     *
     * @param  string  $bar  The bar, or a part of it.
     * @return list<string>
     */
    private function opened(string $bar): array
    {
        preg_match_all('#href="(http://localhost/development/calls/[0-9a-f]{32})" data-mh-modal data-mh-page data-testid="devBarCallOpen"#', $bar, $found);
        $this->assertNotSame([], $found[1], 'A line of the bar opens its call.');

        return $found[1];
    }

    /**
     * The files of the store of kept calls.
     *
     * @return list<string>
     */
    private function keptFiles(): array
    {
        $folder = config('session.kept_api_calls');

        return is_string($folder) ? (glob($folder.'/*') ?: []) : [];
    }

    /**
     * Everything the store of kept calls holds, decrypted, as one text.
     */
    private function keptText(): string
    {
        $session = $this->app->make('session.store');
        $this->assertInstanceOf(EncryptedStore::class, $session, 'The kept calls are encrypted with the key the session store uses.');
        $encrypter = $session->getEncrypter();
        $files = $this->keptFiles();
        $this->assertNotSame([], $files, 'The call was kept.');
        $text = '';
        foreach ($files as $file) {
            $text .= json_encode($encrypter->decrypt((string) file_get_contents($file)));
        }

        return $text;
    }
}
