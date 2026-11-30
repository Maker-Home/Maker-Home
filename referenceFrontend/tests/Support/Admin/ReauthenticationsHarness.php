<?php

declare(strict_types=1);

namespace Tests\Support\Admin;

use App\ApiClient\ApiClient;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\KeptFields;
use App\Services\Admin\Reauthentications;
use App\Services\Api\BrowserHandle;
use App\Services\Api\RefusalsForPeople;
use App\Services\ConfirmLink\ReauthenticationLinks;
use App\Services\SignIn\SessionSignInStore;
use App\Services\SignIn\SignedInSession;
use App\Services\SignIn\SignInFlow;
use App\Support\FrontendWiring;
use App\Support\SignIn\TokenGrant;
use Carbon\CarbonImmutable;
use Illuminate\Config\Repository as Config;
use Illuminate\Container\Container;
use Illuminate\Encryption\Encrypter;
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
 * forgets the browser's session, as the frontend's does. A kept form's fields go to a folder of the test's
 * own, under a key of its own, on a clock the test may move.
 */
final class ReauthenticationsHarness
{
    /** The person signed in. */
    public const string PERSON_ID = 'PersonPersonPerson0001';

    /** The id of the reauthentication the API begins. */
    public const string REAUTHENTICATION_ID = 'Proof0000000000000000001';

    /**
     * The kept fields of a session, in the folder of its own the harness gave it.
     *
     * @param  Store  $session  The browser's session.
     * @param  ?FixedClock  $clock  The clock; now when none is given.
     */
    public static function fields(Store $session, ?FixedClock $clock = null): KeptFields
    {
        return new KeptFields(self::encrypter(), $clock ?? new FixedClock(CarbonImmutable::now()), self::folder($session));
    }

    /**
     * The key kept fields are encrypted with, one for the test run.
     */
    public static function encrypter(): Encrypter
    {
        static $encrypter = null;

        return $encrypter ??= new Encrypter(random_bytes(32), 'AES-256-CBC');
    }

    /**
     * The folder a session's kept fields are written to: a new one for each session store a test makes,
     * shared by every session over that store, so no test reads what another kept.
     *
     * @param  Store  $session  The browser's session.
     */
    public static function folder(Store $session): string
    {
        /** @var \WeakMap<object, string>|null $folders */
        static $folders = null;
        $folders ??= new \WeakMap;
        $handler = $session->getHandler();

        return $folders[$handler] ??= sys_get_temp_dir().'/keptForms-'.bin2hex(random_bytes(8));
    }

    /**
     * The service.
     *
     * @param  Store  $session  The browser's session.
     * @param  FakeApiTransport  $transport  The API.
     * @param  bool  $signedIn  Whether a person is signed in, whose token is the API's first answer.
     * @param  string  $cameFrom  The address the browser says it came from.
     * @param  ?FixedClock  $clock  The clock, which the test may move; now when none is given.
     * @param  bool  $askReauthentication  Whether the server asks a reauthentication at all, as the tests' environment says it does.
     */
    public static function reauthentications(Store $session, FakeApiTransport $transport, bool $signedIn = false, string $cameFrom = 'https://frontend.mh.test/page?tab=a', ?FixedClock $clock = null, bool $askReauthentication = true): Reauthentications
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
        $clock ??= new FixedClock(CarbonImmutable::now());
        $store = new MemorySignInStore($signedIn ? new TokenGrant('access', 'refresh', $clock->now()->getTimestamp() + 600) : null);
        $signedInSession = new SignedInSession($store, new FakeAuthorizationServer, $clock);
        $person = new CurrentPerson($api, $signedInSession, new MemoryLogger);

        $wiring = new FrontendWiring('https://api.example', 'mhk_frontendKeyId_theSecret', 'frontendClient', 'clientSecret', 'https://source.example', '');
        $signIn = new SignInFlow(new SessionSignInStore($session, new Repository(new Dispatcher)), new FakeAuthorizationServer, new FixedRandomSource, $api, new BrowserHandle, new RefusalsForPeople(new MemoryLogger), $wiring, new MemoryLogger, $base);

        return new Reauthentications($api, $session, new FixedRandomSource, $urls, $clock, $person, new RefusalsForPeople(new MemoryLogger), $signedInSession, new AdminFeedback($session), $router, $signIn, self::fields($session, $clock), new ReauthenticationLinks($session), new Config(['frontend' => ['ask_reauthentication' => $askReauthentication]]));
    }

    /**
     * The API's answer to a reauthentication begun.
     *
     * @param  string  $id  The reauthentication's id.
     * @param  ?int  $expiresAt  When it can no longer be given, as a Unix time; five minutes from now when null.
     * @param  list<string>  $ways  The ways it offers.
     */
    public static function begun(string $id = self::REAUTHENTICATION_ID, ?int $expiresAt = null, array $ways = ['authenticatorCode', 'recoveryCode']): string
    {
        return (string) json_encode(['id' => $id, 'etag' => '"r7404846c6f4fc944c9878e7fa372c742"', 'action' => 'Do the sample action.', 'records' => ['Sample record'], 'ways' => $ways, 'passwordInUse' => false, 'passkeyOptions' => null, 'elsewhere' => false, 'expiresAt' => gmdate('Y-m-d\TH:i:s\Z', $expiresAt ?? time() + 300)]);
    }

    /**
     * The API's refusal, as its body.
     *
     * @param  string  $code  The refusal's code.
     */
    public static function refused(string $code): string
    {
        return (string) json_encode(['error' => ['code' => $code, 'message' => 'Refused: '.$code.'.', 'devMessage' => 'No.', 'fields' => []]]);
    }

    /**
     * The API's answer to readCurrentToken, for the person signed in.
     */
    public static function token(): string
    {
        return (string) json_encode(['etag' => '"r51a426dca66dfeaebeb0b1781f972539"', 'person' => ['id' => self::PERSON_ID, 'etag' => '"r4c7c38f8261f60124f34d33d7648c336"', 'name' => 'Sample Person'], 'signInAddress' => null, 'permissionsHeld' => [], 'clientId' => 'Client0000000000000000001', 'personalTokenId' => null, 'scopes' => ['everything'], 'issuedAt' => gmdate('Y-m-d\TH:i:s\Z', time() - 60), 'expiresAt' => gmdate('Y-m-d\TH:i:s\Z', time() + 600), 'signInSessionId' => 'Session000000000000000001', 'factors' => [], 'rolePowersLive' => true, 'rolePowersUntil' => null, 'teaching' => false, 'schedulesClasses' => false, 'onFamilyAccount' => false, 'member' => false, 'hasPhoto' => false, 'photoKeptAt' => null]);
    }
}
