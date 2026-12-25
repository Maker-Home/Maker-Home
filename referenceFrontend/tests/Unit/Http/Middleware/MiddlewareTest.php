<?php

declare(strict_types=1);

namespace Tests\Unit\Http\Middleware;

use App\Http\Controllers\Public\Sessions\WalkInCodes;
use App\Http\Middleware\CheckCallerAddress;
use App\Http\Middleware\ContentSecurityHeaders;
use App\Http\Middleware\MarkCacheControl;
use App\Http\Middleware\SecureOnConnector;
use App\Http\Middleware\TraceRequest;
use App\Services\Api\CallerAddress;
use App\Services\Api\RequestDeadline;
use App\Support\FrontendWiring;
use App\Support\SignIn\TokenGrant;
use Carbon\CarbonImmutable;
use Illuminate\Events\Dispatcher;
use Illuminate\Http\Request;
use Illuminate\Log\Context\Repository;
use Illuminate\Routing\Route;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Tests\Support\FixedClock;
use Tests\Support\FixedRandomSource;
use Tests\Support\MemorySignInStore;

/**
 * The frontend's middleware: the content security policy on every answer, HTTPS told to the browser for a year, a
 * request id and a deadline for each request, a signed-in person's page theirs alone and never stored, and the front's
 * headers believed only as the wiring names them (SEC-18, SEC-19).
 */
final class MiddlewareTest extends TestCase
{
    public function test_every_answer_carries_the_policy_with_nothing_inline_and_no_other_host(): void
    {
        $response = (new ContentSecurityHeaders)->handle(Request::create('/'), static fn (): Response => new Response('page'));

        $policy = (string) $response->headers->get('Content-Security-Policy');
        $this->assertStringContainsString("default-src 'self'", $policy);
        $this->assertStringContainsString("script-src 'self';", $policy);
        $this->assertStringContainsString("style-src 'self';", $policy);
        $this->assertStringContainsString("img-src 'self' data: blob:;", $policy);
        $this->assertStringContainsString("media-src 'self' blob:;", $policy);
        $this->assertStringContainsString("frame-ancestors 'none'", $policy);
        $this->assertStringNotContainsString('unsafe', $policy);
        $this->assertStringNotContainsString('http', $policy);
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
    }

    public function test_every_answer_to_a_secure_request_tells_the_browser_to_use_https_for_a_year_and_a_plain_one_does_not(): void
    {
        $secure = (new ContentSecurityHeaders)->handle(Request::create('https://members.example.org/sign-in'), static fn (): Response => new Response('page'));
        $plain = (new ContentSecurityHeaders)->handle(Request::create('http://localhost/sign-in'), static fn (): Response => new Response('page'));

        $this->assertSame('max-age=31536000', $secure->headers->get('Strict-Transport-Security'));
        $this->assertFalse($plain->headers->has('Strict-Transport-Security'), 'A browser ignores it over plain HTTP, and a developer\'s plain address is left alone.');
    }

    public function test_each_request_gets_an_id_of_its_own_in_the_context_and_on_the_answer(): void
    {
        $context = new Repository(new Dispatcher);
        $trace = new TraceRequest(new FixedRandomSource, $context, new RequestDeadline(new FixedClock(CarbonImmutable::now('UTC')), $context, 50));
        $request = Request::create('/', 'GET', [], [], [], ['HTTP_MH_REQUEST_ID' => 'chosenByTheBrowser']);

        $first = $trace->handle($request, static fn (): Response => new Response('page'));
        $firstId = $context->get(TraceRequest::CONTEXT_KEY);
        $second = $trace->handle($request, static fn (): Response => new Response('page'));

        $this->assertSame($firstId, $first->headers->get('MH-Request-Id'));
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', (string) $firstId);
        $this->assertNotSame($first->headers->get('MH-Request-Id'), $second->headers->get('MH-Request-Id'));
    }

    public function test_each_request_starts_its_deadline_before_anything_inside_it_runs(): void
    {
        $context = new Repository(new Dispatcher);
        $clock = new FixedClock(CarbonImmutable::now('UTC'));
        $deadline = new RequestDeadline($clock, $context, 50);
        $clock->advance(-30);
        $deadline->start();
        $clock->advance(30);
        $left = null;

        (new TraceRequest(new FixedRandomSource, $context, $deadline))->handle(Request::create('/'), static function () use ($deadline, $clock, &$left): Response {
            $clock->advance(20);
            $left = $deadline->secondsLeft();

            return new Response('page');
        });

        $this->assertEqualsWithDelta(30.0, $left, 0.001);
    }

