<?php

declare(strict_types=1);

namespace Tests\Unit\Http\Middleware;

use App\Http\Middleware\RespondToModal;
use App\Services\Admin\AdminFeedback;
use App\Support\Api\ShownRefusal;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Response;

/**
 * A form sent from a modal is answered 204 with where to go once saved, keeps a refusal of its own request on the
 * form's page, and a form not sent from a modal is answered as any form is.
 */
final class RespondToModalTest extends TestCase
{
    /**
     * A form's request with the browser's session, sent from a modal or not.
     *
     * @param  Store  $session  The session.
     * @param  bool  $fromModal  Whether it carries the modal's header.
     */
    private static function sent(Store $session, bool $fromModal = true): Request
    {
        $request = Request::create('/admin/people/OtherOth/memberships', 'POST', [], [], [], $fromModal ? ['HTTP_MH_MODAL' => '1'] : []);
        $request->setLaravelSession($session);

        return $request;
    }

    /**
     * A started session in memory.
     */
    private static function session(): Store
    {
        $session = new Store('test', new ArraySessionHandler(10));
        $session->start();

        return $session;
    }

    /**
     * The middleware's answer to a request that a step behind it answers.
     *
     * @param  Request  $request  The request.
     * @param  \Closure(): Response  $answer  What the controller answers.
     */
    private static function answered(Request $request, \Closure $answer): Response
    {
        return (new RespondToModal)->handle($request, static fn (): Response => $answer());
    }

    public function test_a_saved_form_from_a_modal_is_answered_204_with_where_to_go_and_keeps_its_other_headers(): void
    {
        $response = self::answered(self::sent(self::session()), static function (): Response {
            $redirect = new RedirectResponse('http://localhost/admin/memberships/MemberMe', 303);
            $redirect->headers->set('Cache-Control', 'no-store');
            $redirect->headers->setCookie(Cookie::create('sample', 'value'));

            return $redirect;
        });

        $this->assertSame(204, $response->getStatusCode());
        $this->assertSame('http://localhost/admin/memberships/MemberMe', $response->headers->get(RespondToModal::GO_HEADER));
        $this->assertFalse($response->headers->has('Location'));
        $this->assertSame('', (string) $response->getContent());
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertSame(['sample'], array_map(static fn (Cookie $cookie): string => $cookie->getName(), $response->headers->getCookies()));
    }

    public function test_a_refusal_kept_in_this_request_leaves_the_redirect_to_the_forms_page_standing(): void
    {
        $session = self::session();
        $redirect = new RedirectResponse('http://localhost/admin/people/OtherOth/memberships/new', 303);

        $response = self::answered(self::sent($session), static function () use ($session, $redirect): Response {
            (new AdminFeedback($session))->refused(new ShownRefusal('invalidArgument', 'Some of what was entered needs another look.'), 'assign');

            return $redirect;
        });

        $this->assertSame($redirect, $response);
    }

    public function test_a_refusal_an_earlier_request_kept_does_not_stop_a_save_from_closing_the_modal(): void
    {
        $session = self::session();
        (new AdminFeedback($session))->refused(new ShownRefusal('invalidArgument', 'Some of what was entered needs another look.'), 'assign');
        $session->ageFlashData();

        $response = self::answered(self::sent($session), static fn (): Response => new RedirectResponse('http://localhost/admin/memberships/MemberMe', 303));

        $this->assertSame(204, $response->getStatusCode());
    }

    public function test_a_sentence_that_the_change_was_made_is_not_a_refusal(): void
    {
        $session = self::session();

        $response = self::answered(self::sent($session), static function () use ($session): Response {
            (new AdminFeedback($session))->done('The membership was assigned.');

            return new RedirectResponse('http://localhost/admin/memberships/MemberMe', 303);
        });

        $this->assertSame(204, $response->getStatusCode());
    }

    public function test_a_form_not_sent_from_a_modal_is_answered_as_it_always_was(): void
    {
        $redirect = new RedirectResponse('http://localhost/admin/memberships/MemberMe', 303);

        $this->assertSame($redirect, self::answered(self::sent(self::session(), false), static fn (): Response => $redirect));
    }

    public function test_a_page_drawn_for_a_modal_passes_as_it_came(): void
    {
        $page = new Response('<main>Page expired</main>', 419);

        $this->assertSame($page, self::answered(self::sent(self::session()), static fn (): Response => $page));
    }

    public function test_a_redirect_with_no_session_is_answered_204(): void
    {
        $request = Request::create('/components/modal', 'POST', [], [], [], ['HTTP_MH_MODAL' => '1']);

        $response = self::answered($request, static fn (): Response => new RedirectResponse('http://localhost/sign-in', 302));

        $this->assertSame(204, $response->getStatusCode());
        $this->assertSame('http://localhost/sign-in', $response->headers->get(RespondToModal::GO_HEADER));
    }
}
