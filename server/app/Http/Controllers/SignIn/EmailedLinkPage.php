<?php

declare(strict_types=1);

namespace App\Http\Controllers\SignIn;

use App\Enums\SignInPages\LinkType;
use App\Http\Requests\SignInPages\PressRequest;
use App\Services\SignInPages\SignInFlows;
use App\Support\SignInPages\LinkDetails;
use App\Support\SignInPages\SignInOutcome;
use App\Support\SignInPages\SignInPagesAddresses;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Redirector;

/**
 * The page an emailed sign-in link opens (docs/design.md SEC-20, SEC-32, R96): it says whose sign-in it
 * is, by name and sign-in address, and, where the browser is signed in as somebody else, that pressing
 * replaces that sign-in; it signs in the browser that presses it, never the one that asked for the link.
 * The press is the flow's ({@see SignInFlows::pressLink()}), which a first-party frontend's operation
 * runs too: it uses the link up and goes on from the factor it proved in one transaction, so a link
 * signs in once, and a second press from the same browser moments later goes where the first went.
 */
final readonly class EmailedLinkPage extends SignInPageController
{
    /**
     * @param  Factory  $views  Draws the pages.
     * @param  Redirector  $redirect  Sends the browser on.
     * @param  SignInFlows  $flows  What the link says, and its press.
     */
    public function __construct(
        Factory $views,
        Redirector $redirect,
        private SignInFlows $flows,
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
        $details = $this->flows->getOpenedDetails($request, LinkType::SignIn);
        if (! $details instanceof LinkDetails) {
            return $this->onTo(SignInPagesAddresses::LINK_NOT_WORKING);
        }

        return $this->page('signIn.emailedLink', [
            'name' => $details->name,
            'address' => $details->signInAddress,
            'replaces' => $details->replaces,
        ]);
    }

    /**
     * Sign in.
     *
     * @param  PressRequest  $form  The press.
     */
    public function press(PressRequest $form): RedirectResponse
    {
        $outcome = $this->flows->pressLink($form);

        return $this->onTo($outcome instanceof SignInOutcome ? $outcome->next : SignInPagesAddresses::LINK_NOT_WORKING);
    }
}
