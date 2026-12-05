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
use App\Support\Api\ApiCallRecord;
use App\Support\FrontendWiring;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Route;
use Tests\Support\ScriptedApi;
use Tests\TestCase;

/**
 * The development bar (docs/design.md D236, R571): on a development site every page ends with the list
 * of the calls it made to the API, from the one recorder, with the operation, the call, the status and
 * a refusal's code, the time and the server's id for the call; a form's post that redirects shows its
 * calls on the next page and on no page after. It shows no secret, no body, no header's value and no
 * query value. A call sent with others in one round says so, and the summary gives the time the page
 * waited beside the sum of the calls' times. On a production site nothing is recorded and nothing is
 * drawn.
 */
final class DevBarTest extends TestCase
{
    /** The organization the public home reads. */
    private const array ORGANIZATION = ['etag' => '"r04a6e322c9783cce3bd4d2ed6af06105"', 'name' => 'Sample organization', 'timeZone' => 'UTC', 'currency' => 'USD', 'securityContact' => null, 'headline' => '', 'introduction' => '', 'reasonsToJoin' => null, 'aboutTeaching' => null, 'ageBands' => [0, 16, 18], 'notSet' => [], 'waitlistMode' => 'everyone', 'calendarFeedAddress' => 'https://server.example.org/api/v1/calendarFeed', 'readsAccessCards' => false, 'checkoutChallengeRequired' => false, 'referralsOn' => false, 'doorUnlockMaxSeconds' => 28800, 'gravatarEnabled' => true, 'feedbackButton' => true, 'adminMessageSender' => 'The admins', 'adminMessageSentAs' => 'organization'];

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
    }

    public function test_a_page_on_a_development_site_ends_with_each_call_it_made_and_no_query_value(): void
    {
        $this->app->instance(EnvironmentName::class, EnvironmentName::Local);

        $html = (string) $this->get('/')->assertOk()->getContent();

        $bar = self::bar($html);
        // The organization, the categories, the announcements, the lists open to the public, the events and the
        // times areas are taken by private events, which the calendar's list draws among them (EVT-26).
        $this->assertCount(6, $this->api->calls);
        $this->assertSame(6, substr_count($bar, 'data-testid="devBarCall"'), 'One line for each call the page made.');
        $this->assertStringContainsString('6 calls to the member system,', $bar);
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
        $this->api->answerOutsideTheContract('POST', '/api/v1/signIn/password', 401, ['error' => ['code' => 'noCredential', 'message' => $secrets['answer'], 'devMessage' => $secrets['answer'], 'fields' => new \stdClass]]);
        $log = $this->app->make(ApiCallLog::class);
        $log->begin([]);
        $recorder = new RecordingApiTransport($this->api, $log);

        $recorder->send('POST', '/api/v1/signIn/password', ['code' => $secrets['query']], ['password' => $secrets['password']], ['Idempotency-Key' => $secrets['key'], 'Authorization' => 'Bearer '.$secrets['token']]);
        $bar = Blade::render('<x-dev-bar />');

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
        $this->api->answerWithHeaders('GET', '/api/v1/health', 200, ['etag' => '"r54506b733c22f93dfc50c2b8804c61ef"', 'status' => 'ok'], ['MH-Request-Id' => 'serverIdOfTheCall']);
        $log = $this->app->make(ApiCallLog::class);
        $log->begin([]);

        (new RecordingApiTransport($this->api, $log))->send('GET', '/api/v1/health', [], null, []);

        $this->assertStringContainsString('Request id <code>serverIdOfTheCall</code>', Blade::render('<x-dev-bar />'));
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
        $bar = Blade::render('<x-dev-bar />');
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

        $this->post('/aFormThatRedirects')->assertRedirect('/');
        $this->assertCount(1, (array) session(CarryApiCalls::SESSION_KEY), 'The post keeps its one call for the next page.');
        $before = count($this->api->calls);
        $next = self::bar((string) $this->get('/')->assertOk()->getContent());
        $madeByNext = count($this->api->calls) - $before;
        $after = self::bar((string) $this->get('/')->assertOk()->getContent());
        $madeByAfter = count($this->api->calls) - $before - $madeByNext;

        $this->assertSame(1 + $madeByNext, substr_count($next, 'data-testid="devBarCall"'), 'The post\'s call, then the page\'s own.');
        $this->assertSame(1, substr_count($next, 'Made before the page that sent you here'));
        $this->assertGreaterThan(0, $madeByAfter);
        $this->assertSame($madeByAfter, substr_count($after, 'data-testid="devBarCall"'), 'The page after shows its own calls alone.');
        $this->assertStringNotContainsString('Made before the page that sent you here', $after);
        $this->assertNull(session(CarryApiCalls::SESSION_KEY));
    }

    public function test_a_production_site_records_nothing_and_draws_no_bar(): void
    {
        $this->app->instance(EnvironmentName::class, EnvironmentName::Production);
        $this->app->instance(FrontendWiring::class, FrontendWiring::fromConfiguration([...config('frontend'), 'frontend_addresses' => 'http://localhost']));

        $html = (string) $this->get('/')->assertOk()->getContent();
        $this->post('/aFormThatRedirects')->assertRedirect('/');

        $this->assertCount(7, $this->api->calls, 'The page and the post made their calls: the home\'s six, the busy times among them, and the post\'s one.');
        $this->assertSame([], $this->app->make(ApiCallLog::class)->shown(), 'Nothing is recorded.');
        $this->assertNull(session(CarryApiCalls::SESSION_KEY), 'Nothing is kept for the next page.');
        $this->assertStringNotContainsString('data-mh-devbar', $html);
        $this->assertStringNotContainsString('devBar.js', $html);
        $this->assertStringNotContainsString('devBar.css', $html);
        $this->assertStringContainsString('data-testid="sourceLink"', $html, 'The page itself was drawn.');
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
