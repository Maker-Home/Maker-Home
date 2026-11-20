<?php

declare(strict_types=1);

namespace App\Http\Controllers\Hardware\Tablet;

use App\Http\Controllers\Public\Signing\ShowSignatureRequest;
use App\Support\Hardware\TabletSigning;
use App\Support\Hardware\TabletState;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /hardware/sign/{signatureRequestId}`: the waiver to sign, at a check-in tablet (docs/design.md
 * HW-11, AGR-6, AGR-8): the frontend's one signing page ({@see ShowSignatureRequest}), its forms, a
 * person under 18's two parts and their words as they are, read with the code the tablet made for this
 * request alone, in the tablet's frame ({@see TabletSigningPlace}). Once the code is forgotten (after
 * {@see TabletSigning::WAIT_SECONDS} without a press), the page goes back to check-in.
 * A browser that is not set up as hardware goes to the set-up page.
 */
final readonly class ShowTabletSigning
{
    /**
     * @param  TabletState  $state  The tablet's key.
     * @param  ShowSignatureRequest  $page  The signing page.
     * @param  TabletSigningPlace  $place  The tablet as the place it is signed.
     */
    public function __construct(
        private TabletState $state,
        private ShowSignatureRequest $page,
        private TabletSigningPlace $place,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, for the key of a form refused.
     * @param  string  $signatureRequestId  The request, from the path.
     */
    public function __invoke(Request $request, string $signatureRequestId): Response|RedirectResponse
    {
        $api = $this->state->client();
        if ($api === null) {
            return $this->state->setUp();
        }

        return $this->page->draw($request, $signatureRequestId, $this->place->for($signatureRequestId, $api));
    }
}
