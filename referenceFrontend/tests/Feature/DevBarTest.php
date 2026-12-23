<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\ApiClient\ApiClient;
use App\ApiClient\ApiPool;
use App\ApiClient\ApiTransport;
use App\ApiClient\MailingListViewList;
use App\ApiClient\Organization;
use App\Contracts\AccessTokens;
use App\Enums\EnvironmentName;
use App\Http\Middleware\CarryApiCalls;
use App\Services\Api\ApiCallLog;
use App\Services\Api\ApiCallStarts;
use App\Services\Api\RecordingApiTransport;
use App\Services\DevBar\DevBarChoice;
use App\Services\SignIn\SessionSignInStore;
use App\Support\Api\ApiCallRecord;
use App\Support\FrontendWiring;
use App\Support\SignIn\TokenGrant;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\ScriptedApi;
use Tests\TestCase;

/**
 * The development bar (D236, R571, `docs/reference/architecture.md`): every page of a signed-in person who has
 * it on ends with a table of the calls it made to the API, from the one recorder, with the operation, the
 * request, the status and a refusal's code, the time, the call's bar on one timeline and the server's id
 * for the call; a form's post that redirects shows its calls on the next page, under a group of their own
 * on their request's own timeline, and on no page after. It shows no secret, no body, no header's value
 * and no query value. The strip gives the page's time and the time the page waited for its calls, a
 * round once; each bar's hover gives the server's account of its time, the Page row adds them up, and a
 * legend names the colours. It is on from the start on a development
 * site and off on a production one, off on a development one whose environment turns it off from the
 * start, and drawn on any for a person who turned it on, and on none for one who turned it off; on either, each line opens its call, by its operation or its request. A renewal
 * of the person's token is a line of its own, before the call that waited on it. A page for nobody signed in draws
 * none, and keeps nothing for the next page.
 */
final class DevBarTest extends TestCase
{
    /** The organization the public home reads. */
    private const array ORGANIZATION = ['etag' => '"r04a6e322c9783cce3bd4d2ed6af06105"', 'name' => 'Sample organization', 'timeZone' => 'UTC', 'currency' => 'USD', 'securityContact' => null, 'headline' => '', 'introduction' => '', 'reasonsToJoin' => null, 'aboutTeaching' => null, 'aboutMembership' => null, 'postalAddress' => [], 'ageBands' => [0, 16, 18], 'notSet' => [], 'waitlistMode' => 'everyone', 'calendarFeedUrl' => 'https://server.example.org/api/v1/calendarFeed', 'readsAccessCards' => false, 'challengeRequired' => false, 'referralsOn' => false, 'doorUnlockMaxSeconds' => 28800, 'gravatarEnabled' => true, 'feedbackButton' => true, 'adminMessageSender' => 'The admins', 'sessionTerms' => ['registrationClosesHoursBefore' => 0, 'pricingLevelChangeAllowed' => false, 'cancelHoursBefore' => 24, 'cancellationFeePercent' => 100, 'keepsMaterialsFee' => false, 'reviewsAsked' => true], 'firstTermStartsWithinDays' => 60, 'adminMessageSentAs' => 'organization'];

