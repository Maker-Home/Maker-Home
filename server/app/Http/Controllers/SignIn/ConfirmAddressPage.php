<?php

declare(strict_types=1);

namespace App\Http\Controllers\SignIn;

use App\Enums\SignInPages\LinkKind;
use App\Http\Requests\SignInPages\PressRequest;
use App\Services\SignInPages\SignInAddressRequests;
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
 * The page the link sent to a new sign-in address opens (docs/design.md MEM-21, SEC-32): it says which
 * address is about to become the sign-in address, and the press confirms it from that address, which
 * makes the change, and sends the undo's link to the old address once it is made. It signs nobody in. A
 * change to an address another person signs in with is answered exactly as one that was made. A second
 * press from the same browser moments later is answered as the first was, and confirms nothing again.
 */
final readonly class ConfirmAddressPage extends SignInPageController
{
    /**
     * @param  Factory  $views  Draws the pages.
     * @param  Redirector  $redirect  Sends the browser on.
     * @param  SignInLinks  $links  The link the browser opened.
     * @param  SignInAddressRequests  $requests  Confirms the change.
     */
    public function __construct(
        Factory $views,
        Redirector $redirect,
        private SignInLinks $links,
        private SignInAddressRequests $requests,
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
        $link = $this->links->openedIn($request->session(), LinkKind::SignInAddress);
        if ($link === null) {
            return $this->onTo(SignInPagesAddresses::LINK_NOT_WORKING);
        }

        return $this->page('signIn.confirmAddress', ['address' => (string) $link->new_address]);
    }

    /**
     * Confirm the new address.
     *
     * @param  PressRequest  $form  The press.
     */
    public function press(PressRequest $form): RedirectResponse
    {
        $session = $form->session();
        $link = $this->links->openedIn($session, LinkKind::SignInAddress);
        if ($link === null) {
            return $this->onTo($this->again($session));
        }
        $confirmed = $this->requests->confirm($link, $session);
        OpenedLink::forget($session);
        if ($confirmed === false) {
            return $this->onTo($this->again($session));
        }

        return $this->onTo(SignInPagesAddresses::ADDRESS_CONFIRMED);
    }

    /**
     * Where a press goes that finds no link it can use: the page that says the address is confirmed,
     * when this browser pressed a confirming link moments ago, after this press or crossing it (R96);
     * otherwise the page that says the link does not work.
     *
     * @param  Session  $session  The browser's session on the sign-in pages.
     */
    private function again(Session $session): string
    {
        return $this->links->recentPress($session, LinkKind::SignInAddress) !== null ? SignInPagesAddresses::ADDRESS_CONFIRMED : SignInPagesAddresses::LINK_NOT_WORKING;
    }

    /**
     * The page that says the new address is confirmed.
     */
    public function confirmed(): Response
    {
        return $this->page('signIn.addressConfirmed');
    }
}
