<?php

declare(strict_types=1);

namespace Tests\Support\FirstParty;

use App\Contracts\ActorContext;
use App\Contracts\Permissions\SystemAdmins;
use App\Enums\Catalogue\Permission;
use App\Models\SignIn\SignInSession;
use App\Services\FirstParty\BrowserSessions;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\SignIn\ClientService;
use App\Services\SignInPages\SignIns;
use App\Support\Api\AddressDetails;
use App\Support\FirstParty\FirstPartyCall;
use Database\Fixtures\PersonFixture;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Api\RecordingHookAnnouncer;
use Tests\Support\FakeActorContext;

/**
 * First-party frontends for tests (docs/design.md API-13, API-17, API-16), made through the parts' own
 * services: a client registered with one return address on a host of its own, and a frontend's key that
 * holds the mark and names that client, made as the key service makes any key, past the rules a maker
 * answers to, as a test's own frontend. One made the only frontend on file at an origin a test names is
 * where a link in a message leads ({@see onFile()}). Its maker is a system admin, whose starting role holds the mark,
 * so the key has not outlived its maker.
 *
 * A signed-in handle is a browser's session opened through the key by the first-party step's own session
 * start ({@see BrowserSessions}) and signed in there by the sign-in part's own step
 * ({@see SignIns::signIn()}), so it is what the server would hold for a browser that signed in through
 * that frontend. The caller sets who is acting. A handle left unsigned in holds one mark of the test's
 * own ({@see OPENED_MARK}), since the step keeps no session a call left nothing in.
 */
final readonly class MarkedFrontends
{
    /** The session key a handle left unsigned in is marked under, so the step keeps its session. */
    public const string OPENED_MARK = 'sample.openedForATest';

    /**
     * @param  Application  $app  The test's application, whose session and guards are made anew for each browser.
     */
    public function __construct(private Application $app) {}

    /**
     * A new frontend: its client, its marked key and its origin, the first of its return addresses'.
     *
     * @param  int  $origins  How many return addresses its client registers, each on an origin of its own.
     */
    public function make(int $origins = 1): MarkedFrontend
    {
        $tail = strtolower(Str::random(10));
        $origin = 'https://frontend-'.$tail.'.example.org';
        $urls = [$origin.'/sign-in/return'];
        for ($more = 1; $more < $origins; $more++) {
            $urls[] = 'https://frontend-'.$tail.'-'.$more.'.example.org/sign-in/return';
        }

        return $this->register($tail, $urls, $origin);
    }

    /**
     * Make a frontend at an origin the one first-party frontend on file, whose origin a link in a message is
     * made from (docs/design.md SLK-8): every other live frontend's key that names a client is revoked first,
     * since the run's other tests share the database and keep theirs.
     *
     * @param  string  $origin  Its origin, such as `https://members.example.org`; a slash at its end is dropped.
     * @return string The origin a link is made from.
     */
    public function onFile(string $origin): string
    {
        $this->noneOnFile();
        $origin = rtrim($origin, '/');

        return $this->register(strtolower(Str::random(10)), [$origin.'/signIn/return'], $origin)->origin;
    }

    /**
     * Leave no first-party frontend on file, so a message carries no link (docs/design.md SLK-8): every live
     * frontend's key that names a client is revoked, its hook announced to nobody, so the test's own queue
     * holds only what the test does; by the actor the test set, or as the command line where it set none.
     */
    public function noneOnFile(): void
    {
        $keys = $this->app->make(IntegrationKeyService::class, ['hooks' => new RecordingHookAnnouncer($this->app->make(ConnectionInterface::class))]);
        $actors = $this->app->make(ActorContext::class);
        $actors->actingAs($actors->current() ?? FakeActorContext::commandLine(), static function () use ($keys): void {
            foreach ($keys->liveFrontendKeys() as $key) {
                if ($key->client_id !== null) {
                    $keys->revoke($key);
                }
            }
        });
    }

    /**
     * Register a client with its return addresses and a marked key that names it, made by a system admin.
     *
     * @param  string  $tail  What makes its names its own.
     * @param  list<string>  $urls  Its return addresses.
     * @param  string  $origin  The origin of the first of them.
     */
    private function register(string $tail, array $urls, string $origin): MarkedFrontend
    {
        $client = $this->app->make(ClientService::class)->register('Frontend '.$tail, $urls)->client;
        $maker = $this->app->make(PersonFixture::class)->person(40);
        $this->app->make(SystemAdmins::class)->grant($maker);
        $made = $this->app->make(IntegrationKeyService::class)->make(
            'Frontend '.$tail,
            [Permission::SystemCallerAddressState, Permission::SystemSignInPass],
            null,
            null,
            $maker->publicId(),
            $client->public_id,
        );

        return new MarkedFrontend($client, $made->key, $made->text->text(), $origin);
    }

    /**
     * A browser's session opened through a frontend's key and left unsigned in: its handle.
     *
     * @param  MarkedFrontend  $frontend  The frontend.
     */
    public function handle(MarkedFrontend $frontend): string
    {
        return $this->open($frontend, null);
    }

    /**
     * A browser's session opened through a frontend's key and signed in to a sign-in session: its handle.
     *
     * @param  MarkedFrontend  $frontend  The frontend.
     * @param  SignInSession  $session  The live sign-in session the browser is signed in to.
     */
    public function signedInHandle(MarkedFrontend $frontend, SignInSession $session): string
    {
        return $this->open($frontend, $session);
    }

    /**
     * Sign the browser a handle names in to a sign-in session, as a sign-in through the frontend does:
     * the handle the browser is given for it.
     *
     * @param  MarkedFrontend  $frontend  The frontend.
     * @param  string  $handle  The browser's handle, as it was given.
     * @param  SignInSession  $session  The live sign-in session the browser signs in to.
     */
    public function signInOn(MarkedFrontend $frontend, string $handle, SignInSession $session): string
    {
        return $this->open($frontend, $session, $handle);
    }

    /**
     * Run a call on a browser's session through the key, the one a handle names or a new one, signed in
     * to a sign-in session where one is given.
     *
     * @param  MarkedFrontend  $frontend  The frontend.
     * @param  ?SignInSession  $session  The sign-in session; null for none.
     * @param  ?string  $handle  The handle stated; null for none.
     *
     * @throws \LogicException When the session start answered no handle.
     */
    private function open(MarkedFrontend $frontend, ?SignInSession $session, ?string $handle = null): string
    {
        $this->forgetBrowser();
        $request = Request::create('/', 'POST');
        if ($handle !== null) {
            $request->headers->set(FirstPartyCall::HANDLE_HEADER, $handle);
        }
        (new AddressDetails('127.0.0.1'))->keepOn($request);
        $this->app->instance('request', $request);
        $response = $this->app->make(BrowserSessions::class)->run($request, $frontend->key->publicId(), function (Request $request) use ($session): Response {
            if ($session !== null) {
                $this->app->make(SignIns::class)->signIn($request, $session);
            } else {
                $request->session()->put(self::OPENED_MARK, true);
            }

            return new Response('', 204);
        });
        $this->forgetBrowser();
        $given = $response->headers->get(FirstPartyCall::HANDLE_HEADER);
        if (! is_string($given)) {
            throw new \LogicException('The session start answers the handle it opened: '.$response->getContent());
        }

        return $given;
    }

    /**
     * Forget the browser's session and the guards, as a new process would start without them.
     */
    private function forgetBrowser(): void
    {
        $this->app->make('session')->forgetDrivers();
        $this->app->forgetInstance('session.store');
        $this->app->make('auth')->forgetGuards();
    }
}
