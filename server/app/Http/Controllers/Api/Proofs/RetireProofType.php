<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Proofs;

use App\Http\Resources\People\ProofType;
use App\Models\People\ProofType as ProofTypeRecord;
use App\Services\People\ProofTypes;
use App\Support\Refusal;

/**
 * Retire a type of proof for a lower price (docs/design.md MEM-23): from now on it is offered to no
 * new proof or discount. It is kept, and the proofs and discounts that name it keep it, so a proof of it goes
 * on holding until it runs out or is ended, and a discount limited to it goes on applying to its holders.
 */
final readonly class RetireProofType
{
    /**
     * @param  ProofTypes  $types  The types.
     */
    public function __construct(private ProofTypes $types) {}

    /**
     * Retire it.
     *
     * @param  ProofTypeRecord  $proofTypeId  The type the path names.
     * @return ProofType|Refusal A refusal with code `alreadyRetired` for a type retired already.
     */
    public function __invoke(ProofTypeRecord $proofTypeId): ProofType|Refusal
    {
        $type = $this->types->retire($proofTypeId);

        return $type instanceof Refusal ? $type : ProofType::of($type);
    }
}
