<?php

declare(strict_types=1);

namespace App\Http\Controllers\SignIn;

use App\Enums\SignInPages\LinkType;
use App\Http\Requests\SignInPages\AddressRequest;
use App\Http\Requests\SignInPages\PageRequest;
use App\Services\SignInPages\LinkLandings;
use App\Services\SignInPages\SignInFlows;
use App\Services\SignInPages\SignInPageChallenges;
use App\Support\Refusal;
use App\Support\SignInPages\SignInPagesUrls;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Redirector;

/**
 * The page that asks for a link to set a new password (docs/design.md SEC-16, SEC-20): it answers at
 * once, and the same for every address, and leaves whether to send the link to a job, so the page does
 * the same work whether or not the address is on file. A new link leaves any older one working, and lands
 * on the first-party frontend that sent the browser here, where one did ({@see LinkLandings}). The ask
 * is the flow's ({@see SignInFlows}), which a first-party frontend's operation runs too. While a step of
 * signing in asks a check of the caller (SEC-15), the form draws it ({@see SignInPageChallenges}).
 */
final readonly class ResetPage extends SignInPageController
{
    /**
     * @param  Factory  $views  Draws the pages.
     * @param  Redirector  $redirect  Sends the browser on.
     * @param  SignInFlows  $flows  Asks for the link.
     * @param  LinkLandings  $landings  The frontend that sent the browser here.
     * @param  SignInPageChallenges  $challenges  The check the form draws.
     */
    public function __construct(
        Factory $views,
        Redirector $redirect,
        private SignInFlows $flows,
        private LinkLandings $landings,
        private SignInPageChallenges $challenges,
    ) {
        parent::__construct($views, $redirect);
    }

    /**
     * The page.
     *
     * @param  Request  $request  The request.
     */
    public function show(Request $request): Response
    {
        return $this->page('signIn.reset', ['challenge' => $this->challenges->for($request)]);
    }

    /**
     * Ask for the link.
     *
     * @param  AddressRequest  $form  The address.
     */
    public function send(AddressRequest $form): RedirectResponse
    {
        $asked = $this->flows->askLink($form, $form->address(), LinkType::Reset, $this->landings->sentFrom($form), $form->challengeAnswer());
        if ($asked !== true) {
            $refusal = $asked instanceof Refusal ? $asked : $asked->refusal;

            return $this->backTo(SignInPagesUrls::RESET, [PageRequest::CHALLENGE_FIELD => $refusal->message], ['address' => $form->address()]);
        }

        return $this->onTo(SignInPagesUrls::LINK_SENT);
    }
}
