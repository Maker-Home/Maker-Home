<?php

declare(strict_types=1);

namespace App\Http\Controllers\Hardware\Tablet;

use App\Http\Controllers\Public\Signing\SignSignatureRequest;
use App\Support\Hardware\TabletSigning;
use App\Support\Hardware\TabletState;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /hardware/sign/{signatureRequestId}/signature`: Sign, on a document at a check-in tablet
 * (docs/design.md HW-11, AGR-6, AGR-8): the frontend's one Sign ({@see SignSignatureRequest}), with the
 * code the tablet keeps, which the press keeps for {@see TabletSigning::WAIT_SECONDS} more. A part still
 * to sign comes back to the page; the last goes back to the class's screen, which says the person is
 * checked in.
 */
final readonly class SignAtTablet
{
    /**
     * @param  TabletState  $state  The tablet's key.
     * @param  TabletSigning  $signing  The code the tablet keeps.
     * @param  SignSignatureRequest  $sign  The signing page's Sign.
     * @param  TabletSigningPlace  $place  The tablet as the place it is signed.
     */
    public function __construct(
        private TabletState $state,
        private TabletSigning $signing,
        private SignSignatureRequest $sign,
        private TabletSigningPlace $place,
    ) {}

    /**
     * Sign.
     *
     * @param  Request  $request  The form.
     * @param  string  $signatureRequestId  The request, from the path.
     */
    public function __invoke(Request $request, string $signatureRequestId): RedirectResponse
    {
        $api = $this->state->client();
        if ($api === null) {
            return $this->state->setUp();
        }
        $this->signing->pressed($signatureRequestId);

        return $this->sign->sign($request, $signatureRequestId, $this->place->for($signatureRequestId, $api));
    }
}
