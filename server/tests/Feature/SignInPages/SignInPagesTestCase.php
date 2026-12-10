<?php

declare(strict_types=1);

namespace Tests\Feature\SignInPages;

use App\Contracts\ActorContext;
use App\Contracts\Notifications\Notifier;
use App\Enums\SignIn\SignInSessionType;
use App\Models\People\Person;
use App\Models\SignIn\Client;
use App\Models\SignIn\SignInSession;
use App\Services\SignInPages\Passwords;
use App\Support\SignInPages\SignInPagesAddresses;
use App\Support\SignInPages\SignInPagesQueue;
use Illuminate\Contracts\Hashing\Hasher;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Once;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\SignIn\SignInTestCase;
use Tests\Support\FakeActorContext;
use Tests\Support\SignInPages\CountingHasher;
use Tests\Support\SignInPages\RecordingNotifier;

/**
 * The base of the sign-in pages' integration tests: the pages through the whole kernel, as one browser
 * that keeps the pages' one cookie between requests and starts each request afresh, as a new process
 * would, on the database session store production uses. Notices are recorded and not sent, the hasher counts its checks, and the pages' jobs go on a queue of the
 * test's own, which the test drives with a worker.
 */
abstract class SignInPagesTestCase extends SignInTestCase
{
    /** The pages' cookie, in config/session.php. */
    protected const string COOKIE = '__Host-mhSignIn';

    /** A password long enough for any account. */
    protected const string PASSWORD = 'a sample password long enough';

    protected RecordingNotifier $notifier;

    protected CountingHasher $hasher;

    protected SignInPagesQueue $queue;

    /** The browser's session id, as its cookie holds it; null before it has one. */
    protected ?string $cookie = null;

