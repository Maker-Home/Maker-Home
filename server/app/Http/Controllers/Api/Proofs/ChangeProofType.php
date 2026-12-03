<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Proofs;

use App\Http\Requests\People\ChangeProofTypeRequest;
use App\Http\Resources\People\ProofType;
use App\Models\People\ProofType as ProofTypeRecord;
use App\Services\People\ProofTypes;
use App\Support\Refusal;

/**
 * Rename a type of proof for a lower price (docs/design.md MEM-23). A retired type is renamed too, since
 * the proofs and discounts that name it go on showing its name. A name that is the one it has changes nothing.
 */
final readonly class ChangeProofType
{
    /**
     * @param  ProofTypes  $types  The types.
     */
    public function __construct(private ProofTypes $types) {}

    /**
     * Rename it.
     *
     * @param  ChangeProofTypeRequest  $request  Its new name.
     * @param  ProofTypeRecord  $proofTypeId  The type the path names, retired or not.
     * @return ProofType|Refusal A refusal with code `nameTaken` for a name another type has, in any case.
     */
    public function __invoke(ChangeProofTypeRequest $request, ProofTypeRecord $proofTypeId): ProofType|Refusal
    {
        $type = $this->types->rename($proofTypeId, $request->name());

        return $type instanceof Refusal ? $type : ProofType::of($type);
    }
}
