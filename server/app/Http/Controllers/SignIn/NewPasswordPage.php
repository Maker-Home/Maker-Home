<?php

declare(strict_types=1);

namespace App\Http\Controllers\SignIn;

use App\Enums\Catalogue\RefusalCode;
use App\Enums\SignInPages\LinkType;
use App\Http\Requests\SignInPages\NewPasswordRequest;
use App\Http\Requests\SignInPages\PageRequest;
use App\Services\SignInPages\SignInFlows;
use App\Services\SignInPages\SignInPageChallenges;
use App\Support\SignInPages\LinkDetails;
use App\Support\SignInPages\SignInOutcome;
use App\Support\SignInPages\SignInPagesUrls;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Redirector;

/**
 * The page a set-up link or a reset link opens, and a sign-in with a temporary password leads to
 * (docs/design.md SEC-20, SEC-21, SEC-69, OPS-31): the person chooses a password, of the least length their
 * account asks and with no rule about types of character.
 *
 * Setting it is the flow's ({@see SignInFlows::setPassword()}), which a first-party frontend's operation
 * runs too. A person who has a second factor gives it first, in this browser, for this link: until they
 * have, the page sends the browser to the step after the first factor and changes nothing, the link
 * staying unused, so the mailbox alone never replaces their password and signs them out everywhere
 * (SEC-2). Choosing it then uses the link up, sets the password, ends every other browser's sign-in
 * session of the person, and signs the browser in, all in one transaction. A person signed in from a
 * set-up link who holds a role and has no second factor, as the command line makes a system admin, is
 * led on to set one up, since their role's powers are live only with one (OPS-31). A second press from
 * the same browser moments later sets nothing again and goes where the first went.
 */
final readonly class NewPasswordPage extends SignInPageController
{
    /**
     * @param  Factory  $views  Draws the pages.
     * @param  Redirector  $redirect  Sends the browser on.
     * @param  SignInFlows  $flows  What the link says, and the password it sets.
     * @param  SignInPageChallenges  $challenges  The check the form draws.
     */
    public function __construct(
        Factory $views,
        Redirector $redirect,
        private SignInFlows $flows,
        private SignInPageChallenges $challenges,
    ) {
        parent::__construct($views, $redirect);
    }

    /**
     * The page, while the link the browser opened still works; the second factor's step first, where the
     * link asks it.
     *
     * @param  Request  $request  The request, with the browser's session.
     */
    public function show(Request $request): Response|RedirectResponse
    {
        $details = $this->flows->getOpenedDetails($request, ...LinkType::SETS_PASSWORD);
        if (! $details instanceof LinkDetails) {
            return $this->onTo(SignInPagesUrls::LINK_NOT_WORKING);
        }
        if ($details->stepFirst !== null) {
            return $this->onTo($details->stepFirst);
        }

        return $this->page('signIn.newPassword', [
            'setUp' => $details->type === LinkType::SetUp,
            'minPasswordLength' => $details->minPasswordLength,
            'suggestedPasswordLength' => $details->suggestedPasswordLength,
            'challenge' => $this->challenges->for($request),
        ]);
    }

    /**
     * Set the password.
     *
     * @param  NewPasswordRequest  $form  The password, twice.
     */
    public function set(NewPasswordRequest $form): RedirectResponse
    {
        $outcome = $this->flows->setPassword($form, $form->password(), null, $form->challengeAnswer());
        if ($outcome instanceof SignInOutcome) {
            return $this->onTo($outcome->next);
        }

        return match ($outcome->code) {
            RefusalCode::InvalidArgument => $this->backTo(SignInPagesUrls::NEW_PASSWORD, ['password' => $outcome->message]),
            RefusalCode::ChallengeNeeded, RefusalCode::Unavailable => $this->backTo(SignInPagesUrls::NEW_PASSWORD, [PageRequest::CHALLENGE_FIELD => $outcome->message]),
            default => $this->onTo(SignInPagesUrls::LINK_NOT_WORKING),
        };
    }
}
