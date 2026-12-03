<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Proofs;

use App\Http\Requests\People\CreateProofTypeRequest;
use App\Http\Resources\People\ProofType;
use App\Services\People\ProofTypes;
use App\Support\Refusal;

/**
 * Name a type of proof for a lower price (docs/design.md MEM-23, OPS-9), such as a student ID. No type is
 * made by default. The idempotency key is required, so a type sent twice is made once.
 */
final readonly class CreateProofType
{
    /**
     * @param  ProofTypes  $types  The types.
     */
    public function __construct(private ProofTypes $types) {}

    /**
     * Make it.
     *
     * @param  CreateProofTypeRequest  $request  Its name.
     * @return ProofType|Refusal A refusal with code `nameTaken` for a name another type has, in any case.
     */
    public function __invoke(CreateProofTypeRequest $request): ProofType|Refusal
    {
        $type = $this->types->create($request->name());

        return $type instanceof Refusal ? $type : ProofType::of($type);
    }
}
