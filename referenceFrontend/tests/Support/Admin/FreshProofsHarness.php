<?php

declare(strict_types=1);

namespace Tests\Support\Admin;

use App\ApiClient\ApiClient;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\FreshProofs;
use App\Services\Api\BrowserHandle;
use App\Services\Api\RefusalsForPeople;
use App\Services\SignIn\SessionSignInStore;
use App\Services\SignIn\SignedInSession;
use App\Services\SignIn\SignInFlow;
use App\Support\FrontendWiring;
use App\Support\SignIn\TokenGrant;
use Carbon\CarbonImmutable;
use Illuminate\Container\Container;
use Illuminate\Events\Dispatcher;
use Illuminate\Http\Request;
use Illuminate\Log\Context\Repository;
use Illuminate\Routing\Route;
use Illuminate\Routing\RouteCollection;
use Illuminate\Routing\Router;
use Illuminate\Routing\UrlGenerator;
use Illuminate\Session\Store;
use Tests\Support\FakeApiTransport;
use Tests\Support\FakeAuthorizationServer;
use Tests\Support\FixedClock;
use Tests\Support\FixedRandomSource;
use Tests\Support\MemoryLogger;
use Tests\Support\MemorySignInStore;

/**
 * The dialog's service for a unit test, over a session and an API of the test's own: the frontend's
 * routes it names and the pages `/page` and `/form`, a browser that came from `/page?tab=a`, a person
 * signed in whose token the API reads first, before the answers the test gives, and a sign-out that
 * forgets the browser's session, as the frontend's does.
 */
final class FreshProofsHarness
{
    /** The person signed in. */
    public const string PERSON_ID = 'PersonPersonPerson0001';

    /** The id of the proof the API begins. */
    public const string PROOF_ID = 'Proof0000000000000000001';

    /**
     * The service.
     *
     * @param  Store  $session  The browser's session.
     * @param  FakeApiTransport  $transport  The API.
     * @param  bool  $signedIn  Whether a person is signed in, whose token is the API's first answer.
     * @param  string  $cameFrom  The address the browser says it came from.
     */
    public static function proofs(Store $session, FakeApiTransport $transport, bool $signedIn = false, string $cameFrom = 'https://frontend.mh.test/page?tab=a'): FreshProofs
    {
        $routes = new RouteCollection;
        foreach (['public.home' => '/', 'admin.home' => '/admin', 'portal.home' => '/portal', 'confirm.again' => '/confirm/again', 'signIn.start' => '/signIn', 'page' => '/page', 'formPage' => '/form'] as $name => $path) {
            $routes->add((new Route(['GET'], $path, []))->name($name));
        }
        $routes->add(new Route(['POST'], '/form/review', []));
        $routes->refreshNameLookups();
        $router = new Router(new Dispatcher, new Container);
        $router->setRoutes($routes);
        $base = Request::create('https://frontend.mh.test/admin');
        $base->headers->set('referer', $cameFrom);
        $urls = new UrlGenerator($routes, $base);
        $api = new ApiClient($transport);
        $clock = new FixedClock(CarbonImmutable::now());
        $store = new MemorySignInStore($signedIn ? new TokenGrant('access', 'refresh', $clock->now()->getTimestamp() + 600) : null);
        $signedInSession = new SignedInSession($store, new FakeAuthorizationServer, $clock);
        $person = new CurrentPerson($api, $signedInSession, new MemoryLogger);

        $wiring = new FrontendWiring('https://api.example', 'https://signin.example', 'mhk_frontendKeyId_theSecret', 'frontendClient', 'clientSecret', 'https://source.example', '');
        $signIn = new SignInFlow(new SessionSignInStore($session, new Repository(new Dispatcher)), new FakeAuthorizationServer, new FixedRandomSource, $api, new BrowserHandle, new RefusalsForPeople(new MemoryLogger), $wiring, new MemoryLogger);

        return new FreshProofs($api, $session, new FixedRandomSource, $urls, $clock, $person, new RefusalsForPeople(new MemoryLogger), $signedInSession, new AdminFeedback($session), $router, $signIn);
    }

    /**
     * The API's answer to a fresh proof begun.
     */
    public static function begun(): string
    {
        return (string) json_encode(['id' => self::PROOF_ID, 'action' => 'Do the sample action.', 'records' => ['Sample record'], 'ways' => ['authenticatorCode', 'recoveryCode'], 'passwordInUse' => false, 'passkeyOptions' => null, 'elsewhere' => false, 'expiresAt' => gmdate('Y-m-d\TH:i:s\Z', time() + 300)]);
    }

    /**
     * The API's answer to readCurrentToken, for the person signed in.
     */
    public static function token(): string
    {
        return (string) json_encode(['personId' => self::PERSON_ID, 'clientId' => 'Client0000000000000000001', 'personalTokenId' => null, 'scope' => 'everything', 'issuedAt' => gmdate('Y-m-d\TH:i:s\Z', time() - 60), 'expiresAt' => gmdate('Y-m-d\TH:i:s\Z', time() + 600), 'signInSessionId' => 'Session000000000000000001', 'factors' => [], 'rolePowersLive' => true, 'rolePowersUntil' => null]);
    }
}
