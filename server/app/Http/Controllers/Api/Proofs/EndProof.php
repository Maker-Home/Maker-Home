<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Proofs;

use App\Http\Requests\People\EndProofRequest;
use App\Http\Resources\People\Proof;
use App\Models\People\Person;
use App\Models\People\Proof as ProofRecord;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Services\People\PersonProofsInclude;
use App\Services\People\Proofs;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * End a proof for a lower price early, with a reason (docs/design.md MEM-23): the person no longer holds
 * what they showed. From today its holder's lower price no longer applies, and a purchase kept at it is
 * priced again before it is paid. An integration key given the permission ends one, which names the key.
 */
final readonly class EndProof
{
    /**
     * @param  Proofs  $proofs  Ends it.
     * @param  PersonProofsInclude  $answers  Gives the proof as the list does.
     * @param  ActedByCaller  $actors  Who ends it: the person signed in, or an integration key.
     */
    public function __construct(
        private Proofs $proofs,
        private PersonProofsInclude $answers,
        private ActedByCaller $actors,
    ) {}

    /**
     * End it.
     *
     * @param  EndProofRequest  $request  Why.
     * @param  Person  $personId  The person the path named.
     * @param  ProofRecord  $proofId  The proof the path named, of that person.
     * @return Proof|Refusal A refusal with code `alreadyEnded` for a proof ended already or run out.
     */
    public function __invoke(EndProofRequest $request, Person $personId, ProofRecord $proofId): Proof|Refusal
    {
        $endedBy = $this->actors->signedIn(Caller::of($request));
        if ($endedBy === null) {
            return StandardRefusals::noCredential();
        }
        $ended = $this->proofs->end($proofId, $request->reason(), $endedBy);
        if ($ended instanceof Refusal) {
            return $ended;
        }

        return $this->answers->answers($personId, [$ended])[0];
    }
}
