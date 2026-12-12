<?php

declare(strict_types=1);

namespace App\Http\Controllers\SignIn;

use App\Contracts\SignIn\SecondFactorStep;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\SignIn\SignInFactor;
use App\Http\Requests\SignInPages\PressRequest;
use App\Http\Requests\SignInPages\ReauthenticationPasswordRequest;
use App\Models\SignIn\Reauthentication;
use App\Services\SignInPages\Reauthenticating;
use App\Services\SignInPages\ReauthenticationWords;
use App\Support\Refusal;
use App\Support\SignInPages\ReauthenticationOutcome;
use App\Support\SignInPages\SignInPagesAddresses;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Redirector;

/**
 * The page where a reauthentication is given (docs/design.md SEC-59, API-13, R37): the address the operation
 * `requestReauthentication` sends a person to.
 *
 * It says in the server's own words what is about to be done, and the records it is for. The person of
 * the sign-in session that asked proves again: with their password, or with a new emailed link, sent to
 * their sign-in address and opened on the page it leads to; a person who has a second factor is sent to
 * the step after the first factor instead, which alone can record their reauthentication. The reauthentication is recorded for
 * that operation and those records, on that session, and the browser goes back to the address the
 * client gave, with its state, under a new browser session id and forgery secret. Only the browser
 * signed in to the session that asked can give it (R91). A browser that is not signed in to that session
 * while the reauthentication still waits is sent back to the client with the state and `error=signInNeeded`, and no
 * reauthentication is given: the client ends its sign-in, signs the person in again and asks again. A right
 * password shorter than the account now asks proves nothing: the page says so and offers the reset link.
 * A reauthentication that has been given or has run out, or whose session has ended, is answered with one page that
 * says it does not work, and so is a reauthentication a first-party frontend asked with no address to come back to.
 * Every rule of it is {@see Reauthenticating}'s; the page draws, and goes where the flow's outcome says.
 */
final readonly class ReauthenticationPage extends SignInPageController
{
    /** The error a browser not signed in to the reauthentication's session is sent back to the client with. */
    public const string SIGN_IN_NEEDED = 'signInNeeded';

    /**
     * @param  Factory  $views  Draws the pages.
     * @param  Redirector  $redirect  Sends the browser on.
     * @param  Reauthenticating  $reauthenticating  Finds and gives the reauthentication.
     * @param  ReauthenticationWords  $words  What it is for.
     * @param  SecondFactorStep  $secondFactor  The step for a person who has a second factor.
     */
    public function __construct(
        Factory $views,
        Redirector $redirect,
        private Reauthenticating $reauthenticating,
        private ReauthenticationWords $words,
        private SecondFactorStep $secondFactor,
    ) {
        parent::__construct($views, $redirect);
    }

    /**
     * The page; a person who has a second factor goes on to the step after the first factor, where they
     * give it, since nothing else proves them.
     *
     * @param  Request  $request  The request, with the browser's session.
     * @param  string  $reauthenticationId  The reauthentication's id, from the address.
     */
    public function show(Request $request, string $reauthenticationId): Response|RedirectResponse
    {
        $waiting = $this->reauthenticating->waiting($request, $reauthenticationId);
        $reauthentication = $waiting->result;
        if (! $reauthentication instanceof Reauthentication) {
            return $this->respond($waiting);
        }
        $step = $this->secondFactor->getReauthenticationStep($reauthentication);
        if ($step !== null) {
            return $this->onTo($step);
        }

        return $this->page('signIn.reauthentication', [
            'reauthentication' => $reauthentication,
            'action' => $this->words->action($reauthentication),
            'records' => $this->words->records($reauthentication),
            'byPassword' => in_array(SignInFactor::Password, $this->reauthenticating->waysFor($reauthentication), true),
        ]);
    }

    /**
     * Prove with the password.
     *
     * @param  ReauthenticationPasswordRequest  $form  The password.
     * @param  string  $reauthenticationId  The reauthentication's id.
     */
    public function password(ReauthenticationPasswordRequest $form, string $reauthenticationId): RedirectResponse
    {
        return $this->respond($this->reauthenticating->byPassword($form, $reauthenticationId, $form->password()));
    }

    /**
     * Send a new emailed link that gives the reauthentication; a person who has a second factor goes on to the step
     * instead, and is sent no link, since a link never proves them.
     *
     * @param  PressRequest  $form  The press.
     * @param  string  $reauthenticationId  The reauthentication's id.
     */
    public function link(PressRequest $form, string $reauthenticationId): RedirectResponse
    {
        $sent = $this->reauthenticating->sendLink($form, $reauthenticationId);
        if ($sent->result instanceof Reauthentication) {
            $form->session()->flash('status', 'A link has been sent to your sign-in address. Open it to continue.');
        }

        return $this->respond($sent);
    }

    /**
     * The page an emailed link for a reauthentication opens.
     *
     * @param  Request  $request  The request, with the browser's session.
     */
    public function linkShow(Request $request): Response|RedirectResponse
    {
        $opened = $this->reauthenticating->opened($request);
        $reauthentication = $opened->result;
        if (! $reauthentication instanceof Reauthentication) {
            return $this->respond($opened);
        }

        return $this->page('signIn.reauthenticationLink', ['action' => $this->words->action($reauthentication), 'records' => $this->words->records($reauthentication)]);
    }

    /**
     * Prove with the emailed link the browser opened, using it up.
     *
     * @param  PressRequest  $form  The press.
     */
    public function linkPress(PressRequest $form): RedirectResponse
    {
        return $this->respond($this->reauthenticating->byLink($form));
    }

    /**
     * Where the flow's outcome sends the browser: back to the form with what was wrong, where it says so,
     * and otherwise on to its address; a reauthentication given with no address to go back to is one the pages do
     * not give, answered as a link that does not work.
     *
     * @param  ReauthenticationOutcome  $outcome  The flow's outcome.
     */
    private function respond(ReauthenticationOutcome $outcome): RedirectResponse
    {
        $next = $outcome->next ?? SignInPagesAddresses::LINK_NOT_WORKING;
        $refusal = $outcome->result;
        if (! $outcome->back || ! $refusal instanceof Refusal) {
            return $this->onTo($next);
        }

        return $refusal->code === RefusalCode::PasswordTooShort ? $this->tooShort($next, 'password') : $this->backTo($next, $refusal->fields);
    }
}