    /** The scripted API. */
    private ScriptedApi $api;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->api = (new ScriptedApi)
            ->always('GET', '/api/v1/categories', 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => null])
            ->always('GET', '/api/v1/announcements', 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => null])
            ->always('GET', '/api/v1/sessions', 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => null])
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
            $this->app->make(ApiClient::class)->listSessions(from: '2030-01-01T00:00:00Z', limit: 5);

            return Blade::render('<x-layouts.page title="A page">A page</x-layouts.page>');
        });
        Route::middleware('web')->get('/aPageThatRenews', function (): string {
            $this->app->make(AccessTokens::class)->current();
            $this->app->make(ApiClient::class)->readOrganization();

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
        $this->assertGreaterThanOrEqual(2, $made, 'The page read the organization and the sessions.');
        $this->assertSame($made, substr_count($bar, 'data-testid="devBarCall"'), 'One row for each call the page made.');
        $this->assertSame($made, substr_count($bar, 'data-testid="devBarCallBar"'), 'One bar for each call.');
        $this->assertMatchesRegularExpression('#<span class="mh-devbar__page">Page [\d,]+ ms</span> <span class="mh-devbar__sep" aria-hidden="true">·</span> <span>'.$made.' API calls, [\d,]+ ms</span>#', $bar);
        $this->assertMatchesRegularExpression('#scope="col"><span class="visually-hidden">Call</span></th>\s*<th[^>]*>Operation</th>\s*<th[^>]*>Request</th>\s*<th[^>]*>Status</th>\s*<th[^>]*>Time</th>\s*<th[^>]*><span class="visually-hidden">Timeline</span>.*?</th>\s*<th[^>]*>Request id</th>#s', $bar, 'The columns, in order.');
        $this->assertMatchesRegularExpression('#<td class="mh-devbar__operation">(<a [^>]*>)?readOrganization(</a>)?</td>\s*<td class="mh-devbar__request mh-devbar__wide">(<a [^>]*>)?<code>GET /api/v1/organization</code>(</a>)?</td>\s*<td class="mh-devbar__status">200</td>\s*<td class="mh-devbar__time">[\d,]+ ms</td>#', $bar);
        $sessions = $this->api->callsTo('GET', '/api/v1/sessions')[0];
        $this->assertNotSame([], $sessions['query'], 'The calendar\'s call carries a query.');
        $this->assertStringContainsString('GET /api/v1/sessions?'.implode('&amp;', array_keys($sessions['query'])), $bar, 'A query is shown by its names.');
        // A number is drawn anyway, as a tick of the timeline's axis, so only a value of words is looked for.
        foreach (array_filter($sessions['query'], static fn (mixed $value): bool => ! is_numeric($value)) as $value) {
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
        $recorder = new RecordingApiTransport($this->api, $log, new ApiCallStarts);

        $recorder->send('POST', '/api/v1/signIn/password', ['code' => $secrets['query']], ['password' => $secrets['password']], ['Idempotency-Key' => $secrets['key'], 'Authorization' => 'Bearer '.$secrets['token']]);
        $bar = Blade::render('<x-feature::shell.dev-bar />');

        $this->assertSame($secrets['password'], $this->api->calls[0]['body']['password'] ?? null, 'The call carried each secret through the recorder.');
        $this->assertStringContainsString('POST /api/v1/signIn/password?code', $bar);
        $this->assertStringContainsString('<td class="mh-devbar__status">401 <code>noCredential</code></td>', $bar);
        $this->assertStringContainsString('<tr class="mh-devbar__call mh-devbar__call--failed" data-testid="devBarCall">', $bar, 'The row is marked refused.');
        $this->assertStringContainsString('mh-devbar__seg--failed', $bar, 'Its bar is drawn as refused.');
        $this->assertStringContainsString('mh-devbar--failed', $bar, 'The strip is marked where a call was refused.');
        $this->assertStringContainsString('<span class="mh-devbar__refused" data-testid="devBarRefused">1 refused</span>', $bar);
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

        (new RecordingApiTransport($this->api, $log, new ApiCallStarts))->send('GET', '/api/v1/health', [], null, []);

        $this->assertStringContainsString('<td class="mh-devbar__id mh-devbar__wide"><code>serverIdOfTheCall</code></td>', Blade::render('<x-feature::shell.dev-bar />'));
    }

    public function test_each_bar_s_hover_gives_the_server_s_account_and_the_page_row_adds_them_up(): void
    {
        $this->app->instance(EnvironmentName::class, EnvironmentName::Local);
        $health = ['etag' => '"r54506b733c22f93dfc50c2b8804c61ef"', 'status' => 'ok'];
        $this->api->respondWithHeaders('GET', '/api/v1/health', 200, $health, ['Server-Timing' => 'boot;dur=10.2, app;dur=30.1, db;dur=2.5;desc="3 statements", mem;desc="8 MB"']);
        $this->api->respondWithHeaders('GET', '/api/v1/health', 200, $health, ['Server-Timing' => 'boot;dur=9.8, app;dur=19.9, db;dur=1.0;desc="2 statements", mem;desc="8 MB"']);
        $log = $this->app->make(ApiCallLog::class);
        $log->begin([], false, microtime(true));
        $recorder = new RecordingApiTransport($this->api, $log, new ApiCallStarts);

        $recorder->send('GET', '/api/v1/health', [], null, []);
        $recorder->send('GET', '/api/v1/health', [], null, []);
        $bar = Blade::render('<x-feature::shell.dev-bar />');

        $this->assertMatchesRegularExpression('#title="Operation not known [\d,]+ ms · Server boot 10 ms · Server work 30 ms · Database 2\.5 ms, 3 statements · Wire [\d,]+ ms" data-testid="devBarCallBar">#', $bar);
        $this->assertMatchesRegularExpression('#title="Operation not known [\d,]+ ms · Server boot 10 ms · Server work 20 ms · Database 1\.0 ms, 2 statements · Wire [\d,]+ ms" data-testid="devBarCallBar">#', $bar);
        $this->assertMatchesRegularExpression('#<tr class="mh-devbar__total" data-testid="devBarPage">.*<td class="mh-devbar__time">[\d,]+ ms</td>.*</table>\s*<p class="mh-devbar__account" data-testid="devBarPageAccount">Server 70 ms · Database 3\.5 ms, 5 statements · Frontend [\d,]+ ms</p>#s', $bar);
        $table = substr($bar, (int) strpos($bar, '<tbody>'), (int) strpos($bar, '</tbody>') - (int) strpos($bar, '<tbody>'));
        $this->assertSame([2, 2], [substr_count($table, 'mh-devbar__seg--boot'), substr_count($table, 'mh-devbar__seg--work')], 'Each call\'s bar has its boot and its work.');
        $this->assertStringContainsString('mh-devbar__seg--page', $table, 'The Page row draws the calls\' span.');
        foreach (['Server boot', 'Server work', 'Database', 'Wire', 'Frontend', 'Refused or failed'] as $name) {
            $this->assertMatchesRegularExpression('#<span class="mh-devbar__key"><i class="mh-devbar__swatch mh-devbar__seg--\w+"></i>'.$name.'</span>#', $bar, 'The legend names '.$name.'.');
        }
    }

    public function test_a_call_s_bar_stands_where_it_went_out_on_the_page_s_axis(): void
    {
        $this->app->instance(EnvironmentName::class, EnvironmentName::Local);
        $log = $this->app->make(ApiCallLog::class);
        $log->begin([], false, microtime(true) - 4.0);
        $log->record(new ApiCallRecord('readHealth', 'GET', '/api/v1/health', [], 200, null, 400, null, serverMilliseconds: 300.0, bootMilliseconds: 100.0, databaseMilliseconds: 50.0, statements: 2, startedMilliseconds: 1000.0));
        $log->record(new ApiCallRecord('readOrganization', 'GET', '/api/v1/organization', [], 200, null, 200, null));

        $bar = Blade::render('<x-feature::shell.dev-bar />');

        preg_match_all('#<i class="mh-devbar__seg mh-devbar__seg--(\w+)" data-mh-start="([\d.]+)" data-mh-width="([\d.]+)"></i>#', substr($bar, (int) strpos($bar, '<tbody>')), $parts, PREG_SET_ORDER);
        $timed = array_values(array_filter($parts, static fn (array $part): bool => in_array($part[1], ['boot', 'work', 'database', 'wire'], true)));
        $this->assertSame(['boot', 'work', 'database', 'wire'], array_column($timed, 1));
        $axis = 100 / (float) $timed[0][3] * 100;
        $this->assertEqualsWithDelta(4000, $axis, 50, 'The axis is the page\'s time.');
        foreach ([[1000, 100], [1100, 200], [1100, 50], [1300, 100]] as $index => [$start, $width]) {
            $this->assertEqualsWithDelta($start / $axis * 100, (float) $timed[$index][2], 0.02);
            $this->assertEqualsWithDelta($width / $axis * 100, (float) $timed[$index][3], 0.02);
        }
        $this->assertMatchesRegularExpression('#mh-devbar__seg--plain" data-mh-start="0" data-mh-width="[\d.]+"#', $bar, 'A call with no start or timing is one plain bar from the axis\'s start.');
        $this->assertMatchesRegularExpression('#<span class="mh-devbar__tick mh-devbar__tick--0">0</span><span class="mh-devbar__tick mh-devbar__tick--1">[\d,]+</span>.*<span class="mh-devbar__tick mh-devbar__tick--4">[\d,]+ ms</span>#', $bar);
        $this->assertStringNotContainsString(' style=', $bar);
    }

    public function test_the_strip_gives_the_time_the_page_waited_for_its_calls_a_round_once(): void
    {
        $this->app->instance(EnvironmentName::class, EnvironmentName::Local);
        $this->app->make(ApiCallLog::class)->begin([]);
        $pool = $this->app->make(ApiPool::class);
        $this->assertSame($pool, $this->app->make(ApiPool::class), 'The request has one pool.');

        $organization = $pool->readOrganization();
        $pool->listCategories();
        $pool->send();
        $mailingLists = $pool->listMailingLists()->answer();
        $this->app->make(ApiClient::class)->listAnnouncements();

        $this->assertInstanceOf(Organization::class, $organization->answer());
        $this->assertInstanceOf(MailingListViewList::class, $mailingLists);
        $this->assertSame([['readOrganization', 'listCategories'], ['listMailingLists']], $this->api->sentTogether);
        $calls = $this->app->make(ApiCallLog::class)->made();
        $this->assertSame(['readOrganization', 'listCategories', 'listMailingLists', 'listAnnouncements'], array_map(static fn (ApiCallRecord $call): string => $call->operation, $calls));
        $bar = Blade::render('<x-feature::shell.dev-bar />');
        $this->assertSame([1, 1, 2, null], array_map(static fn (ApiCallRecord $call): ?int => $call->round, $calls), 'A call sent from the pool by its answer, alone, is a round of its own.');
        $this->assertStringContainsString('<span>4 API calls, '.number_format($this->app->make(ApiCallLog::class)->waitedMilliseconds()).' ms</span>', $bar);
        $this->app->forgetScopedInstances();
        $this->assertNotSame($pool, $this->app->make(ApiPool::class), 'The next request has a pool of its own.');
    }

    public function test_the_calls_of_a_form_that_redirects_are_shown_on_the_next_page_alone(): void
    {
        $this->app->instance(EnvironmentName::class, EnvironmentName::Local);
        $this->signIn();

        $this->post('/aFormThatRedirects')->assertRedirect('/');
        $kept = (array) session(CarryApiCalls::SESSION_KEY);
        $this->assertCount(1, (array) ($kept[CarryApiCalls::CALLS] ?? null), 'The post keeps its one call for the next page.');
        $this->assertIsFloat($kept[CarryApiCalls::MILLISECONDS] ?? null, 'And its own length beside it.');
        $before = count($this->api->calls);
        $next = self::bar((string) $this->get('/aSignedInPage')->assertOk()->getContent());
        $madeByNext = count($this->api->calls) - $before;
        $after = self::bar((string) $this->get('/aSignedInPage')->assertOk()->getContent());
        $madeByAfter = count($this->api->calls) - $before - $madeByNext;

        $this->assertSame(1 + $madeByNext, substr_count($next, 'data-testid="devBarCall"'), 'The post\'s call, then the page\'s own.');
        $this->assertMatchesRegularExpression('#<td colspan="7">The form that sent you here \(its own [\d,]+ ms\)</td></tr>\s*<tr class="mh-devbar__call" data-testid="devBarCall">\s*<td class="mh-devbar__number">1</td>.*?readOrganization.*?<td colspan="7">This page</td></tr>\s*<tr class="mh-devbar__call" data-testid="devBarCall">\s*<td class="mh-devbar__number">2</td>#s', $next, 'The post\'s call under its group, then this page\'s, numbered through both.');
        $this->assertGreaterThan(0, $madeByAfter);
        $this->assertSame($madeByAfter, substr_count($after, 'data-testid="devBarCall"'), 'The page after shows its own calls alone.');
        $this->assertStringNotContainsString('data-testid="devBarGroup"', $after);
        $this->assertNull(session(CarryApiCalls::SESSION_KEY));
    }

    public function test_a_renewal_of_the_token_is_a_call_of_its_own_before_the_call_that_waited_on_it(): void
    {
        $this->app->instance(EnvironmentName::class, EnvironmentName::Local);
        Http::fake(['*/oauth/token' => Http::response(['token_type' => 'Bearer', 'expires_in' => 600, 'access_token' => 'renewedAccess', 'refresh_token' => 'renewedRefresh'])]);
        $this->signIn(TokenGrant::RENEW_BEFORE - 1);

        $bar = self::bar((string) $this->get('/aPageThatRenews')->assertOk()->getContent());

        Http::assertSentCount(1);
        $this->assertMatchesRegularExpression('#<td class="mh-devbar__number">1</td>\s*<td class="mh-devbar__operation">(<a [^>]*>)?renewToken(</a>)?</td>\s*<td class="mh-devbar__request mh-devbar__wide">(<a [^>]*>)?<code>POST /oauth/token</code>(</a>)?</td>\s*<td class="mh-devbar__status">200</td>.*?<td class="mh-devbar__number">2</td>\s*<td class="mh-devbar__operation">(<a [^>]*>)?readOrganization#s', $bar, 'The renewal is listed first, then the call that waited on it.');
        $this->assertStringNotContainsString('renewedAccess', $bar);
        $this->assertStringNotContainsString('renewedRefresh', $bar);
    }

    public function test_a_kept_call_s_request_opens_the_call_as_its_operation_does(): void
    {
        $this->app->instance(EnvironmentName::class, EnvironmentName::Local);
        $this->signIn();

        $bar = self::bar((string) $this->get('/aSignedInPage')->assertOk()->getContent());

        preg_match_all('#<a class="mh-devbar__open" href="([^"]+)" data-mh-modal data-mh-page data-testid="devBarCallOpen">#', $bar, $operations);
        preg_match_all('#<a class="mh-devbar__open" href="([^"]+)" data-mh-modal data-mh-page data-testid="devBarCallOpenRequest"><code>#', $bar, $requests);
        $this->assertNotSame([], $operations[1]);
        $this->assertSame($operations[1], $requests[1], 'The operation and the request of each line open the same call.');
        $this->get($requests[1][0])->assertOk()->assertSee('data-testid="devCall"', false);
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

    public function test_a_development_site_whose_environment_turns_the_bar_off_draws_none_from_the_start(): void
    {
        $this->app->instance(EnvironmentName::class, EnvironmentName::Testing);
        config([DevBarChoice::OFF_KEY => true]);
        $this->signIn();
        $this->withSession([DevBarChoice::CHECKED => true]);

        $html = (string) $this->get('/aSignedInPage')->assertOk()->getContent();

        $this->assertStringNotContainsString('data-mh-devbar', $html);
        $this->assertStringNotContainsString('devBar.js', $html);
        $this->assertStringContainsString('data-testid="sourceLink"', $html, 'The page itself was drawn.');
    }

    public function test_a_development_site_whose_environment_turns_the_bar_off_draws_it_for_a_person_who_turned_it_on(): void
    {
        $this->app->instance(EnvironmentName::class, EnvironmentName::Testing);
        config([DevBarChoice::OFF_KEY => true]);
        $this->signIn();
        $this->withSession([DevBarChoice::CHECKED => true]);

        $html = (string) $this->withCookie(DevBarChoice::COOKIE, DevBarChoice::ON)->get('/aSignedInPage')->assertOk()->getContent();

        $this->assertSame(count($this->api->calls), substr_count(self::bar($html), 'data-testid="devBarCall"'));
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
     *
     * @param  int  $secondsLeft  How long the person's token lasts from now.
     */
    private function signIn(int $secondsLeft = 600): void
    {
        $this->withSession([SessionSignInStore::GRANT => (new TokenGrant('access', 'refresh', time() + $secondsLeft))->toArray()]);
        $this->api->always('GET', '/api/v1/tokens/current', 200, A::currentToken('PersonId', 'SessionI'));
    }

    /**
     * Run the frontend as a production site.
     */
    private function onProduction(): void
    {
        $this->app->instance(EnvironmentName::class, EnvironmentName::Production);
        $this->app->instance(FrontendWiring::class, FrontendWiring::fromConfiguration([...config('frontend'), 'frontend_origins' => 'http://localhost']));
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
