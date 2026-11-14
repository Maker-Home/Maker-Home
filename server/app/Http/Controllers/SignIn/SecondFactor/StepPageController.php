<?php

declare(strict_types=1);

namespace App\Http\Controllers\SignIn\SecondFactor;

use App\Contracts\SecondFactor\SecondFactorChecks;
use App\Enums\SecondFactor\SecondFactorKind;
use App\Http\Controllers\SignIn\SignInPageController;
use App\Http\Requests\SignInPages\PageRequest;
use App\Http\Requests\SignInPages\SecondFactor\CodeRequest;
use App\Http\Requests\SignInPages\SecondFactor\PasskeyAnswerRequest;
use App\Models\People\Person;
use App\Support\Refusal;
use App\Support\SecondFactorPages\KeptInBrowser;
use App\Support\SecondFactorPages\SecondFactorPagesAddresses;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;
use Illuminate\Routing\Redirector;

/**
 * The base of the step after the first factor (docs/design.md SEC-2, SEC-59, D117): one page that asks a
 * person for their second factor, in the ways they can give it, and three forms that answer it.
 *
 * The page offers only the ways the person has set up: a passkey or security key, a code from an
 * authenticator app, and a recovery code while they have one unused. A wrong answer sends the browser
 * back to the page saying what was not right, in the same words whichever way it was given, so nothing
 * is told about the person beyond the ways the page offered. A passkey's challenge is made each time the
 * page is drawn, kept in the browser's server-side session for its one answer, and handed to the pages'
 * one script in an attribute of its form.
 */
abstract readonly class StepPageController extends SignInPageController
{
    /**
     * @param  Factory  $views  Draws the pages.
     * @param  Redirector  $redirect  Sends the browser on.
     * @param  SecondFactorChecks  $checks  The ways a person can prove, and a passkey's challenge.
     */
    public function __construct(
        Factory $views,
        Redirector $redirect,
        protected SecondFactorChecks $checks,
    ) {
        parent::__construct($views, $redirect);
    }

    /**
     * Answer with a code from an authenticator app.
     *
     * @param  CodeRequest  $form  The code.
     */
    public function code(CodeRequest $form): RedirectResponse
    {
        return $this->answered($form, SecondFactorKind::AuthenticatorCode, $form->code(), null);
    }

    /**
     * Answer with a recovery code.
     *
     * @param  CodeRequest  $form  The code.
     */
    public function recoveryCode(CodeRequest $form): RedirectResponse
    {
        return $this->answered($form, SecondFactorKind::RecoveryCode, $form->code(), null);
    }

    /**
     * Answer with a passkey or security key, to the challenge the page made.
     *
     * @param  PasskeyAnswerRequest  $form  The browser's answer.
     */
    public function passkey(PasskeyAnswerRequest $form): RedirectResponse
    {
        return $this->answered($form, SecondFactorKind::PasskeyOrSecurityKey, $form->answer(), KeptInBrowser::takeCeremony($form->session(), $this->stepName()));
    }

    /**
     * Go on from an answer.
     *
     * @param  PageRequest  $form  The form, with the browser's session and the route's parameters.
     * @param  SecondFactorKind  $way  What the person answered with.
     * @param  string  $answer  The code as typed, or the browser's credential as JSON.
     * @param  ?string  $ceremony  What the server kept of the passkey's challenge, for a passkey.
     */
    abstract protected function answered(PageRequest $form, SecondFactorKind $way, #[\SensitiveParameter] string $answer, ?string $ceremony): RedirectResponse;

    /**
     * The step's name, under which its passkey challenge is kept.
     */
    abstract protected function stepName(): string;

    /**
     * The page that asks the person for their second factor.
     *
     * @param  Session  $browser  The browser's session, where a passkey's challenge is kept.
     * @param  Person  $person  The person proving.
     * @param  string  $title  The page's title.
     * @param  string  $intro  What the page says first.
     * @param  string  $base  The path the page's forms post to, before the way.
     * @param  ?string  $action  What is about to be done, for a fresh proof or a change.
     * @param  list<string>  $records  The records it is for.
     * @param  bool  $startAgain  Whether the page offers to drop the sign-in in progress and start again.
     */
    protected function stepPage(Session $browser, Person $person, string $title, string $intro, string $base, ?string $action = null, array $records = [], bool $startAgain = false): Response
    {
        $ways = array_map(static fn (SecondFactorKind $way): string => $way->value, $this->checks->waysFor($person));
        $options = null;
        if (in_array(SecondFactorKind::PasskeyOrSecurityKey->value, $ways, true)) {
            $ceremony = $this->checks->beginPasskeyCheck($person);
            KeptInBrowser::keepCeremony($browser, $this->stepName(), $ceremony->kept);
            $options = json_encode($ceremony->forBrowser, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        }

        return $this->page('signIn.secondFactor.step', [
            'title' => $title,
            'intro' => $intro,
            'base' => $base,
            'ways' => $ways,
            'passkeyOptions' => $options,
            'passkeyScript' => SecondFactorPagesAddresses::passkeyScript(),
            'action' => $action,
            'records' => $records,
            'startAgain' => $startAgain,
            'startAgainAddress' => SecondFactorPagesAddresses::START_AGAIN,
        ]);
    }

    /**
     * Send the browser back to the step's page with what was not right.
     *
     * @param  string  $address  The step's page.
     * @param  Refusal  $refusal  The check's refusal.
     */
    protected function wrong(string $address, Refusal $refusal): RedirectResponse
    {
        return $this->backTo($address, $refusal->fields !== [] ? $refusal->fields : ['secondFactor' => $refusal->message]);
    }
}
