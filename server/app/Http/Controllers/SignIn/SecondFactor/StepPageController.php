<?php

declare(strict_types=1);

namespace App\Http\Controllers\SignIn\SecondFactor;

use App\Contracts\SecondFactor\SecondFactorChecks;
use App\Enums\SecondFactor\SecondFactorType;
use App\Http\Controllers\SignIn\SignInPageController;
use App\Http\Requests\SignInPages\PageRequest;
use App\Http\Requests\SignInPages\SecondFactor\CodeRequest;
use App\Http\Requests\SignInPages\SecondFactor\PasskeyAnswerRequest;
use App\Models\People\Person;
use App\Services\SecondFactorPages\StepFlows;
use App\Support\Refusal;
use App\Support\SecondFactorPages\KeptInBrowser;
use App\Support\SecondFactorPages\SecondFactorPagesUrls;
use App\Support\SecondFactorPages\StepOffer;
use App\Support\SecondFactorPages\StepOutcome;
use App\Support\SignInPages\PageChallenge;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Redirector;

/**
 * The base of the step after the first factor (docs/design.md SEC-2, SEC-59, D117): one page that asks a
 * person for their second factor, in the ways they can give it, and three forms that answer it.
 *
 * The page offers only the ways the person has set up: a passkey or security key, a code from an
 * authenticator app, and a recovery code while they have one unused, whose form opens in place of the
 * code's at the page's fragment `#recoveryCode`. A wrong answer sends the browser
 * back to the page saying what was not right, in the same words whichever way it was given, so nothing
 * is told about the person beyond the ways the page offered. A passkey's challenge is made each time the
 * page is drawn, kept in the browser's server-side session for its one answer, and handed to the pages'
 * one script in an attribute of its form. A person whose passkeys were all made at a first-party
 * frontend's address, where they alone work, is told so beside the recovery code the page offers them,
 * so nobody is let through on one factor or left with no way they understand. What a step offers is one {@see StepOffer}, made in one place
 * for a page and for an operation; the rules of the sign-in's step and of a link's are in their flow
 * ({@see StepFlows}), and a page only draws an offer or goes where an outcome says.
 */
abstract readonly class StepPageController extends SignInPageController
{
    /** The field a wrong recovery code is named by, and the fragment of the page that opens its form. */
    private const string RECOVERY_CODE_FIELD = 'recoveryCode';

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
        return $this->answered($form, SecondFactorType::AuthenticatorCode, $form->code(), null);
    }

    /**
     * Answer with a recovery code.
     *
     * @param  CodeRequest  $form  The code.
     */
    public function recoveryCode(CodeRequest $form): RedirectResponse
    {
        return $this->answered($form, SecondFactorType::RecoveryCode, $form->code(), null);
    }

    /**
     * Answer with a passkey or security key, to the challenge the page made.
     *
     * @param  PasskeyAnswerRequest  $form  The browser's answer.
     */
    public function passkey(PasskeyAnswerRequest $form): RedirectResponse
    {
        return $this->answered($form, SecondFactorType::PasskeyOrSecurityKey, $form->answer(), KeptInBrowser::takeCeremony($form->session(), $this->stepName()));
    }

    /**
     * Go on from an answer.
     *
     * @param  PageRequest  $form  The form, with the browser's session and the route's parameters.
     * @param  SecondFactorType  $way  What the person answered with.
     * @param  string  $answer  The code as typed, or the browser's credential as JSON.
     * @param  ?string  $ceremony  What the server kept of the passkey's challenge, for a passkey.
     */
    abstract protected function answered(PageRequest $form, SecondFactorType $way, #[\SensitiveParameter] string $answer, ?string $ceremony): RedirectResponse;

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
     * @param  ?string  $action  What is about to be done, for a reauthentication or a change.
     * @param  list<string>  $records  The records it is for.
     * @param  bool  $startAgain  Whether the page offers to drop the sign-in in progress and start again.
     */
    protected function stepPage(Session $browser, Person $person, string $title, string $intro, string $base, ?string $action = null, array $records = [], bool $startAgain = false): Response
    {
        return $this->offeredPage(StepOffer::make($this->checks, $browser, $this->stepName(), $person), $title, $intro, $base, $action, $records, $startAgain);
    }

    /**
     * The page that asks the person for their second factor, drawn from what the step offers them, its
     * passkey challenge already kept.
     *
     * @param  StepOffer  $offer  The ways offered, and the passkey challenge's options.
     * @param  string  $title  The page's title.
     * @param  string  $intro  What the page says first.
     * @param  string  $base  The path the page's forms post to, before the way.
     * @param  ?string  $action  What is about to be done, for a reauthentication or a change.
     * @param  list<string>  $records  The records it is for.
     * @param  bool  $startAgain  Whether the page offers to drop the sign-in in progress and start again.
     * @param  ?PageChallenge  $challenge  The check the page draws, at a step of signing in that asks one; null for none.
     *
     * @throws \JsonException When the passkey options cannot be written as JSON.
     */
    protected function offeredPage(StepOffer $offer, string $title, string $intro, string $base, ?string $action = null, array $records = [], bool $startAgain = false, ?PageChallenge $challenge = null): Response
    {
        return $this->page('signIn.secondFactor.step', [
            'title' => $title,
            'intro' => $intro,
            'base' => $base,
            'ways' => $offer->wayValues(),
            'elsewhere' => $offer->elsewhere,
            'passkeyOptions' => $offer->passkeyOptionsJson(),
            'passkeyScript' => SecondFactorPagesUrls::passkeyScript(),
            'action' => $action,
            'records' => $records,
            'startAgain' => $startAgain,
            'startAgainAddress' => SecondFactorPagesUrls::START_AGAIN,
            'challenge' => $challenge,
        ]);
    }

    /**
     * Send the browser where a step's flow left it: back to the step's page with what was not right, or
     * on to the outcome's address with its line, where it has one.
     *
     * @param  Request  $request  The request, with the browser's session.
     * @param  StepOutcome  $outcome  What the flow answered.
     */
    protected function goOn(Request $request, StepOutcome $outcome): RedirectResponse
    {
        if ($outcome->answeredWrong && $outcome->refusal !== null) {
            return $this->wrong($outcome->url, $outcome->refusal);
        }
        if ($outcome->notice !== null) {
            $request->session()->flash('status', $outcome->notice);
        }

        return $this->onTo($outcome->url);
    }

    /**
     * Send the browser back to the step's page with what was not right: after a wrong recovery code, at
     * the fragment that opens the recovery code's form.
     *
     * @param  string  $url  The step's page.
     * @param  Refusal  $refusal  The check's refusal.
     */
    protected function wrong(string $url, Refusal $refusal): RedirectResponse
    {
        $fragment = array_key_exists(self::RECOVERY_CODE_FIELD, $refusal->fields) ? '#'.self::RECOVERY_CODE_FIELD : '';

        return $this->backTo($url.$fragment, $refusal->fields !== [] ? $refusal->fields : ['secondFactor' => $refusal->message]);
    }
}
