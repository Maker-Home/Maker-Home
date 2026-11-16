<?php

declare(strict_types=1);

namespace Tests\Feature\FrontendSignInLinks;

use App\Enums\Catalogue\RateLimitClass;
use App\Models\SignInPages\SignInLink;
use App\Services\RateLimits\TrustedCallerAddress;
use App\Services\SignInPages\SignInLinks;
use App\Support\FirstParty\FirstPartyCall;
use App\Support\RateLimits\RateLimitSettings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Once;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\FirstParty\FirstPartyTestCase;
use Tests\Feature\SecondFactorPages\SecondFactorPagesTestCase;
use Tests\Support\FirstParty\MarkedFrontend;
use Tests\Support\FirstParty\MarkedFrontends;

/**
 * The base of the integration tests of the tag frontendSignInLinks: its operations through the whole
 * kernel, called through a frontend of the test's own with a marked key, as {@see FirstPartyTestCase}
 * calls them, beside the sign-in pages' notices, queue and recorded log, so a link asked through the
 * frontend is sent by a worker and taken from the notice it went in, and the server's own pages can be
 * driven in the same test. Each call is a request of its own, as in a new process, and finds the
 * browser only by the handle it states. Each test states a browser's address of its own, with the
 * sign-in class's number a source may call a minute raised, so the run's other tests spend none of it.
 */
abstract class FrontendSignInLinksTestCase extends SecondFactorPagesTestCase
{
    /** Where the operations are, under the API. */
    protected const string BASE = '/api/v1/frontendSignIns/';

    protected MarkedFrontends $frontends;

    protected MarkedFrontend $frontend;

    /** The browser's address the frontend states, the test's own. */
    protected string $statedAddress;

    /** The opening a press names where the test knows of none: of the right shape, and held by no browser. */
    protected const string NO_OPENING = '0000000000000000000000';

    /** @var array<string, string> The opening each handle's browser last opened, as the frontend's page would carry it to the press. */
    protected array $openings = [];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->frontends = $this->app->make(MarkedFrontends::class);
        $this->frontend = $this->frontends->make();
        $this->statedAddress = self::randomAddress('2001:db8:41', '9');
        $this->settings->set(RateLimitSettings::perSource(RateLimitClass::SignIn), 1_000);
    }

    /**
     * Call an operation as a request of its own, the browser's session, the guards and the controllers
     * made afresh.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $uri  The path, with any query.
     * @param  ?array<string, mixed>  $body  The JSON body; null sends none.
     * @param  array<string, string>  $headers  Headers to send.
     * @return TestResponse<Response>
     */
    #[\Override]
    protected function callOperation(string $method, string $uri, ?array $body = null, array $headers = []): TestResponse
    {
        Once::flush();
        $this->app->make('session')->forgetDrivers();
        $this->app->forgetInstance('session.store');
        $this->app->make('auth')->forgetGuards();
        $this->app->forgetInstance('auth.driver');
        foreach ($this->app->make('router')->getRoutes()->getRoutes() as $route) {
            $route->flushController();
        }

        return parent::callOperation($method, $uri, $body, $headers);
    }

    /**
     * Call one of the tag's operations through the test's frontend, for a browser. A press, or a new
     * password, that names no opening names the one the browser's handle last opened, as the frontend's
     * page carries it, and the handle an answer gives goes on holding it.
     *
     * @param  string  $operation  The last segment of its path, such as `linkRequests`.
     * @param  ?array<string, mixed>  $body  The body; null sends none.
     * @param  ?string  $handle  The browser's handle; null to state none.
     * @param  array<string, string>  $more  More headers, or replacements.
     * @return TestResponse<Response>
     */
    protected function pass(string $operation, ?array $body = null, ?string $handle = null, array $more = []): TestResponse
    {
        $opening = $handle === null ? null : ($this->openings[$handle] ?? null);
        if (in_array($operation, ['linkPresses', 'newPasswords'], true) && ! array_key_exists('openingId', $body ?? [])) {
            $body = [...$body ?? [], 'openingId' => $opening ?? self::NO_OPENING];
        }
        $response = $this->callOperation('POST', self::BASE.$operation, $body, $this->frontend->headers($handle, [TrustedCallerAddress::STATED_ADDRESS_HEADER => $this->statedAddress, ...$more]));
        $answered = $response->headers->get(FirstPartyCall::HANDLE_HEADER);
        if (is_string($answered)) {
            $openedNow = $operation === 'openedLinks' ? $response->json('openingId') : null;
            if (is_string($openedNow)) {
                $this->openings[$answered] = $openedNow;
            } elseif ($opening !== null && $operation !== 'openedLinks') {
                $this->openings[$answered] = $opening;
            }
        }

        return $response;
    }

    /**
     * The handle an answer gives the browser.
     *
     * @param  TestResponse<Response>  $response  The answer.
     */
    protected function handleOf(TestResponse $response): string
    {
        $handle = $response->headers->get(FirstPartyCall::HANDLE_HEADER);
        $this->assertIsString($handle, 'The answer carries the browser\'s handle.');

        return $handle;
    }

    /**
     * Ask for a link through the frontend, let the worker send it, and take the secret of the one that
     * went to the address, which lands on the frontend.
     *
     * @param  string  $address  The address.
     * @param  string  $type  `signIn` or `passwordReset`.
     * @param  string  $notice  The notice the link goes in.
     */
    protected function linkFor(string $address, string $type, string $notice): string
    {
        $this->pass('linkRequests', ['address' => $address, 'type' => $type])->assertStatus(202);
        $this->workQueue();
        $sent = $this->notifier->to($notice, $address);
        $this->assertNotSame([], $sent, "A {$notice} went to the address.");
        $link = $sent[count($sent) - 1]->secrets['link'] ?? null;
        $this->assertIsString($link);
        $this->assertStringStartsWith($this->frontend->origin.'/signIn/link?secret=', $link, 'The link lands on the frontend that asked.');

        return self::secretOf($link);
    }

    /**
     * Open a link in a new browser through the frontend: the browser's handle, the link kept in its session.
     *
     * @param  string  $secret  The link's secret.
     */
    protected function opened(string $secret): string
    {
        $response = $this->pass('openedLinks', ['secret' => $secret]);
        $response->assertStatus(200);

        return $this->handleOf($response);
    }

    /**
     * Press the sign-in link a browser opened.
     *
     * @param  string  $handle  The browser's handle.
     * @return TestResponse<Response>
     */
    protected function press(string $handle): TestResponse
    {
        return $this->pass('linkPresses', null, $handle);
    }

    /**
     * The link a secret opens, as it is stored now.
     *
     * @param  string  $secret  The secret.
     */
    protected function linkOf(string $secret): SignInLink
    {
        return (new SignInLink)->newQuery()->where('fingerprint', SignInLinks::fingerprint($secret))->firstOrFail();
    }

    /**
     * Whether the session store holds a row for a handle.
     *
     * @param  string  $handle  The handle.
     */
    protected function hasRow(string $handle): bool
    {
        return DB::table('sessions')->where('id', $handle)->exists();
    }

    /**
     * Everything the session a handle names holds, read through the session store as a new request would.
     *
     * @param  string  $handle  The handle.
     * @return array<string, mixed>
     */
    protected function handleValues(string $handle): array
    {
        Once::flush();
        $this->app->make('session')->forgetDrivers();
        $this->app->forgetInstance('session.store');
        $store = $this->app->make('session')->driver();
        $store->setId($handle);
        $store->start();

        return $store->all();
    }
}
