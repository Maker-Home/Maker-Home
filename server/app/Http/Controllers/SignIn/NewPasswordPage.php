<?php

declare(strict_types=1);

namespace App\Http\Controllers\SignIn;

use App\Contracts\SignIn\SecondFactorStep;
use App\Enums\SignIn\SignInFactor;
use App\Enums\SignInPages\LinkKind;
use App\Http\Requests\SignInPages\NewPasswordRequest;
use App\Services\SignInPages\PasswordChanges;
use App\Services\SignInPages\Passwords;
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
 * The page a set-up link or a reset link opens (docs/design.md SEC-20, SEC-21, OPS-31): the person
 * chooses a password, of the least length their account asks and with no rule about kinds of character.
 *
 * Choosing it uses the link up, sets the password, ends every other browser's sign-in session of the
 * person, and goes on from the emailed link as a proven factor, all in one transaction: so a person who
 * has no second factor is signed in, and one who has is sent to the step after the first factor. A person
 * signed in from a set-up link who holds a role and has no second factor, as the command line makes a
 * system admin, is led on to set one up, since their role's powers are live only with one (OPS-31).
 */
final readonly class NewPasswordPage extends SignInPageController
{
    /**
     * @param  Factory  $views  Draws the pages.
     * @param  Redirector  $redirect  Sends the browser on.
     * @param  ConnectionInterface  $database  The one transaction.
     * @param  SignInLinks  $links  The link the browser opened.
     * @param  SignInAccounts  $accounts  The person it names.
     * @param  Passwords  $passwords  What a password must be.
     * @param  PasswordChanges  $changes  Sets it.
     * @param  SignIns  $signIns  Signs the browser in.
     * @param  SecondFactorStep  $secondFactor  Where a person who must set up a second factor is led.
     */
    public function __construct(
        Factory $views,
        Redirector $redirect,
        private ConnectionInterface $database,
        private SignInLinks $links,
        private SignInAccounts $accounts,
        private Passwords $passwords,
        private PasswordChanges $changes,
        private SignIns $signIns,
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
        $link = $this->links->openedIn($request->session(), LinkKind::SetUp, LinkKind::Reset);
        $person = $link === null ? null : $this->accounts->byKey($link->person_id);
        if ($link === null || $person === null) {
            return $this->onTo(SignInPagesAddresses::LINK_NOT_WORKING);
        }

        return $this->page('signIn.newPassword', [
            'setUp' => $link->kind === LinkKind::SetUp,
            'leastLength' => $this->passwords->leastLength($person),
            'suggestedLength' => $this->passwords->suggestedLength($person),
        ]);
    }

    /**
     * Set the password.
     *
     * @param  NewPasswordRequest  $form  The password, twice.
     */
    public function set(NewPasswordRequest $form): RedirectResponse
    {
        $session = $form->session();
        $link = $this->links->openedIn($session, LinkKind::SetUp, LinkKind::Reset);
        $person = $link === null ? null : $this->accounts->byKey($link->person_id);
        if ($link === null || $person === null) {
            return $this->onTo(SignInPagesAddresses::LINK_NOT_WORKING);
        }
        $password = $form->password();
        $refusal = $this->passwords->refusalOf($person, $password);
        if ($refusal !== null) {
            return $this->backTo(SignInPagesAddresses::NEW_PASSWORD, ['password' => $refusal]);
        }
        $next = $this->database->transaction(function () use ($link, $person, $password, $form): ?string {
            if (! $this->links->claim($link)) {
                return null;
            }
            $this->changes->change($person, $password, null);
            $next = $this->signIns->afterFirstFactor($form, $person, SignInFactor::EmailedLink);

            return $link->kind === LinkKind::SetUp && $next === SignInPagesAddresses::SECURITY ? $this->secondFactor->forSetUp($person) ?? $next : $next;
        });
        OpenedLink::forget($session);

        return $this->onTo($next ?? SignInPagesAddresses::LINK_NOT_WORKING);
    }
}
