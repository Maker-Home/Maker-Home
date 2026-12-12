<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\ApiClient\ApiClient;
use App\ApiClient\ApiPool;
use App\ApiClient\ApiTransport;
use App\ApiClient\MailingListViewList;
use App\ApiClient\Organization;
use App\Enums\EnvironmentName;
use App\Http\Middleware\CarryApiCalls;
use App\Services\Api\ApiCallLog;
use App\Services\Api\RecordingApiTransport;
use App\Services\DevBar\DevBarChoice;
use App\Services\SignIn\SessionSignInStore;
use App\Support\Api\ApiCallRecord;
use App\Support\FrontendWiring;
use App\Support\SignIn\TokenGrant;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Route;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\ScriptedApi;
use Tests\TestCase;

/**
 * The development bar (docs/design.md D236, R571, section 5.4): every page of a signed-in person who has
 * it on ends with the list of the calls it made to the API, from the one recorder, with the operation, the
 * call, the status and a refusal's code, the time and the server's id for the call; a form's post that
 * redirects shows its calls on the next page and on no page after. It shows no secret, no body, no
 * header's value and no query value. A call sent with others in one round says so, and the summary gives
 * the time the page waited beside the sum of the calls' times. It is on from the start on a development
 * site and off on a production one, and drawn on either for a person who turned it on, and on neither for
 * one who turned it off; on either, each line opens its call. A page for nobody signed in draws
 * none, and keeps nothing for the next page.
 */
final class DevBarTest extends TestCase
{
    /** The organization the public home reads. */
    private const array ORGANIZATION = ['etag' => '"r04a6e322c9783cce3bd4d2ed6af06105"', 'name' => 'Sample organization', 'timeZone' => 'UTC', 'currency' => 'USD', 'securityContact' => null, 'headline' => '', 'introduction' => '', 'reasonsToJoin' => null, 'aboutTeaching' => null, 'postalAddress' => [], 'ageBands' => [0, 16, 18], 'notSet' => [], 'waitlistMode' => 'everyone', 'calendarFeedAddress' => 'https://server.example.org/api/v1/calendarFeed', 'readsAccessCards' => false, 'checkoutChallengeRequired' => false, 'referralsOn' => false, 'doorUnlockMaxSeconds' => 28800, 'gravatarEnabled' => true, 'feedbackButton' => true, 'adminMessageSender' => 'The admins', 'firstTermStartsWithinDays' => 60, 'adminMessageSentAs' => 'organization'];

