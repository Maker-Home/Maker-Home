<?php

declare(strict_types=1);

namespace App\Http\Controllers\SignIn;

use App\Contracts\People\PersonRecords;
use App\Contracts\People\SignInAddresses;
use App\Enums\SignInPages\LinkType;
use App\Http\Requests\SignInPages\PressRequest;
use App\Services\SignInPages\SignInAccounts;
use App\Services\SignInPages\SignInLinks;
use App\Support\Audit\RecordGone;
use App\Support\SignInPages\NothingDone;
use App\Support\SignInPages\OpenedLink;
use App\Support\SignInPages\SignInPagesAddresses;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Redirector;

/**
 * The page the link sent to an address for messages opens (docs/design.md SEC-14, NTF-7, R80, R242): it
 * says in plain words what pressing does, that notices about a member's record will come to the
 * address, and names nobody, since the address may be somebody else's; the press confirms it, in any
 * browser, signed in or not, since the link shows only that its owner receives there. The press uses the
 * link up and confirms the address in one transaction; an address changed since the link was sent is
 * not confirmed, and the link stays as it was. An address another person signs in with is confirmed for
 * nobody, and the press is answered as any other, so the page never tells who else is on file. A second
 * press from the same browser moments later says it is done.
 */
final readonly class ConfirmMessageAddressPage extends SignInPageController
{
    /**
     * @param  Factory  $views  Draws the pages.
     * @param  Redirector  $redirect  Sends the browser on.
     * @param  ConnectionResolverInterface  $connections  The one transaction. Its default connection is asked at each call.
     * @param  SignInLinks  $links  The link the browser opened.
     * @param  SignInAccounts  $accounts  The person it names.
     * @param  PersonRecords  $people  Confirms the address.
     * @param  SignInAddresses  $signInAddresses  Whether another person signs in with the address.
     */
    public function __construct(
        Factory $views,
        Redirector $redirect,
        private ConnectionResolverInterface $connections,
        private SignInLinks $links,
        private SignInAccounts $accounts,
        private PersonRecords $people,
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
        $link = $this->links->openedIn($request->session(), LinkType::MessageAddress);
        if ($link === null) {
            return $this->onTo(SignInPagesAddresses::LINK_NOT_WORKING);
        }

        return $this->page('signIn.confirmMessageAddress', ['address' => (string) $link->new_address]);
    }

    /**
     * Confirm the address.
     *
     * @param  PressRequest  $form  The press.
     */
    public function press(PressRequest $form): RedirectResponse
    {
        $session = $form->session();
        $link = $this->links->openedIn($session, LinkType::MessageAddress);
        $person = $link === null ? null : $this->accounts->byKey($link->person_id);
        if ($link === null || $person === null || $link->new_address === null) {
            return $this->onTo($this->again($session));
        }
        $address = $link->new_address;
        try {
            $confirmed = $this->connections->connection()->transaction(function () use ($link, $session, $person, $address): bool {
                if (! $this->links->claim($link, $session)) {
                    return false;
                }
                if ($this->signInAddresses->isTaken($address, $person)) {
                    return true;
                }
                if (! $this->people->confirmEmail($person, $address)) {
                    throw new NothingDone;
                }

                return true;
            });
        } catch (NothingDone|RecordGone) {
            $confirmed = false;
        }
        OpenedLink::forget($session);

        return $this->onTo($confirmed ? SignInPagesAddresses::MESSAGE_ADDRESS_CONFIRMED : $this->again($session));
    }

    /**
     * The page that says the address is confirmed.
     */
    public function confirmed(): Response
    {
        return $this->page('signIn.messageAddressConfirmed');
    }

    /**
     * Where a press goes that confirms nothing: the page that says it is done, when this browser pressed
     * such a link moments ago (R96); otherwise the page that says the link does not work.
     *
     * @param  Session  $session  The browser's session on the sign-in pages.
     */
    private function again(Session $session): string
    {
        return $this->links->recentPress($session, LinkType::MessageAddress) !== null ? SignInPagesAddresses::MESSAGE_ADDRESS_CONFIRMED : SignInPagesAddresses::LINK_NOT_WORKING;
    }
}
