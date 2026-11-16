<?php

declare(strict_types=1);

namespace App\Http\Controllers\SignIn;

use App\Enums\SignInPages\LinkType;
use App\Http\Requests\SignInPages\PressRequest;
use App\Services\SignInPages\SignInAddressUndos;
use App\Services\SignInPages\SignInLinks;
use App\Support\SignInPages\OpenedLink;
use App\Support\SignInPages\SignInPagesAddresses;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Redirector;

/**
 * The page the link sent to an old sign-in address opens (docs/design.md MEM-21, SEC-32, R95): it says
 * that pressing puts this address back as the sign-in address and signs the person out everywhere, and
 * the press does it, in any browser. It signs nobody in. The page that says it is done offers the reset
 * link, since whoever moved the address may also have changed the password.
 */
final readonly class UndoAddressPage extends SignInPageController
{
    /**
     * @param  Factory  $views  Draws the pages.
     * @param  Redirector  $redirect  Sends the browser on.
     * @param  SignInLinks  $links  The link the browser opened.
     * @param  SignInAddressUndos  $undos  Makes the undo.
     */
    public function __construct(
        Factory $views,
        Redirector $redirect,
        private SignInLinks $links,
        private SignInAddressUndos $undos,
    ) {
        parent::__construct($views, $redirect);
    }

    /**
     * The page, while the link the browser opened still works.
     *
     * @param  Request  $request  The request, with the browser's session.
     */
    public function show(Request $request): Response|RedirectResponse
    {
        if ($this->links->openedIn($request->session(), LinkType::UndoSignInAddress) === null) {
            return $this->onTo(SignInPagesAddresses::LINK_NOT_WORKING);
        }

        return $this->page('signIn.undoAddress');
    }

    /**
     * Undo the change.
     *
     * @param  PressRequest  $form  The press.
     */
    public function press(PressRequest $form): RedirectResponse
    {
        $session = $form->session();
        $link = $this->links->openedIn($session, LinkType::UndoSignInAddress);
        if ($link === null) {
            return $this->onTo($this->again($session));
        }
        $undone = $this->undos->undo($link, $session);
        OpenedLink::forget($session);

        return $this->onTo($undone ? SignInPagesAddresses::ADDRESS_UNDONE : $this->again($session));
    }

    /**
     * Where a press goes that undoes nothing: the page that says the address is back, when this browser
     * pressed an undo's link moments ago, after this press or crossing it (R96); otherwise the page that
     * says the link does not work.
     *
     * @param  Session  $session  The browser's session on the sign-in pages.
     */
    private function again(Session $session): string
    {
        return $this->links->recentPress($session, LinkType::UndoSignInAddress) !== null ? SignInPagesAddresses::ADDRESS_UNDONE : SignInPagesAddresses::LINK_NOT_WORKING;
    }

    /**
     * The page that says the old address is back.
     */
    public function undone(): Response
    {
        return $this->page('signIn.addressUndone');
    }
}