    /** The scripted API. */
    private ScriptedApi $api;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->api = (new ScriptedApi)
            ->always('GET', '/api/v1/eventCategories', 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => null])
            ->always('GET', '/api/v1/announcements', 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => null])
            ->always('GET', '/api/v1/events', 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => null])
            ->always('GET', '/api/v1/areaBusyTimes', 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => null])
            ->always('GET', '/api/v1/mailingLists', 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => null])
            ->always('GET', '/api/v1/organization', 200, self::ORGANIZATION);
        $this->app->instance(ApiTransport::class, $this->api);
        Route::middleware('web')->post('/aFormThatRedirects', function (): RedirectResponse {
            $this->app->make(ApiClient::class)->readOrganization();

            return redirect('/');
        });
        Route::middleware('web')->get('/aSignedInPage', function (): string {
            $this->app->make(ApiClient::class)->readOrganization();
            $this->app->make(ApiClient::class)->listEvents(from: '2030-01-01T00:00:00Z', limit: 5);

            return Blade::render('<x-layouts.page title="A page">A page</x-layouts.page>');
        });
    }

    public function test_a_page_on_a_development_site_ends_with_each_call_it_made_and_no_query_value(): void
    {
        $this->app->instance(EnvironmentName::class, EnvironmentName::Local);
        $this->signIn();

        $html = (string) $this->get('/aSignedInPage')->assertOk()->getContent();

        $bar = self::bar($html);
        $made = count($this->api->calls);
        $this->assertGreaterThanOrEqual(2, $made, 'The page read the organization and the events.');
        $this->assertSame($made, substr_count($bar, 'data-testid="devBarCall"'), 'One line for each call the page made.');
        $this->assertStringContainsString($made.' calls to the member system,', $bar);
        $this->assertStringContainsString('<span class="mh-devbar__operation">readOrganization</span>', $bar);
        $this->assertStringContainsString('GET /api/v1/organization', $bar);
        $this->assertStringContainsString('Response 200', $bar);
        $events = $this->api->callsTo('GET', '/api/v1/events')[0];
        $this->assertNotSame([], $events['query'], 'The calendar\'s call carries a query.');
        $this->assertStringContainsString('GET /api/v1/events?'.implode('&amp;', array_keys($events['query'])), $bar, 'A query is shown by its names.');
        foreach ($events['query'] as $value) {
            $this->assertStringNotContainsString('='.urlencode($value), $bar);
            $this->assertStringNotContainsString('>'.$value.'<', $bar, 'No query value is shown.');
        }
        $this->assertStringContainsString('<script src="/assets/devBar.js?v=', $html);
        $this->assertStringContainsString('<link rel="stylesheet" href="/assets/devBar.css?v=', $html);
        $this->assertStringNotContainsString(' style=', $bar);
        $this->assertStringNotContainsString('<script>', $html);
    }

    public function test_a_refused_call_is_marked_with_its_code_and_the_bar_holds_no_secret_header_or_body(): void
    {
        $this->app->instance(EnvironmentName::class, EnvironmentName::Local);
        $secrets = ['query' => 'querySecret'.bin2hex(random_bytes(6)), 'password' => 'passwordSecret'.bin2hex(random_bytes(6)),
            'key' => 'keySecret'.bin2hex(random_bytes(6)), 'token' => 'tokenSecret'.bin2hex(random_bytes(6)), 'answer' => 'answerSecret'.bin2hex(random_bytes(6))];
        $this->api->respondOutsideTheContract('POST', '/api/v1/signIn/password', 401, ['error' => ['code' => 'noCredential', 'message' => $secrets['answer'], 'devMessage' => $secrets['answer'], 'fields' => new \stdClass]]);
        $log = $this->app->make(ApiCallLog::class);
        $log->begin([]);
        $recorder = new RecordingApiTransport($this->api, $log);

        $recorder->send('POST', '/api/v1/signIn/password', ['code' => $secrets['query']], ['password' => $secrets['password']], ['Idempotency-Key' => $secrets['key'], 'Authorization' => 'Bearer '.$secrets['token']]);
        $bar = Blade::render('<x-feature::shell.dev-bar />');

        $this->assertSame($secrets['password'], $this->api->calls[0]['body']['password'] ?? null, 'The call carried each secret through the recorder.');
        $this->assertStringContainsString('POST /api/v1/signIn/password?code', $bar);
        $this->assertStringContainsString('Response 401, refused: <code>noCredential</code>', $bar);
        $this->assertStringContainsString('mh-devbar--failed', $bar, 'The strip is marked where a call was refused.');
        $this->assertStringContainsString('1 refused or failed', $bar);
        foreach ($secrets as $secret) {
            $this->assertStringNotContainsString($secret, $bar);
        }
    }

    public function test_the_server_s_id_for_a_call_is_shown_so_its_log_lines_can_be_found(): void
    {
        $this->app->instance(EnvironmentName::class, EnvironmentName::Local);
        $this->api->respondWithHeaders('GET', '/api/v1/health', 200, ['etag' => '"r54506b733c22f93dfc50c2b8804c61ef"', 'status' => 'ok'], ['MH-Request-Id' => 'serverIdOfTheCall']);
        $log = $this->app->make(ApiCallLog::class);
        $log->begin([]);

        (new RecordingApiTransport($this->api, $log))->send('GET', '/api/v1/health', [], null, []);

        $this->assertStringContainsString('Request id <code>serverIdOfTheCall</code>', Blade::render('<x-feature::shell.dev-bar />'));
    }

    public function test_a_call_shows_the_server_s_time_and_statements_and_the_totals_add_them_up(): void
    {
        $this->app->instance(EnvironmentName::class, EnvironmentName::Local);
        $health = ['etag' => '"r54506b733c22f93dfc50c2b8804c61ef"', 'status' => 'ok'];
        $this->api->respondWithHeaders('GET', '/api/v1/health', 200, $health, ['Server-Timing' => 'boot;dur=10.2, app;dur=30.1, db;dur=2.5;desc="3 statements", mem;desc="8 MB"']);
        $this->api->respondWithHeaders('GET', '/api/v1/health', 200, $health, ['Server-Timing' => 'boot;dur=9.8, app;dur=19.9, db;dur=1.0;desc="2 statements", mem;desc="8 MB"']);
        $log = $this->app->make(ApiCallLog::class);
        $log->begin([]);
        $recorder = new RecordingApiTransport($this->api, $log);

        $recorder->send('GET', '/api/v1/health', [], null, []);
        $recorder->send('GET', '/api/v1/health', [], null, []);
        $bar = Blade::render('<x-feature::shell.dev-bar />');

        $this->assertStringContainsString('server 40 ms (boot 10) · db 2.5 ms / 3 stmts', $bar);
        $this->assertStringContainsString('server 30 ms (boot 10) · db 1.0 ms / 2 stmts', $bar);
        $this->assertMatchesRegularExpression('/2 calls · server 70 ms · db 3\.5 ms \/ 5 stmts · page − server = [\d,]+ ms/', $bar);
    }

    public function test_calls_sent_together_say_so_and_the_summary_gives_the_time_waited_beside_the_sum(): void
    {
        $this->app->instance(EnvironmentName::class, EnvironmentName::Local);
        $this->app->make(ApiCallLog::class)->begin([]);
        $pool = $this->app->make(ApiPool::class);
        $this->assertSame($pool, $this->app->make(ApiPool::class), 'The request has one pool.');

        $organization = $pool->readOrganization();
        $pool->listEventCategories();
        $pool->send();
        $mailingLists = $pool->listMailingLists()->answer();
        $this->app->make(ApiClient::class)->listAnnouncements();

        $this->assertInstanceOf(Organization::class, $organization->answer());
        $this->assertInstanceOf(MailingListViewList::class, $mailingLists);
        $this->assertSame([['readOrganization', 'listEventCategories'], ['listMailingLists']], $this->api->sentTogether);
        $calls = $this->app->make(ApiCallLog::class)->made();
        $this->assertSame(['readOrganization', 'listEventCategories', 'listMailingLists', 'listAnnouncements'], array_map(static fn (ApiCallRecord $call): string => $call->operation, $calls));
        $bar = Blade::render('<x-feature::shell.dev-bar />');
        $this->assertSame(2, substr_count($bar, 'Sent with 1 other'));
        $this->assertSame(1, substr_count($bar, 'Sent alone'), 'A call sent from the pool by its answer, alone, is marked.');
        $this->assertSame(3, substr_count($bar, 'data-testid="devBarCallRound"'), 'A call sent through the client says nothing of a round.');
        $this->assertMatchesRegularExpression('/4 calls to the member system, [0-9,]+ ms waiting, [0-9,]+ ms in all/', $bar);
        $this->app->forgetScopedInstances();
        $this->assertNotSame($pool, $this->app->make(ApiPool::class), 'The next request has a pool of its own.');
    }

    public function test_the_calls_of_a_form_that_redirects_are_shown_on_the_next_page_alone(): void
    {
        $this->app->instance(EnvironmentName::class, EnvironmentName::Local);
        $this->signIn();

        $this->post('/aFormThatRedirects')->assertRedirect('/');
        $this->assertCount(1, (array) session(CarryApiCalls::SESSION_KEY), 'The post keeps its one call for the next page.');
        $before = count($this->api->calls);
        $next = self::bar((string) $this->get('/aSignedInPage')->assertOk()->getContent());
        $madeByNext = count($this->api->calls) - $before;
        $after = self::bar((string) $this->get('/aSignedInPage')->assertOk()->getContent());
        $madeByAfter = count($this->api->calls) - $before - $madeByNext;

        $this->assertSame(1 + $madeByNext, substr_count($next, 'data-testid="devBarCall"'), 'The post\'s call, then the page\'s own.');
        $this->assertSame(1, substr_count($next, 'Made before the page that sent you here'));
        $this->assertGreaterThan(0, $madeByAfter);
        $this->assertSame($madeByAfter, substr_count($after, 'data-testid="devBarCall"'), 'The page after shows its own calls alone.');
        $this->assertStringNotContainsString('Made before the page that sent you here', $after);
        $this->assertNull(session(CarryApiCalls::SESSION_KEY));
    }

    public function test_a_production_site_draws_no_bar_from_the_start_nor_keeps_calls_for_the_next_page(): void
    {
        $this->onProduction();
        $this->signIn();

        $html = (string) $this->get('/aSignedInPage')->assertOk()->getContent();
        $this->post('/aFormThatRedirects')->assertRedirect('/');

        $this->assertNull(session(CarryApiCalls::SESSION_KEY), 'Nothing is kept for the next page.');
        $this->assertStringNotContainsString('data-mh-devbar', $html);
        $this->assertStringNotContainsString('devBar.js', $html);
        $this->assertStringNotContainsString('devBar.css', $html);
        $this->assertStringContainsString('data-testid="sourceLink"', $html, 'The page itself was drawn.');
    }

    public function test_a_production_site_draws_the_bar_for_a_person_who_turned_it_on_and_each_line_opens_its_call(): void
    {
        $this->onProduction();
        $this->signIn();
        $this->withSession([DevBarChoice::CHECKED => true]);

        $html = (string) $this->withCookie(DevBarChoice::COOKIE, DevBarChoice::ON)->get('/aSignedInPage')->assertOk()->getContent();

        $bar = self::bar($html);
        $this->assertSame(count($this->api->calls), substr_count($bar, 'data-testid="devBarCall"'), 'One line for each call the page made.');
        $this->assertSame(count($this->api->calls), substr_count($bar, 'data-testid="devBarCallOpen"'), 'Each line opens its call, on a production site as on a development one.');
        $this->assertStringContainsString('<script src="/assets/devBar.js?v=', $html);
        $this->assertCount(count($this->api->calls), $this->app->make(ApiCallLog::class)->kept());
    }

    public function test_a_development_site_draws_no_bar_for_a_person_who_turned_it_off(): void
    {
        $this->app->instance(EnvironmentName::class, EnvironmentName::Local);
        $this->signIn();
        $this->withSession([DevBarChoice::CHECKED => true]);

        $html = (string) $this->withCookie(DevBarChoice::COOKIE, DevBarChoice::OFF)->get('/aSignedInPage')->assertOk()->getContent();

        $this->assertStringNotContainsString('data-mh-devbar', $html);
        $this->assertStringNotContainsString('devBar.js', $html);
    }

    public function test_a_page_for_nobody_signed_in_draws_no_bar_whatever_the_cookie_says_and_keeps_nothing_for_the_next(): void
    {
        $this->app->instance(EnvironmentName::class, EnvironmentName::Local);

        $html = (string) $this->withCookie(DevBarChoice::COOKIE, DevBarChoice::ON)->get('/')->assertOk()->getContent();
        $this->post('/aFormThatRedirects')->assertRedirect('/');

        $this->assertStringNotContainsString('data-mh-devbar', $html);
        $this->assertStringNotContainsString('devBar.css', $html);
        $this->assertNull(session(CarryApiCalls::SESSION_KEY));
    }

    /**
     * Sign a person in, whose read of who is calling the API answers on every page.
     */
    private function signIn(): void
    {
        $this->withSession([SessionSignInStore::GRANT => (new TokenGrant('access', 'refresh', time() + 600))->toArray()]);
        $this->api->always('GET', '/api/v1/tokens/current', 200, A::currentToken('PersonId00000000000001', 'SessionId0000000000001'));
    }

    /**
     * Run the frontend as a production site.
     */
    private function onProduction(): void
    {
        $this->app->instance(EnvironmentName::class, EnvironmentName::Production);
        $this->app->instance(FrontendWiring::class, FrontendWiring::fromConfiguration([...config('frontend'), 'frontend_addresses' => 'http://localhost']));
    }

    /**
     * The bar's own markup in a page.
     *
     * @param  string  $html  The page.
     */
    private static function bar(string $html): string
    {
        $start = strpos($html, '<section class="mh-devbar');
        self::assertNotFalse($start, 'The page ends with the bar.');

        return substr($html, $start, (int) strpos($html, '</section>', $start) - $start);
    }
}
