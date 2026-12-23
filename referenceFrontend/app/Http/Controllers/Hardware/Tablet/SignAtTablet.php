<?php

declare(strict_types=1);

namespace App\Http\Controllers\Hardware\Tablet;

use App\Http\Controllers\Public\Signing\SignSignatureRequest;
use App\Support\Hardware\TabletSigning;
use App\Support\Hardware\TabletState;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /hardware/sign/{signatureRequestId}/signature`: Sign on a document at a check-in tablet, the
 * frontend's one Sign with the code the tablet keeps, which the press keeps alive (HW-11, AGR-6, AGR-8).
 *
 * A part still to sign comes back to the page; the last goes back to the session's screen, which says the
 * person is checked in.
 */
final readonly class SignAtTablet
{
    /**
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
