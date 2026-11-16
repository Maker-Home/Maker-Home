<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\FrontendProof;

use App\Http\Requests\FrontendProof\OpenFreshProofLinkRequest;
use App\Http\Resources\FrontendProof\OpenedFreshProofLink;
use App\Services\SignInPages\FreshProofWords;
use App\Services\SignInPages\ProofGiving;
use App\Support\Refusal;

/**
 * Open a fresh proof's emailed link, as the frontend's landing page passes its secret on (docs/design.md
 * SEC-59, SEC-20, R91): it is kept in the browser's session for the press, and the answer says what is
 * about to be done. Opening gives nothing.
 *
 * A link that is used, has run out, was never given or is for another type is `linkNotWorking`; one whose
 * proof waits on a sign-in session this browser is not signed in to is `signInNeeded`, so the page says
 * to open it where the person is signed in. Every rule of it is {@see ProofGiving}'s.
 */
final readonly class OpenFreshProofLink
{
    /**
     * @param  ProofGiving  $giving  Opens the link.
     * @param  FreshProofWords  $words  What the proof is for.
     */
    public function __construct(
        private ProofGiving $giving,
        private FreshProofWords $words,
    ) {}

    /**
     * Open it.
     *
     * @param  OpenFreshProofLinkRequest  $request  The link's secret.
     * @return OpenedFreshProofLink|Refusal A refusal with code `linkNotWorking` or `signInNeeded`.
     */
    public function __invoke(OpenFreshProofLinkRequest $request): OpenedFreshProofLink|Refusal
    {
        $opened = $this->giving->openLink($request, $request->secret())->answer;
        if ($opened instanceof Refusal) {
            return $opened;
        }

        return new OpenedFreshProofLink($opened->publicId(), $this->words->action($opened), $this->words->records($opened));
    }
}
