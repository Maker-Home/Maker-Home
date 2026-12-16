<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Onboarding;

use App\Services\Portal\OnboardingSignatureRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `DELETE /portal/onboarding/{personId}/signing-code`: Close of the code to sign on a person's onboarding
 * (docs/design.md MEM-22, AGR-6): forgets the code kept for the person's panel, and goes back to their page
 * ({@see OnboardingSignatureRequests::close()}). It calls nothing: the code runs out by itself.
 */
final readonly class CloseSigningCode
{
    /**
     * @param  OnboardingSignatureRequests  $signing  Onboarding's signature requests.
     */
    public function __construct(private OnboardingSignatureRequests $signing) {}

    /**
     * The press.
     *
     * @param  Request  $request  The request, whose address says where the person's page was opened from.
     * @param  string  $personId  The person's id, from the path.
     */
    public function __invoke(Request $request, string $personId): RedirectResponse
    {
        return $this->signing->close($request, $personId);
    }
}
