<?php

declare(strict_types=1);

namespace App\Http\Controllers\SignIn;

use App\Enums\SignInPages\LinkType;
use App\Http\Requests\SignInPages\PressRequest;
use App\Services\SignInPages\SignInFlows;
use App\Support\SignInPages\LinkActOutcome;
use App\Support\SignInPages\LinkDetails;
use App\Support\SignInPages\SignInPagesAddresses;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Redirector;

/**
 * The page the link sent to an old sign-in address opens, where no first-party frontend is registered
 * (docs/design.md MEM-21, SEC-32, API-13, R95): it says that pressing puts this address back as the
 * sign-in address and signs the person out everywhere, and the press does it, in any browser. It signs
 * nobody in. The page that says it is done offers the reset link, since whoever moved the address may
 * also have changed the password. The press is the flow's ({@see SignInFlows::undoSignInAddress()}),
 * which a first-party frontend's operation runs too.
 */
final readonly class UndoAddressPage extends SignInPageController
{
    /**
     * @param  Factory  $views  Draws the pages.
     * @param  Redirector  $redirect  Sends the browser on.
     * @param  SignInFlows  $flows  Whether the link works, and the press.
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
        if (! $this->flows->getOpenedDetails($request, LinkType::UndoSignInAddress) instanceof LinkDetails) {
            return $this->onTo(SignInPagesAddresses::LINK_NOT_WORKING);
        }

        return $this->page('signIn.undoAddress');
    }

    /**
     * Undo the change.
     *
     * @param  PressRequest  $form  The press.
     */
    public function press(PressRequest $form): RedirectResponse
    {
        $outcome = $this->flows->undoSignInAddress($form, null);

        return $this->onTo($outcome instanceof LinkActOutcome ? $outcome->next : SignInPagesAddresses::LINK_NOT_WORKING);
    }

    /**
     * The page that says the old address is back.
     */
    public function undone(): Response
    {
        return $this->page('signIn.addressUndone');
    }
}
