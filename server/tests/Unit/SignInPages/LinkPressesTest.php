<?php

declare(strict_types=1);

namespace Tests\Unit\SignInPages;

use App\Support\SignInPages\LinkPresses;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use PHPUnit\Framework\TestCase;

/**
 * The fingerprints a browser's presses are known by (docs/design.md SEC-20, R96): the session id's, the
 * one its last press kept, and, for a call whose stated handle the store no longer held, the handle's
 * as the step kept it on the request.
 */
final class LinkPressesTest extends TestCase
{
    public function test_a_press_with_a_stated_handle_is_known_by_it_and_by_the_new_session(): void
    {
        $request = self::requestWithSession();
        $stated = hash('sha256', 'the handle the browser stated');
        $request->attributes->set(LinkPresses::PRESSED_AS, $stated);

        LinkPresses::takeStated($request);

        $this->assertSame([$stated, hash('sha256', $request->session()->getId())], LinkPresses::knownAs($request->session()));
    }

    public function test_a_request_of_the_pages_is_known_by_its_session_alone(): void
    {
        $request = self::requestWithSession();

        LinkPresses::takeStated($request);

        $this->assertSame([hash('sha256', $request->session()->getId())], LinkPresses::knownAs($request->session()));
    }

    public function test_a_stated_value_that_is_no_fingerprint_is_not_taken(): void
    {
        $request = self::requestWithSession();
        $request->attributes->set(LinkPresses::PRESSED_AS, 'the handle itself');

        LinkPresses::takeStated($request);

        $this->assertSame([hash('sha256', $request->session()->getId())], LinkPresses::knownAs($request->session()));
    }

    /**
     * A request with a started session of its own.
     */
    private static function requestWithSession(): Request
    {
        $session = new Store('test', new ArraySessionHandler(10));
        $session->start();
        $request = Request::create('/', 'POST');
        $request->setLaravelSession($session);

        return $request;
    }
}
