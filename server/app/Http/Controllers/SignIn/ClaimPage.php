<?php

declare(strict_types=1);

namespace App\Http\Controllers\SignIn;

use App\Contracts\SettingsReader;
use App\Enums\Catalogue\RefusalCode;
use App\Http\Requests\SignInPages\AddressRequest;
use App\Http\Requests\SignInPages\NewPasswordRequest;
use App\Services\SignInPages\SignInFlows;
use App\Support\SignInPages\ClaimLinkFacts;
use App\Support\SignInPages\SignInOutcome;
use App\Support\SignInPages\SignInPagesAddresses;
use App\Support\System\SystemSettings;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Redirector;

/**
 * The pages a claim's link opens (docs/design.md MIG-4, W-72, SEC-20): the person chooses a first
 * password, and the page shows nothing of the record until that is done, not even whose it is.
 *
 * Choosing it is the flow's ({@see SignInFlows::claim()}), which a first-party frontend's operation runs
 * too: it uses the link up, sets the password, signs the browser in and makes the address the link was
 * sent to the person's sign-in address, in one transaction, and ends on a page that says the sign-in is
 * set and links to the portal; a person who holds a role is led first to set up a second factor. Where
 * that address cannot be theirs, nothing is changed, and the browser is sent to a page that asks for an
 * address of their own, which says nothing of why; a new claim's link goes there, if it can, and the
 * page that follows says the same whatever is on file.
 */
final readonly class ClaimPage extends SignInPageController
{
    /**
     * @param  Factory  $views  Draws the pages.
     * @param  Redirector  $redirect  Sends the browser on.
     * @param  SignInFlows  $flows  What the link says, and the claim.
     * @param  SettingsReader  $settings  The portal's address.
     */
    public function __construct(
        Factory $views,
        Redirector $redirect,
        private SignInFlows $flows,
        private SettingsReader $settings,
    ) {
        parent::__construct($views, $redirect);
    }

    /**
     * The page, while the claim's link the browser opened still works.
     *
     * @param  Request  $request  The request, with the browser's session.
     */
    public function show(Request $request): Response|RedirectResponse
    {
        $facts = $this->flows->openedClaim($request);
        if (! $facts instanceof ClaimLinkFacts) {
            return $this->onTo(SignInPagesAddresses::LINK_NOT_WORKING);
        }

        return $this->page('signIn.claim', ['minPasswordLength' => $facts->minPasswordLength, 'suggestedPasswordLength' => $facts->suggestedPasswordLength]);
    }

    /**
     * Claim the record with the password chosen.
     *
     * @param  NewPasswordRequest  $form  The password, twice.
     */
    public function claim(NewPasswordRequest $form): RedirectResponse
    {
        $outcome = $this->flows->claim($form, $form->password());
        if ($outcome instanceof SignInOutcome) {
            return $this->onTo($outcome->next);
        }

        return match ($outcome->code) {
            RefusalCode::Malformed => $this->backTo(SignInPagesAddresses::CLAIM, ['password' => $outcome->message]),
            RefusalCode::ClaimNeedsOwnAddress => $this->onTo(SignInPagesAddresses::CLAIM_ADDRESS),
            default => $this->onTo(SignInPagesAddresses::LINK_NOT_WORKING),
        };
    }

    /**
     * The page that asks for an address of the person's own, while the claim's link still works.
     *
     * @param  Request  $request  The request, with the browser's session.
     */
    public function address(Request $request): Response|RedirectResponse
    {
        if (! $this->flows->openedClaim($request) instanceof ClaimLinkFacts) {
            return $this->onTo(SignInPagesAddresses::LINK_NOT_WORKING);
        }

        return $this->page('signIn.claimAddress');
    }

    /**
     * Ask for a claim's link to the address given.
     *
     * @param  AddressRequest  $form  The address.
     */
    public function sendToAddress(AddressRequest $form): RedirectResponse
    {
        $asked = $this->flows->askClaimLink($form, $form->address());

        return $this->onTo($asked === true ? SignInPagesAddresses::CLAIM_LINK_SENT : SignInPagesAddresses::LINK_NOT_WORKING);
    }

    /**
     * The page that says a link has been sent, if it could be.
     */
    public function linkSent(): Response
    {
        return $this->page('signIn.claimLinkSent');
    }

    /**
     * The page a claim ends on: the sign-in is set, and it links to the portal where its address is set.
     */
    public function claimed(): Response
    {
        $portal = $this->settings->text(SystemSettings::FRONTEND_ADDRESS);

        return $this->page('signIn.claimed', ['portal' => $portal === '' ? null : $portal]);
    }
}