    /**
     * The address the browser's connection comes from, in its canonical text, which is how the server
     * keeps it: a group written with a leading zero would be kept without it, and a test that looks for
     * the address as written would then find nothing.
     */
    protected string $browserAddress;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->app->make('config')->set('session.driver', 'database');
        $this->notifier = new RecordingNotifier;
        $this->swap(Notifier::class, $this->notifier);
        $this->hasher = new CountingHasher($this->app->make('hash')->driver());
        $this->swap(Hasher::class, $this->hasher);
        $this->queue = new SignInPagesQueue('signInPages'.Str::random(12));
        $this->swap(SignInPagesQueue::class, $this->queue);
        $this->browserAddress = self::randomAddress('2001:db8:20', '7');
    }

    /**
     * A random IPv6 address under a prefix, in its canonical text: the random group never starts with a
     * zero, so the text is the one the server keeps.
     *
     * @param  string  $prefix  The first three groups.
     * @param  string  $last  The last group.
     */
    protected static function randomAddress(string $prefix, string $last): string
    {
        return $prefix.':'.dechex(random_int(0x1000, 0xFFFF)).'::'.$last;
    }

    /**
     * One request of the browser, as a request of its own: the session store, the guards, the redirector
     * and the controllers start afresh, as in a new process, and read the browser's cookie, and the
     * cookie the answer sets is kept.
     *
     * @param  string  $method  The method.
     * @param  string  $uri  The path, with any query.
     * @param  array<string, string>  $form  The form sent.
     * @param  array<string, string>  $server  Server variables to add.
     * @return TestResponse<Response>
     */
    protected function browse(string $method, string $uri, array $form = [], array $server = []): TestResponse
    {
        Once::flush();
        $this->app->make('session')->forgetDrivers();
        $this->app->forgetInstance('session.store');
        $this->app->make('auth')->forgetGuards();
        $this->app->forgetInstance('auth.driver');
        $this->app->forgetInstance('redirect');
        foreach ($this->app->make('router')->getRoutes()->getRoutes() as $route) {
            $route->flushController();
        }
        $cookies = $this->cookie === null ? [] : [self::COOKIE => $this->cookie];
        $response = $this->call($method, $uri, $form, $cookies, [], ['REMOTE_ADDR' => $this->browserAddress, 'HTTP_ACCEPT' => 'text/html', ...$server]);
        foreach ($response->headers->getCookies() as $cookie) {
            if ($cookie->getName() === self::COOKIE) {
                $this->cookie = $cookie->isCleared() ? null : $cookie->getValue();
            }
        }

        return $response;
    }

    /**
     * Everything the browser's session holds, read through the session store as a new request would.
     *
     * @return array<string, mixed>
     */
    protected function sessionValues(): array
    {
        $this->assertNotNull($this->cookie, 'The browser has a session.');
        $this->app->make('session')->forgetDrivers();
        $this->app->forgetInstance('session.store');
        $store = $this->app->make('session')->driver();
        $store->setId((string) $this->cookie);
        $store->start();

        return $store->all();
    }

    /**
     * Follow where an answer sends the browser, on this server.
     *
     * @param  TestResponse<Response>  $response  An answer that sends the browser on.
     * @return TestResponse<Response>
     */
    protected function follow(TestResponse $response): TestResponse
    {
        return $this->browse('GET', $this->pathOf($response));
    }

    /**
     * The path and query an answer sends the browser to.
     *
     * @param  TestResponse<Response>  $response  An answer that sends the browser on.
     */
    protected function pathOf(TestResponse $response): string
    {
        $this->assertContains($response->getStatusCode(), [302, 303], 'The answer sends the browser on.');
        $location = (string) $response->headers->get('Location');
        $query = parse_url($location, PHP_URL_QUERY);

        return (string) parse_url($location, PHP_URL_PATH).(is_string($query) ? '?'.$query : '');
    }

    /**
     * A person whose browser is signed in at the pages with their password, and a token a client got for
     * that browser's session through the authorization code flow.
     *
     * @return array{person: Person, session: SignInSession, client: Client, headers: array<string, string>}
     */
    protected function browserSignedIn(): array
    {
        $person = $this->people->withSignIn();
        $this->givePassword($person);
        $this->signInWithPassword($this->addressOf($person));
        $sessions = $this->openSessionsOf($person);
        $this->assertCount(1, $sessions);
        $client = $this->callers->client();
        $tokens = $this->callers->exchange($client, $this->callers->authorize($sessions[0], $client));

        return ['person' => $person, 'session' => $sessions[0], 'client' => $client['client'], 'headers' => ['Authorization' => 'Bearer '.$tokens['access_token']]];
    }

    /**
     * A token a client got, through the authorization code flow, for a browser's sign-in session.
     *
     * @param  SignInSession  $session  The browser's session.
     * @return array{client: Client, headers: array<string, string>}
     */
    protected function browserToken(SignInSession $session): array
    {
        $client = $this->callers->client();
        $tokens = $this->callers->exchange($client, $this->callers->authorize($session, $client));

        return ['client' => $client['client'], 'headers' => ['Authorization' => 'Bearer '.$tokens['access_token']]];
    }

    /**
     * The id of a reauthentication asked through the operation, for an operation that asks one each time and
     * takes no path parameter.
     *
     * @param  array{client: Client, headers: array<string, string>}  $caller  The caller.
     */
    protected function reauthenticationAskedFor(array $caller): string
    {
        $asked = $this->callOperation('POST', '/api/v1/tokens/current/requestReauthentication', [
            'operationId' => 'registerClient',
            'pathParameters' => (object) [],
            'returnAddress' => $caller['client']->redirect_uris[0],
            'state' => 'state-of-the-sample-client',
        ], $caller['headers']);
        $asked->assertStatus(201);

        return (string) $asked->json('id');
    }

    /**
     * Give a person a password, as the pages would.
     *
     * @param  Person  $person  The person.
     * @param  string  $password  The password.
     */
    protected function givePassword(Person $person, string $password = self::PASSWORD): void
    {
        $this->app->make(Passwords::class)->set($person, $password);
    }

    /**
     * Sign the browser in with a password, through the page.
     *
     * @param  string  $address  The address typed.
     * @param  string  $password  The password typed.
     * @return TestResponse<Response>
     */
    protected function signInWithPassword(string $address, string $password = self::PASSWORD): TestResponse
    {
        return $this->browse('POST', '/signIn/password', ['address' => $address, 'password' => $password]);
    }

    /**
     * The person's sign-in address.
     *
     * @param  Person  $person  The person.
     */
    protected function addressOf(Person $person): string
    {
        $address = DB::table('contact_points')->where('person_id', $person->id)->where('for_sign_in', true)->value('value');
        $this->assertIsString($address);

        return $address;
    }

    /**
     * The person's browsers' sign-in sessions that have not ended, newest last.
     *
     * @param  Person  $person  The person.
     * @return list<SignInSession>
     */
    protected function openSessionsOf(Person $person): array
    {
        return array_values((new SignInSession)->newQuery()->where('person_id', $person->id)->where('type', SignInSessionType::Browser->value)
            ->whereNull('ended_at')->orderBy('id')->get()->all());
    }

    /**
     * Let a worker take every job on the test's queue.
     *
     * @return int How many it took.
     */
    protected function workQueue(): int
    {
        $taken = 0;
        while (DB::table('jobs')->where('queue', $this->queue->name)->exists()) {
            [$exitCode, $output] = $this->runCommand('queue:work', ['--queue' => $this->queue->name, '--once' => true, '--sleep' => 0, '--tries' => 1]);
            $this->assertSame(0, $exitCode, $output);
            $taken++;
            $this->assertLessThan(50, $taken, 'The job queue drains.');
        }
        // The worker ends the actor it acted as; the test goes on acting as it did before.
        $this->app->make(ActorContext::class)->actAs(FakeActorContext::person());

        return $taken;
    }

    /**
     * The jobs waiting on the test's queue.
     */
    protected function waitingJobs(): int
    {
        return DB::table('jobs')->where('queue', $this->queue->name)->count();
    }

    /**
     * The server's own address, path and query, for the secret of the last link a notice of one key
     * carried to an address: the pages answer a link's secret there wherever the link landed, on a
     * first-party frontend of the run or on the server, so these tests drive the pages. Where a link lands
     * is LinkLandingsTest's, and each link's own test's.
     *
     * @param  string  $key  The notice's key.
     * @param  string  $address  The address.
     */
    protected function linkSentTo(string $key, string $address): string
    {
        $sent = $this->notifier->to($key, $address);
        $this->assertNotSame([], $sent, "A {$key} went to the address.");
        $link = $sent[count($sent) - 1]->secrets['link'] ?? null;
        $this->assertIsString($link);

        return $this->onServer($link);
    }

    /**
     * The server's own address, path and query, for the secret a sent link carries, wherever it landed:
     * the run's other tests may leave a first-party frontend registered, and a link sent then lands on it.
     *
     * @param  string  $link  The link's full address, as it was sent.
     */
    protected function onServer(string $link): string
    {
        $secret = self::secretOf($link);
        $this->assertNotSame('', $secret, 'The link carries its secret in its query.');

        return SignInPagesAddresses::LINK.'?'.http_build_query([SignInPagesAddresses::LINK_SECRET => $secret]);
    }

    /**
     * The full address of the last link a notice of one key carried to an address, as it was sent.
     *
     * @param  string  $key  The notice's key.
     * @param  string  $address  The address.
     */
    protected function sentLink(string $key, string $address): string
    {
        $sent = $this->notifier->to($key, $address);
        $this->assertNotSame([], $sent, "A {$key} went to the address.");
        $link = $sent[count($sent) - 1]->secrets['link'] ?? null;
        $this->assertIsString($link);

        return $link;
    }

    /**
     * That a link lands where it should: at the one path a first-party frontend has for links on its
     * origin, or at the server's own address for links where none is given, with its secret in its query
     * as the one field there, and nowhere else in the address.
     *
     * @param  ?string  $origin  The frontend's origin; null for the server's own page.
     * @param  string  $link  The link's full address.
     */
    protected function assertLandsOn(?string $origin, string $link): void
    {
        $secret = self::secretOf($link);
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]{43}$/', $secret, 'The link carries a secret in its query.');
        $this->assertSame(SignInPagesAddresses::LINK_SECRET.'='.$secret, parse_url($link, PHP_URL_QUERY), 'The secret is the query\'s one field.');
        $this->assertSame(1, substr_count($link, $secret), 'The secret is nowhere else in the address.');
        $landing = $origin === null ? rtrim((string) config('app.url'), '/').SignInPagesAddresses::LINK : $origin.SignInPagesAddresses::FRONTEND_LINK;
        $this->assertSame($landing, strstr($link, '?', true));
    }

    /**
     * The path of a link's full address with its query string, which carries the link's secret.
     *
     * @param  string  $address  The link's full address.
     */
    protected static function linkPath(string $address): string
    {
        $query = parse_url($address, PHP_URL_QUERY);

        return (string) parse_url($address, PHP_URL_PATH).(is_string($query) ? '?'.$query : '');
    }

    /**
     * The secret a link's address carries in its query string; empty when it carries none.
     *
     * @param  string  $address  The link's address, full or its path with its query.
     */
    protected static function secretOf(string $address): string
    {
        parse_str((string) parse_url($address, PHP_URL_QUERY), $query);
        $secret = $query['secret'] ?? '';

        return is_string($secret) ? $secret : '';
    }
}
