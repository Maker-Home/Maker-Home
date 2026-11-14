<?php

declare(strict_types=1);

namespace App\Http\Resources\FrontendProof;

use App\Support\PublicId;

/**
 * A fresh proof given by pressing its emailed link (docs/design.md SEC-59): the proof, which now counts
 * for the action it was asked for.
 */
final readonly class GivenFreshProof
{
    /**
     * @param  PublicId  $freshProofId  The proof given.
     */
    public function __construct(
        public PublicId $freshProofId,
    ) {}
}
