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
 * The page the link sent to a new sign-in address opens, where no first-party frontend is registered
 * (docs/design.md MEM-21, SEC-32, API-13): it says which address is about to become the sign-in address,
 * and the press confirms it from that address, which makes the change, and sends the undo's link to the
 * old address once it is made. It signs nobody in. It says that messages will go to the new address too
 * only where the change will move them, which is read from the person's record alone, so it reads the
 * same whether or not another person has the address. What it says and what the press does are the
 * flow's ({@see SignInFlows::getOpenedDetails()}, {@see SignInFlows::confirmSignInAddress()}), which a
 * first-party frontend's operations run too.
 */
final readonly class ConfirmAddressPage extends SignInPageController
{
    /**
     * @param  Factory  $views  Draws the pages.
     * @param  Redirector  $redirect  Sends the browser on.
     * @param  SignInFlows  $flows  What the link says, and the press.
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
        $details = $this->flows->getOpenedDetails($request, LinkType::SignInAddress);
        if (! $details instanceof LinkDetails) {
            return $this->onTo(SignInPagesAddresses::LINK_NOT_WORKING);
        }

        return $this->page('signIn.confirmAddress', [
            'address' => (string) $details->url,
            'messagesMove' => $details->messagesMove,
        ]);
    }

    /**
     * Confirm the new address.
     *
     * @param  PressRequest  $form  The press.
     */
    public function press(PressRequest $form): RedirectResponse
    {
        $outcome = $this->flows->confirmSignInAddress($form, null, null);

        return $this->onTo($outcome instanceof LinkActOutcome ? $outcome->next : SignInPagesAddresses::LINK_NOT_WORKING);
    }

    /**
     * The page that says the new address is confirmed.
     */
    public function confirmed(): Response
    {
        return $this->page('signIn.addressConfirmed');
    }
}
