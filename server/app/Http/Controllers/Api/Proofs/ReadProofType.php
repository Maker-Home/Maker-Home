<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Proofs;

use App\Http\Resources\People\ProofType;
use App\Models\People\ProofType as ProofTypeRecord;

/**
 * Read a type of proof for a lower price (docs/design.md MEM-23), retired or not.
 */
final readonly class ReadProofType
{
    /**
     * Read it.
     *
     * @param  ProofTypeRecord  $proofTypeId  The type the path names.
     */
    public function __invoke(ProofTypeRecord $proofTypeId): ProofType
    {
        return ProofType::of($proofTypeId);
    }
}
