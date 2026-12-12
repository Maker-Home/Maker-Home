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
 * The page the link sent to an address for messages opens, where no first-party frontend is registered
 * (docs/design.md SEC-14, NTF-7, API-13, R80, R242): it says in plain words what pressing does, that
 * notices about a member's record will come to the address, and names nobody, since the address may be
 * somebody else's; the press confirms it, in any browser, signed in or not. A second press from the same
 * browser moments later says it is done. The press is the flow's
 * ({@see SignInFlows::confirmMessageAddress()}), which a first-party frontend's operation runs too.
 */
final readonly class ConfirmMessageAddressPage extends SignInPageController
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
        $details = $this->flows->getOpenedDetails($request, LinkType::MessageAddress);
        if (! $details instanceof LinkDetails) {
            return $this->onTo(SignInPagesAddresses::LINK_NOT_WORKING);
        }

        return $this->page('signIn.confirmMessageAddress', ['address' => (string) $details->url]);
    }

    /**
     * Confirm the address.
     *
     * @param  PressRequest  $form  The press.
     */
    public function press(PressRequest $form): RedirectResponse
    {
        $outcome = $this->flows->confirmMessageAddress($form, null);

        return $this->onTo($outcome instanceof LinkActOutcome ? $outcome->next : SignInPagesAddresses::LINK_NOT_WORKING);
    }

    /**
     * The page that says the address is confirmed.
     */
    public function confirmed(): Response
    {
        return $this->page('signIn.messageAddressConfirmed');
    }
}
