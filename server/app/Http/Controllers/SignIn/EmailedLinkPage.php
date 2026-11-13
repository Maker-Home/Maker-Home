<?php

declare(strict_types=1);

namespace App\Http\Controllers\SignIn;

use App\Enums\SignIn\SignInFactor;
use App\Enums\SignInPages\LinkKind;
use App\Http\Requests\SignInPages\PressRequest;
use App\Services\SignInPages\SignInAccounts;
use App\Services\SignInPages\SignInLinks;
use App\Services\SignInPages\SignIns;
use App\Support\SignInPages\OpenedLink;
use App\Support\SignInPages\SignInPagesAddresses;
use Illuminate\Contracts\View\Factory;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Redirector;

/**
 * The page an emailed sign-in link opens (docs/design.md SEC-20, SEC-32): it says the browser is about to
 * be signed in, and signs in the browser that presses it, never the one that asked for the link. The
 * press uses the link up and goes on from the factor it proved in one transaction, so a link signs in
 * once.
 */
final readonly class EmailedLinkPage extends SignInPageController
{
    /**
     * @param  Factory  $views  Draws the pages.
     * @param  Redirector  $redirect  Sends the browser on.
     * @param  ConnectionInterface  $database  The one transaction.
     * @param  SignInLinks  $links  The link the browser opened.
     * @param  SignInAccounts  $accounts  The person it names.
     * @param  SignIns  $signIns  Signs the browser in.
     */
    public function __construct(
        Factory $views,
        Redirector $redirect,
        private ConnectionInterface $database,
        private SignInLinks $links,
        private SignInAccounts $accounts,
        private SignIns $signIns,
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
        if ($this->links->openedIn($request->session(), LinkKind::SignIn) === null) {
            return $this->onTo(SignInPagesAddresses::LINK_NOT_WORKING);
        }

        return $this->page('signIn.emailedLink');
    }

    /**
     * Sign in.
     *
     * @param  PressRequest  $form  The press.
     */
    public function press(PressRequest $form): RedirectResponse
    {
        $session = $form->session();
        $link = $this->links->openedIn($session, LinkKind::SignIn);
        $person = $link === null ? null : $this->accounts->byKey($link->person_id);
        if ($link === null || $person === null) {
            return $this->onTo(SignInPagesAddresses::LINK_NOT_WORKING);
        }
        $next = $this->database->transaction(fn (): ?string => $this->links->claim($link)
            ? $this->signIns->afterFirstFactor($form, $person, SignInFactor::EmailedLink)
            : null);
        OpenedLink::forget($session);

        return $this->onTo($next ?? SignInPagesAddresses::LINK_NOT_WORKING);
    }
}
