<?php

declare(strict_types=1);

namespace App\Http\Controllers\SignIn;

use App\Contracts\People\SignInAddresses;
use App\Contracts\SignIn\SecondFactorStep;
use App\Enums\SignIn\SignInFactor;
use App\Enums\SignInPages\LinkKind;
use App\Http\Requests\SignInPages\PressRequest;
use App\Services\SignInPages\SignInAccounts;
use App\Services\SignInPages\SignInLinks;
use App\Services\SignInPages\SignIns;
use App\Support\SignInPages\OpenedLink;
use App\Support\SignInPages\SignInInProgress;
use App\Support\SignInPages\SignInPagesAddresses;
use Illuminate\Contracts\View\Factory;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Redirector;

/**
 * The page an emailed sign-in link opens (docs/design.md SEC-20, SEC-32, R96): it says whose sign-in it
 * is, by name and sign-in address, and, where the browser is signed in as somebody else, that pressing
 * replaces that sign-in; it signs in the browser that presses it, never the one that asked for the link.
 * The press uses the link up and goes on from the factor it proved in one transaction, so a link signs
 * in once. A second press from the same browser moments later, after the first or crossing it, is
 * signed in to the session the first started, and goes where the first went.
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
     * @param  SignInAddresses  $signInAddresses  The address the page names.
     * @param  SecondFactorStep  $secondFactor  Where a second press goes when the first went to the step.
     */
    public function __construct(
        Factory $views,
        Redirector $redirect,
        private ConnectionInterface $database,
        private SignInLinks $links,
        private SignInAccounts $accounts,
        private SignIns $signIns,
        private SignInAddresses $signInAddresses,
        private SecondFactorStep $secondFactor,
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
        $link = $this->links->openedIn($request->session(), LinkKind::SignIn);
        $person = $link === null ? null : $this->accounts->byKey($link->person_id);
        if ($person === null) {
            return $this->onTo(SignInPagesAddresses::LINK_NOT_WORKING);
        }
        $current = $this->signIns->current();

        return $this->page('signIn.emailedLink', [
            'name' => $person->name,
            'address' => $this->signInAddresses->of($person)?->value,
            'replaces' => $current !== null && $current->person_id !== $person->id ? $current->person->name : null,
        ]);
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
            return $this->onTo($this->again($form) ?? SignInPagesAddresses::LINK_NOT_WORKING);
        }
        $next = $this->database->transaction(function () use ($link, $person, $form, $session): ?string {
            if (! $this->links->claim($link, $session)) {
                return null;
            }
            $next = $this->signIns->afterFirstFactor($form, $person, SignInFactor::EmailedLink);
            $started = $this->signIns->current();
            if (SignInInProgress::of($session) === null && $started !== null && $started->person_id === $person->id) {
                $this->links->recordStarted($link, $started, $next);
            }

            return $next;
        });
        OpenedLink::forget($session);

        return $this->onTo($next ?? $this->again($form) ?? SignInPagesAddresses::LINK_NOT_WORKING);
    }

    /**
     * Where a second press of a link this browser pressed moments ago goes, whether it came after the
     * first or crossed it and lost the claim: signed in to the session the first started, where the first
     * went; to the step after the first factor, when the first went there; null when there was no such
     * press.
     *
     * @param  PressRequest  $form  The press.
     */
    private function again(PressRequest $form): ?string
    {
        $link = $this->links->recentPress($form->session(), LinkKind::SignIn);
        if ($link === null) {
            return null;
        }
        if ($this->signIns->signInAgain($form, $link->started_sign_in_session_id)) {
            return $link->went_to ?? $this->signIns->returnAddress($form);
        }
        $inProgress = SignInInProgress::of($form->session());

        return $inProgress === null ? null : $this->secondFactor->forSignIn($inProgress);
    }
}
