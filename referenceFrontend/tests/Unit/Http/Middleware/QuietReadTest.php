<?php

declare(strict_types=1);

namespace Tests\Unit\Http\Middleware;

use App\Http\Middleware\RequireSignIn;
use App\Http\Middleware\StartBrowserSession;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use PHPUnit\Framework\TestCase;

/**
 * Which requests are quiet reads (App\Http\Middleware\StartBrowserSession): a GET with the header, of a
 * page that asks for a sign-in, that takes no sign-in secret and is no link's landing.
 * Every other request with the header is answered, and its session written, as any request is.
 */
final class QuietReadTest extends TestCase
{
    public function test_a_get_of_a_signed_in_page_with_the_header_is_a_quiet_read(): void
    {
        $this->assertTrue(StartBrowserSession::isQuietRead(self::request('GET', '/admin/reports/aReport', signedIn: true)));
        $this->assertFalse(StartBrowserSession::isQuietRead(self::request('GET', '/admin/reports/aReport', signedIn: true, header: false)), 'Without the header.');
    }

    public function test_a_post_with_the_header_is_written_as_ever(): void
    {
        $this->assertFalse(StartBrowserSession::isQuietRead(self::request('POST', '/admin/reports/aReport', signedIn: true)));
    }

    public function test_the_header_is_not_heeded_on_a_page_that_asks_no_sign_in_takes_a_secret_or_that_a_link_lands_on(): void
    {
        $this->assertFalse(StartBrowserSession::isQuietRead(self::request('GET', '/signIn/finish', name: 'signIn.finish')), 'The sign-in\'s finish.');
        $this->assertFalse(StartBrowserSession::isQuietRead(self::request('GET', '/signIn', name: 'signIn.start')), 'A sign-in page.');
        $this->assertFalse(StartBrowserSession::isQuietRead(self::request('GET', '/signIn/link', name: 'signIn.link')), 'A link\'s landing.');
        $this->assertFalse(StartBrowserSession::isQuietRead(self::request('GET', '/lists/manage', name: 'lists.landManage')), 'A link\'s landing that asks no sign-in.');
        $this->assertFalse(StartBrowserSession::isQuietRead(self::request('GET', '/confirm/again', signedIn: true, name: 'confirm.again')), 'A signed-in page of the dialog that confirms it is you.');
        $this->assertFalse(StartBrowserSession::isQuietRead(self::request('GET', '/portal/security/password', signedIn: true)), 'A security page.');
        $this->assertFalse(StartBrowserSession::isQuietRead(self::request('GET', '/events/anEvent', name: 'events.event')), 'A public page.');
        $this->assertFalse(StartBrowserSession::isQuietRead(self::request('GET', '/components/inPlace', name: 'kit.inPlace')), 'A page of the kit.');
    }

    /**
     * A request for a route, as the router gives it to the session's step.
     *
     * @param  string  $method  Its method.
     * @param  string  $path  Its path.
     * @param  bool  $signedIn  Whether the route asks for a sign-in.
     * @param  string  $name  The route's name.
     * @param  bool  $header  Whether it carries the header of a quiet read.
     */
    private static function request(string $method, string $path, bool $signedIn = false, string $name = 'a.page', bool $header = true): Request
    {
        $route = (new Route($method, ltrim($path, '/'), static fn (): string => ''))->name($name)->middleware($signedIn ? ['web', RequireSignIn::ALIAS] : ['web']);
        $request = Request::create($path, $method, [], [], [], $header ? ['HTTP_'.strtoupper(str_replace('-', '_', StartBrowserSession::QUIET_READ_HEADER)) => 'aPart'] : []);
        $request->setRouteResolver(static fn (): Route => $route);

        return $request;
    }
}
