<?php

declare(strict_types=1);

namespace App\Http\Controllers\SignIn;

use App\Contracts\SignIn\SecondFactorStep;
use App\Enums\SignIn\SignInFactor;
use App\Enums\SignInPages\LinkKind;
use App\Http\Requests\SignInPages\NewPasswordRequest;
use App\Models\People\Person;
use App\Models\SignInPages\SignInLink;
use App\Services\SignInPages\PasswordChanges;
use App\Services\SignInPages\Passwords;
use App\Services\SignInPages\SignInAccounts;
use App\Services\SignInPages\SignInLinks;
use App\Services\SignInPages\SignIns;
use App\Support\Api\AddressFacts;
use App\Support\Refusal;
use App\Support\SecondFactorPages\StepRefused;
use App\Support\SignInPages\OpenedLink;
use App\Support\SignInPages\SignInInProgress;
use App\Support\SignInPages\SignInPagesAddresses;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\Factory;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Redirector;
use Psr\Clock\ClockInterface;

/**
 * The page a set-up link or a reset link opens (docs/design.md SEC-20, SEC-21, OPS-31): the person
 * chooses a password, of the least length their account asks and with no rule about kinds of character.
 *
 * A person who has a second factor gives it first, in this browser, for this link: until they have, the
 * page sends the browser to the step after the first factor and changes nothing, the link staying
 * unused, so the mailbox alone never replaces their password and signs them out everywhere (SEC-2).
 * Choosing it then uses the link up, sets the password, ends every other browser's sign-in session of the
 * person, and signs the browser in, all in one transaction: with the emailed link alone for a person who
 * has no second factor, and with the link and the second factor given for it for one who has. A person
 * signed in from a set-up link who holds a role and has no second factor, as the command line makes a
 * system admin, is led on to set one up, since their role's powers are live only with one (OPS-31). A
 * second press from the same browser moments later sets nothing again and goes where the first went.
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
     * @param  SecondFactorStep  $secondFactor  The second factor the link asks for first, and where a
     *                                          person who must set up a second factor is led.
     * @param  ClockInterface  $clock  When the link was proven.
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
        private ClockInterface $clock,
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
        $step = $this->secondFactor->forLink($link);
        if ($step !== null) {
            return $this->onTo($step);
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
            return $this->onTo($this->again($form) ?? SignInPagesAddresses::LINK_NOT_WORKING);
        }
        $password = $form->password();
        $refusal = $this->passwords->refusalOf($person, $password);
        if ($refusal !== null) {
            return $this->backTo(SignInPagesAddresses::NEW_PASSWORD, ['password' => $refusal]);
        }
        $step = $this->secondFactor->forLink($link);
        if ($step !== null) {
            return $this->onTo($step);
        }
        $secondFactor = $this->secondFactor->linkProof($link);
        try {
            $next = $this->database->transaction(function () use ($link, $person, $password, $form, $session, $secondFactor): ?string {
                if (! $this->links->claim($link, $session)) {
                    return null;
                }
                $this->changes->change($person, $password, null, $form);
                $next = $secondFactor === null ? $this->signIns->afterFirstFactor($form, $person, SignInFactor::EmailedLink) : $this->signInWithBoth($form, $person, $secondFactor);
                $next = $this->onward($link, $person, $next);
                $started = $this->signIns->current();
                if (SignInInProgress::of($session) === null && $started !== null && $started->person_id === $person->id) {
                    $this->links->recordStarted($link, $started, $next);
                }

                return $next;
            });
        } catch (StepRefused) {
            $next = null;
        }
        OpenedLink::forget($session);

        return $this->onTo($next ?? $this->again($form) ?? SignInPagesAddresses::LINK_NOT_WORKING);
    }

    /**
     * Sign the browser in with the emailed link and the second factor given for it: where it goes next.
     *
     * @param  NewPasswordRequest  $form  The page's request.
     * @param  Person  $person  The person, who may sign in.
     * @param  SignInFactor  $secondFactor  The second factor given for the link.
     *
     * @throws StepRefused When the step refuses, as `noCredential`, a person who may no longer sign in:
     *                     the page's transaction rolls back, so no password is set and the link is left
     *                     unused, and the browser is sent to the page that says the link does not work.
     */
    private function signInWithBoth(NewPasswordRequest $form, Person $person, SignInFactor $secondFactor): string
    {
        $signIn = new SignInInProgress($person->publicId(), SignInFactor::EmailedLink, CarbonImmutable::instance($this->clock->now())->utc());
        $session = $this->secondFactor->finishSignIn($signIn, $secondFactor, $this->signIns->deviceOf($form), AddressFacts::of($form)->callerAddress());
        if ($session instanceof Refusal) {
            throw new StepRefused($session);
        }
        $this->signIns->signIn($form, $session);

        return $this->signIns->returnAddress($form);
    }

    /**
     * Where a second press of a link this browser pressed moments ago goes, setting nothing again,
     * whether it came after the first or crossed it and lost the claim: signed in to the session the
     * first started, where the first went; to the step after the first
     * factor, when the first went there; null when there was no such press (R96).
     *
     * @param  NewPasswordRequest  $form  The press.
     */
    private function again(NewPasswordRequest $form): ?string
    {
        $link = $this->links->recentPress($form->session(), LinkKind::SetUp, LinkKind::Reset);
        $person = $link === null ? null : $this->accounts->byKey($link->person_id);
        if ($link === null || $person === null) {
            return null;
        }
        if ($this->signIns->signInAgain($form, $link->started_sign_in_session_id)) {
            return $link->went_to ?? $this->onward($link, $person, $this->signIns->returnAddress($form));
        }
        $inProgress = SignInInProgress::of($form->session());

        return $inProgress === null ? null : $this->secondFactor->forSignIn($inProgress);
    }

    /**
     * Where a press goes once signed in: a person signed in from a set-up link who must set up a second
     * factor is led there first.
     *
     * @param  SignInLink  $link  The link pressed.
     * @param  Person  $person  Its person.
     * @param  string  $next  Where the sign-in goes otherwise.
     */
    private function onward(SignInLink $link, Person $person, string $next): string
    {
        return $link->kind === LinkKind::SetUp && $next === SignInPagesAddresses::SECURITY ? $this->secondFactor->forSetUp($person) ?? $next : $next;
    }
}
