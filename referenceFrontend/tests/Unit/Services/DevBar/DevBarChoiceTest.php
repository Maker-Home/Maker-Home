<?php

declare(strict_types=1);

namespace Tests\Unit\Services\DevBar;

use App\ApiClient\ApiClient;
use App\Enums\EnvironmentName;
use App\Services\Admin\CurrentPerson;
use App\Services\AppData\FrontendAppData;
use App\Services\DevBar\DevBarChoice;
use App\Services\SignIn\SignedInSession;
use App\Support\FrontendWiring;
use App\Support\SignIn\TokenGrant;
use Carbon\CarbonImmutable;
use Illuminate\Config\Repository;
use Illuminate\Cookie\CookieJar;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Cookie;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\FakeAuthorizationServer;
use Tests\Support\FixedClock;
use Tests\Support\MemoryLogger;
use Tests\Support\MemorySignInStore;
use Tests\Support\ScriptedApiTransport;

/**
 * The one place the development bar's choice is read and written, over a scripted API, as the theme's is:
 * nobody signed in has no bar, the start is on for a development site and off for a production one, the
 * kept word of the app data wins over the cookie once a sign-in, and a choice is kept in the cookie and by a
 * merge naming the bar alone.
 */
final class DevBarChoiceTest extends TestCase
{
    private const string PERSON_ID = 'PersonId';

    private const string APP_DATA = '/api/v1/people/'.self::PERSON_ID.'/appData/client';

    private ScriptedApiTransport $api;

    private CookieJar $cookies;

    private Store $session;

    private CarbonImmutable $now;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->api = new ScriptedApiTransport;
        $this->cookies = new CookieJar;
        $this->session = new Store('test', new ArraySessionHandler(10));
        $this->now = CarbonImmutable::now()->utc();
    }

    public function test_nobody_signed_in_has_no_bar_whatever_the_cookie_says_and_the_api_is_not_asked(): void
    {
        $this->assertFalse($this->choice(signedIn: false, cookie: 'on', environment: EnvironmentName::Local)->shown());
        $this->assertFalse($this->choice(signedIn: false, cookie: null, environment: EnvironmentName::Local)->shown());
        $this->assertSame([], $this->api->calls);
        $this->assertSame([], $this->cookies->getQueuedCookies());
    }

    public function test_with_no_choice_the_bar_is_on_for_a_development_site_and_off_for_a_production_one(): void
    {
        $this->session->put(DevBarChoice::CHECKED, true);

        $this->assertTrue($this->choice(signedIn: true, cookie: null, environment: EnvironmentName::Local)->shown());
        $this->assertFalse($this->choice(signedIn: true, cookie: 'blue', environment: EnvironmentName::Production)->shown(), 'A word that is neither is no choice.');
        $this->assertTrue($this->choice(signedIn: true, cookie: 'on', environment: EnvironmentName::Production)->shown());
        $this->assertFalse($this->choice(signedIn: true, cookie: 'off', environment: EnvironmentName::Local)->shown());
    }

    public function test_the_kept_choice_wins_over_the_cookie_once_a_sign_in_and_is_written_to_the_cookie(): void
    {
        $this->api->respond('GET', '/api/v1/tokens/current', 200, $this->tokenWith($this->appData(['devBar' => 'off'])));

        $this->assertFalse($this->choice(signedIn: true, cookie: 'on', environment: EnvironmentName::Local)->shown());
        $this->assertSame(['off'], array_map(static fn (Cookie $cookie): ?string => $cookie->getValue(), $this->cookies->getQueuedCookies()));
        $this->assertTrue($this->session->get(DevBarChoice::CHECKED));
        $this->assertTrue($this->choice(signedIn: true, cookie: 'on', environment: EnvironmentName::Local)->shown(), 'A later page goes by the cookie.');
        $this->assertSame([], $this->api->callsTo('GET', self::APP_DATA), 'The app data comes with the read of who is calling.');
    }

    public function test_a_choice_is_kept_in_the_cookie_and_by_a_merge_naming_the_bar_alone(): void
    {
        $this->api->respond('GET', '/api/v1/tokens/current', 200, A::currentToken(self::PERSON_ID, 'SessionI'));
        $this->api->respond('PATCH', self::APP_DATA, 200, $this->appData(['devBar' => 'on', 'theme' => 'light']));
        $choice = $this->choice(signedIn: true, cookie: 'off', environment: EnvironmentName::Production);

        $this->assertTrue($choice->choose(true));

        $this->assertTrue($choice->shown());
        $calls = $this->api->callsTo('PATCH', self::APP_DATA);
        $this->assertCount(1, $calls);
        $this->assertSame('{"data":{"devBar":"on"}}', json_encode($calls[0]['body'], JSON_THROW_ON_ERROR));
        $queued = $this->cookies->getQueuedCookies();
        $this->assertCount(1, $queued);
        $this->assertSame([DevBarChoice::COOKIE, 'on', true, true, 'lax', '/', $this->now->getTimestamp() + DevBarChoice::COOKIE_SECONDS], [$queued[0]->getName(), $queued[0]->getValue(), $queued[0]->isSecure(), $queued[0]->isHttpOnly(), $queued[0]->getSameSite(), $queued[0]->getPath(), $queued[0]->getExpiresTime()]);
    }

    /**
     * The read of who is calling, as the API answers it with this frontend's app data included.
     *
     * @param  array<string, mixed>  $appData  The app data's answer.
     * @return array<string, mixed>
     */
    private function tokenWith(array $appData): array
    {
        return ['etag' => '"r685bb8a8a6f75001dc3cdc46f9d72adf"', ...A::currentToken(self::PERSON_ID, 'SessionI'), 'included' => ['appData' => $appData], 'includable' => ['appData'], 'includeWaiting' => []];
    }

    /**
     * The choice for one request, over the scripted API.
     *
     * @param  bool  $signedIn  Whether a person is signed in.
     * @param  ?string  $cookie  The bar's cookie as the browser sent it; null for none.
     * @param  EnvironmentName  $environment  Where the frontend runs.
     */
    private function choice(bool $signedIn, ?string $cookie, EnvironmentName $environment): DevBarChoice
    {
        $store = new MemorySignInStore($signedIn ? new TokenGrant('token', 'renewal', $this->now->getTimestamp() + 600) : null);
        $signedInSession = new SignedInSession($store, new FakeAuthorizationServer, new FixedClock($this->now));
        $api = new ApiClient($this->api);
        $wiring = new FrontendWiring('https://api.example', 'mhk_front_secret', 'client', 'secret', 'https://source.example', '');
        $appData = new FrontendAppData($api, new CurrentPerson($api, $signedInSession, new MemoryLogger), $wiring, new MemoryLogger);
        $request = Request::create('/', 'GET', [], $cookie === null ? [] : [DevBarChoice::COOKIE => $cookie]);
        $request->setLaravelSession($this->session);

        return new DevBarChoice($appData, $signedInSession, $environment, $request, $this->cookies, new FixedClock($this->now), new Repository([]));
    }

    /**
     * The frontend's app data for the person, as the API answers it.
     *
     * @param  array<string, mixed>  $data  What it holds.
     * @return array<string, mixed>
     */
    private function appData(array $data): array
    {
        return ['etag' => '"r5d1c0a4e3b2f19087a6c5d4e3f2a1b0c"', 'personId' => self::PERSON_ID, 'client' => ['etag' => '"r0b1a2c3d4e5f60718293a4b5c6d7e8f9"', 'id' => 'client', 'name' => 'Reference frontend'], 'data' => (object) $data];
    }
}