    public function test_a_page_served_to_a_signed_in_person_is_theirs_alone_and_anyone_elses_is_left_as_made(): void
    {
        $signedIn = new MarkCacheControl(new MemorySignInStore(new TokenGrant('access', 'refresh', time() + 600)), new Repository(new Dispatcher));
        $nobody = new MarkCacheControl(new MemorySignInStore, new Repository(new Dispatcher));

        $this->assertSame('no-cache, private', $signedIn->handle(self::routed('/portal', 'portal.home'), static fn (): Response => new Response('page', 200, ['Cache-Control' => 'max-age=60, public']))->headers->get('Cache-Control'));
        $this->assertSame('max-age=60, private', $nobody->handle(self::routed('/', 'public.home'), static fn (): Response => new Response('page', 200, ['Cache-Control' => 'max-age=60, private']))->headers->get('Cache-Control'));
    }

    public function test_an_answer_of_the_admin_area_is_never_stored_whatever_its_controller_said(): void
    {
        $signedIn = new MarkCacheControl(new MemorySignInStore(new TokenGrant('access', 'refresh', time() + 600)), new Repository(new Dispatcher));

        $page = $signedIn->handle(self::routed('/admin/people', 'admin.people.index'), static fn (): Response => new Response('page'));
        $file = $signedIn->handle(self::routed('/admin/sessions/e1/pictures/p1', 'admin.events.picture'), static fn (): Response => new Response('bytes', 200, ['Cache-Control' => 'private, max-age=31536000, immutable']));

        $this->assertSame('no-store, private', $page->headers->get('Cache-Control'));
        $this->assertSame('no-store, private', $file->headers->get('Cache-Control'));
    }

    public function test_a_private_file_at_an_address_that_changes_with_it_keeps_its_year_and_a_no_store_answer_keeps_no_store(): void
    {
        $signedIn = new MarkCacheControl(new MemorySignInStore(new TokenGrant('access', 'refresh', time() + 600)), new Repository(new Dispatcher));

        $photo = $signedIn->handle(self::routed('/photos/people/Ph0to001/photo', 'photos.show'), static fn (): Response => new Response('bytes', 200, ['Cache-Control' => 'private, max-age=31536000, immutable']));
        $secret = $signedIn->handle(self::routed('/portal/badge/time', 'portal.badge.time'), static fn (): Response => new Response('{}', 200, ['Cache-Control' => 'no-store']));
        $public = $signedIn->handle(self::routed('/portal/x', 'portal.x'), static fn (): Response => new Response('bytes', 200, ['Cache-Control' => 'public, max-age=31536000, immutable']));

        $this->assertSame('immutable, max-age=31536000, private', $photo->headers->get('Cache-Control'));
        $this->assertSame('no-store, private', $secret->headers->get('Cache-Control'));
        $this->assertSame('no-cache, private', $public->headers->get('Cache-Control'), 'Nothing served to a signed-in person is ever public.');
    }

    public function test_an_answer_whose_session_held_what_a_person_typed_or_started_is_private(): void
    {
        $context = new Repository(new Dispatcher);
        $mark = new MarkCacheControl(new MemorySignInStore, $context);
        $session = new Store('test', new ArraySessionHandler(10));
        $this->assertFalse(MarkCacheControl::holdsPersonal($session), 'An empty session holds nothing of a person.');
        foreach (['_old_input' => ['name' => 'Sample Child'], 'purchase.kept' => ['p1' => ['id' => 'p1', 'etag' => '"r6db2d142c0d90f2eb2822ed814602e8f"']], 'checkout.kept' => ['c1' => []], 'events.purchases' => ['e1' => []], 'links.tokens' => ['l1' => []], WalkInCodes::SESSION => ['e1' => ['id' => 'w1', 'etag' => '"rb6ad3c4577dcc40b97fad14a57355d4e"']]] as $key => $value) {
            $held = new Store('test', new ArraySessionHandler(10));
            $held->put($key, $value);
            $this->assertTrue(MarkCacheControl::holdsPersonal($held), "A session that holds {$key} holds what a person typed or started.");
        }
        $page = static fn (): Response => new Response('page', 200, ['Cache-Control' => 'max-age=60, public']);

        $this->assertSame('max-age=60, public', $mark->handle(self::routed('/', 'public.home'), $page)->headers->get('Cache-Control'));
        $context->addHidden(MarkCacheControl::HELD_PERSONAL, true);
        $this->assertSame('no-cache, private', $mark->handle(self::routed('/', 'public.home'), $page)->headers->get('Cache-Control'));
    }

    public function test_the_mark_is_read_after_the_page_so_the_answer_that_signs_in_carries_it(): void
    {
        $store = new MemorySignInStore;

        $response = (new MarkCacheControl($store, new Repository(new Dispatcher)))->handle(self::routed('/sign-in/finish', 'signIn.finish'), static function () use ($store): Response {
            $store->signIn(new TokenGrant('access', 'refresh', time() + 600));

            return new Response('signed in', 200, ['Cache-Control' => 'public, max-age=60']);
        });

        $this->assertSame('no-cache, private', $response->headers->get('Cache-Control'));
    }

