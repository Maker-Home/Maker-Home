<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Onboarding;

use App\Services\Portal\OnboardingSignatureRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /portal/onboarding/{personId}/signature-requests`: Show code to sign and New code on step 1 of a
 * person's onboarding, and Send of Email the link (docs/design.md MEM-22, AGR-6,
 * createPersonSignatureRequest): makes a signature request for the agreement the form names, and goes back
 * to the person's page, or to the modal with a refusal of the email
 * ({@see OnboardingSignatureRequests::make()}).
 */
final readonly class MakeSignatureRequest
{
    /**
     * @param  OnboardingSignatureRequests  $signing  Onboarding's signature requests.
     */
    public function __construct(private OnboardingSignatureRequests $signing) {}

    /**
     * The press.
     *
     * @param  Request  $request  The form, with the agreement and its idempotency key.
     * @param  string  $personId  The person's id, from the path.
     */
    public function __invoke(Request $request, string $personId): RedirectResponse
    {
        return $this->signing->make($request, $personId);
    }
}
