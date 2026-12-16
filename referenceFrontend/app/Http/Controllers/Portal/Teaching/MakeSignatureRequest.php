<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Teaching;

use App\Services\Portal\TeachingSignatureRequests;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /portal/teaching/{sessionId}/registrations/{registrationId}/check-ins/{checkInId}/signature-requests`:
 * Show code to sign and New code on a class's card, and Send of Email the link on a person's sheet
 * (docs/design.md AGR-6, POR-12): makes a signature request for the person waiting to sign, and goes
 * back to the card, or to the sheet with a refusal of the email
 * ({@see TeachingSignatureRequests::make()}).
 */
final readonly class MakeSignatureRequest
{
    /**
     * @param  TeachingSignatureRequests  $signing  The roster's signature requests.
     * @param  UrlGenerator  $urls  The card's and the sheet's addresses.
     */
    public function __construct(
        private TeachingSignatureRequests $signing,
        private UrlGenerator $urls,
    ) {}

    /**
     * The press.
     *
     * @param  Request  $request  The form, with its idempotency key.
     * @param  string  $sessionId  The class.
     * @param  string  $registrationId  The registration.
     * @param  string  $checkInId  The check-in that waits to sign.
     */
    public function __invoke(Request $request, string $sessionId, string $registrationId, string $checkInId): RedirectResponse
    {
        $at = ['sessionId' => $sessionId];

        return $this->signing->make($request, $sessionId, $registrationId, $checkInId, $this->urls->route('portal.teaching.session', $at),
            $this->urls->route('portal.teaching.person', [...$at, 'registrationId' => $registrationId]));
    }
}
