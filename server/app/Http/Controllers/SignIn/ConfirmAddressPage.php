<?php

declare(strict_types=1);

namespace App\Http\Controllers\SignIn;

use App\Contracts\People\SignInAddresses;
use App\Enums\SignInPages\LinkType;
use App\Http\Requests\SignInPages\PressRequest;
use App\Services\SignInPages\SignInAccounts;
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
 * makes the change, and sends the undo's link to the old address once it is made. It signs nobody in. It
 * says that messages will go to the new address too only where the change will move them, which is read
 * from the person's record alone, so it reads the same whether or not another person has the address. A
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
     * @param  SignInAccounts  $accounts  Finds the person the link names.
     * @param  SignInAddresses  $signInAddresses  Whether the change will move the person's messages too.
     */
    public function __construct(
        Factory $views,
        Redirector $redirect,
        private SignInLinks $links,
        private SignInAddressRequests $requests,
        private SignInAccounts $accounts,
        private SignInAddresses $signInAddresses,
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
        $link = $this->links->openedIn($request->session(), LinkType::SignInAddress);
        if ($link === null) {
            return $this->onTo(SignInPagesAddresses::LINK_NOT_WORKING);
        }

        $person = $this->accounts->byKey($link->person_id);

        return $this->page('signIn.confirmAddress', [
            'address' => (string) $link->new_address,
            'messagesMove' => $person !== null && $this->signInAddresses->movesMessages($person),
        ]);
    }

    /**
     * Confirm the new address.
     *
     * @param  PressRequest  $form  The press.
     */
    public function press(PressRequest $form): RedirectResponse
    {
        $session = $form->session();
        $link = $this->links->openedIn($session, LinkType::SignInAddress);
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
        return $this->links->recentPress($session, LinkType::SignInAddress) !== null ? SignInPagesAddresses::ADDRESS_CONFIRMED : SignInPagesAddresses::LINK_NOT_WORKING;
    }

    /**
     * The page that says the new address is confirmed.
     */
    public function confirmed(): Response
    {
        return $this->page('signIn.addressConfirmed');
    }
}