    public function test_an_answer_made_before_the_sign_in_ended_in_the_request_is_private(): void
    {
        $store = new MemorySignInStore(new TokenGrant('access', 'refresh', time() + 600));

        $response = (new MarkCacheControl($store, new Repository(new Dispatcher)))->handle(self::routed('/', 'public.home'), static function () use ($store): Response {
            $store->grant();
            $store->signOut();

            return new Response('a page made from the person\'s calls', 200, ['Cache-Control' => 'public, max-age=60']);
        });

        $this->assertSame('no-cache, private', $response->headers->get('Cache-Control'));
    }

    public function test_a_believed_front_header_that_is_not_an_address_is_refused(): void
    {
        $check = new CheckCallerAddress(new CallerAddress('CF-Connecting-IP'));
        $request = Request::create('/', 'GET', [], [], [], ['REMOTE_ADDR' => 'unix:', 'MH_LISTENER' => 'connector', 'HTTP_CF_CONNECTING_IP' => '203.0.113.9, 198.51.100.7']);

        $this->expectException(BadRequestHttpException::class);
        $check->handle($request, static fn (): Response => new Response('page'));
    }

    public function test_a_request_with_an_address_goes_through(): void
    {
        $check = new CheckCallerAddress(new CallerAddress('CF-Connecting-IP'));
        $request = Request::create('/', 'GET', [], [], [], ['REMOTE_ADDR' => 'unix:', 'MH_LISTENER' => 'connector', 'HTTP_CF_CONNECTING_IP' => '203.0.113.9']);

        $this->assertSame('page', $check->handle($request, static fn (): Response => new Response('page'))->getContent());
    }

    public function test_on_the_connectors_listener_a_request_the_front_reached_over_plain_http_is_sent_to_https_and_not_served(): void
    {
        $secure = new SecureOnConnector(FrontendWiring::fromConfiguration([]));
        $served = false;
        $request = Request::create('http://members.example.org/sign-in/return?code=c&state=s', 'GET', [], [], [], ['MH_LISTENER' => 'connector', 'REMOTE_ADDR' => 'unix:', 'HTTP_X_FORWARDED_PROTO' => 'http']);

        $answer = $secure->handle($request, static function () use (&$served): Response {
            $served = true;

            return new Response('page');
        });

        $this->assertFalse($served);
        $this->assertSame(308, $answer->getStatusCode());
        $this->assertSame('https://members.example.org/sign-in/return?code=c&state=s', $answer->headers->get('Location'));
        $unstated = $secure->handle(Request::create('http://members.example.org/', 'GET', [], [], [], ['MH_LISTENER' => 'connector']), static fn (): Response => new Response('page'));
        $this->assertSame(308, $unstated->getStatusCode(), 'A scheme the front does not state is not taken for HTTPS.');
    }

    public function test_on_the_connectors_listener_only_the_header_the_wiring_names_makes_a_request_secure(): void
    {
        $secure = new SecureOnConnector(FrontendWiring::fromConfiguration(['front_scheme_header' => 'X-Front-Scheme']));
        $page = static fn (Request $passed): Response => new Response($passed->isSecure() ? 'secure' : 'plain');

        $named = $secure->handle(Request::create('http://members.example.org/', 'GET', [], [], [], ['MH_LISTENER' => 'connector', 'HTTP_X_FRONT_SCHEME' => 'https']), $page);
        $other = $secure->handle(Request::create('http://members.example.org/', 'GET', [], [], [], ['MH_LISTENER' => 'connector', 'HTTP_X_FORWARDED_PROTO' => 'https']), $page);
        $direct = $secure->handle(Request::create('http://members.example.org/', 'GET', [], [], [], ['MH_LISTENER' => 'direct', 'HTTP_X_FRONT_SCHEME' => 'https']), $page);

        $this->assertSame('secure', $named->getContent());
        $this->assertSame(308, $other->getStatusCode());
        $this->assertSame('plain', $direct->getContent(), 'On another listener no header makes a request secure.');
    }

    /**
     * A GET request bound to a route of the given name, as the router leaves it for the web group.
     *
     * @param  string  $path  The address.
     * @param  string  $name  The route's name.
     */
    private static function routed(string $path, string $name): Request
    {
        $request = Request::create($path);
        $route = (new Route(['GET'], ltrim($path, '/'), static fn (): string => ''))->name($name);
        $request->setRouteResolver(static fn (): Route => $route);

        return $request;
    }
}
