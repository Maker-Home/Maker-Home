<?php

declare(strict_types=1);

namespace App\Http\Controllers\SignIn\SecondFactor;

use App\Contracts\SecondFactor\SecondFactorChecks;
use App\Enums\SecondFactor\SecondFactorKind;
use App\Enums\SignInPages\LinkKind;
use App\Http\Requests\SignInPages\PageRequest;
use App\Models\People\Person;
use App\Models\SignInPages\SignInLink;
use App\Services\SecondFactorPages\SecondFactorPagesStep;
use App\Services\SignInPages\SignInAccounts;
use App\Services\SignInPages\SignInLinks;
use App\Support\Refusal;
use App\Support\SecondFactorPages\SecondFactorPagesAddresses;
use App\Support\SignInPages\SignInPagesAddresses;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Redirector;

/**
 * The second factor before a set-up or reset link sets a password (docs/design.md SEC-2, SEC-20, SEC-61):
 * a person who has a second factor gives it before the mailbox alone can replace their password and sign
 * them out everywhere.
 *
 * The page works off the link the browser opened, which stays unused: once the answer is right it is
 * kept in the browser's session for that link, for a few minutes, and the browser goes back to the page
 * that chooses the password, which sets it, uses the link up and signs the person in with both factors.
 * The answer is counted against the person, as at the sign-in step. While the factor is kept for the
 * link, an answer pressed again goes on to that page with nothing checked or counted (R128).
 */
final readonly class LinkStepPage extends StepPageController
{
    /**
     * @param  Factory  $views  Draws the pages.
     * @param  Redirector  $redirect  Sends the browser on.
     * @param  SecondFactorChecks  $checks  The ways a person can prove, and a passkey's challenge.
     * @param  SecondFactorPagesStep  $step  Checks the answer and keeps it for the link.
     * @param  SignInLinks  $links  The link the browser opened.
     * @param  SignInAccounts  $accounts  The person it names.
     */
    public function __construct(
        Factory $views,
        Redirector $redirect,
        SecondFactorChecks $checks,
        private SecondFactorPagesStep $step,
        private SignInLinks $links,
        private SignInAccounts $accounts,
    ) {
        parent::__construct($views, $redirect, $checks);
    }

    /**
     * The page, while the link the browser opened still works and its person has a second factor.
     *
     * @param  Request  $request  The request, with the browser's session.
     */
    public function show(Request $request): Response|RedirectResponse
    {
        [$link, $person] = $this->opened($request->session());
        if ($link === null || $person === null) {
            return $this->onTo(SignInPagesAddresses::LINK_NOT_WORKING);
        }
        if ($this->checks->waysFor($person) === []) {
            return $this->onTo(SignInPagesAddresses::NEW_PASSWORD);
        }

        return $this->stepPage($request->session(), $person, 'Your second factor', 'Give your second factor before you choose a new password.', SecondFactorPagesAddresses::LINK_STEP);
    }

    /**
     * Keep the second factor for the link, once the answer is right.
     *
     * @param  PageRequest  $form  The form.
     * @param  SecondFactorKind  $way  What the person answered with.
     * @param  string  $answer  The code, or the browser's credential.
     * @param  ?string  $ceremony  The passkey's challenge, as kept.
     */
    #[\Override]
    protected function answered(PageRequest $form, SecondFactorKind $way, #[\SensitiveParameter] string $answer, ?string $ceremony): RedirectResponse
    {
        [$link, $person] = $this->opened($form->session());
        if ($link === null || $person === null) {
            return $this->onTo(SignInPagesAddresses::LINK_NOT_WORKING);
        }
        if ($this->step->linkProofKept($link)) {
            return $this->onTo(SignInPagesAddresses::NEW_PASSWORD);
        }
        $checked = $this->step->check($person, $way, $answer, $ceremony);
        if ($checked instanceof Refusal) {
            return $this->wrong(SecondFactorPagesAddresses::LINK_STEP, $checked);
        }
        $this->step->keepLinkProof($link, $way->signInFactor());

        return $this->onTo(SignInPagesAddresses::NEW_PASSWORD);
    }

    /**
     * The step's name.
     */
    #[\Override]
    protected function stepName(): string
    {
        return 'link';
    }

    /**
     * The set-up or reset link the browser opened, with its person; nulls when either is not there.
     *
     * @param  Session  $browser  The browser's session.
     * @return array{0: ?SignInLink, 1: ?Person}
     */
    private function opened(Session $browser): array
    {
        $link = $this->links->openedIn($browser, LinkKind::SetUp, LinkKind::Reset);

        return $link === null ? [null, null] : [$link, $this->accounts->byKey($link->person_id)];
    }
}
