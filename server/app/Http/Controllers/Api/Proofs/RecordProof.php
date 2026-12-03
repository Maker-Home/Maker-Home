<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Proofs;

use App\Enums\Catalogue\RefusalCode;
use App\Http\Requests\People\RecordProofRequest;
use App\Http\Resources\People\Proof;
use App\Http\Resources\Reference;
use App\Models\People\Person;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Services\IntegrationKeys\ResponsiblePerson;
use App\Services\People\Proofs;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * Record a proof for a lower price (docs/design.md MEM-23, PRM-10): an admin's page of a person calls it
 * once the person has shown a proof of a type, such as a student ID, with the day it runs out. Nothing of
 * the document is kept. Nobody records their own: another person looks at the document, so nobody gives
 * themselves a lower price. An integration key given the permission records one, which names the key as
 * who recorded it (API-22), and a key never records its maker's. A repeat sent with the same idempotency
 * key answers the proof it first recorded, and records no other.
 */
final readonly class RecordProof
{
    /**
     * @param  Proofs  $proofs  Records it.
     * @param  ActedByCaller  $actors  Who records: the person signed in, or an integration key.
     * @param  ResponsiblePerson  $responsible  Whether the record is a key's maker's.
     */
    public function __construct(
        private Proofs $proofs,
        private ActedByCaller $actors,
        private ResponsiblePerson $responsible,
    ) {}

    /**
     * Record it.
     *
     * @param  RecordProofRequest  $request  The type and the day it runs out.
     * @param  Person  $personId  The person the path named, who showed it.
     * @return Proof|Refusal A refusal with code `ownRecord` for the caller's own, or a key's maker's;
     *                       `unknownReference` for a type retired; `malformed` for a day before today.
     */
    public function __invoke(RecordProofRequest $request, Person $personId): Proof|Refusal
    {
        $caller = Caller::of($request);
        if ($caller->personId?->equals($personId->publicId()) === true) {
            return self::own();
        }
        $recordedBy = $this->actors->signedIn($caller);
        if ($recordedBy === null) {
            return StandardRefusals::noCredential();
        }
        if ($recordedBy->isKey() && $this->responsible->is($recordedBy, $personId->id)) {
            return self::own();
        }
        $type = $request->proofType();
        if ($type === null || $type->retired_at !== null) {
            return new Refusal(RefusalCode::UnknownReference, 'Choose a proof type from the list.', 'The proof type is unknown or retired.', ['proofTypeId' => 'Choose a proof type from the list.']);
        }
        if ($request->runsOutOn() < $this->proofs->today()) {
            return StandardRefusals::malformed(['runsOutOn' => 'A proof runs out today or later.'], 'The day it runs out is before today.');
        }
        $proof = $this->proofs->record($personId, $type, $request->runsOutOn(), $recordedBy);

        return Proof::of($proof, $personId, $type, $this->proofs->today(), $recordedBy->person, Reference::ofAny($recordedBy->key));
    }

    /**
     * The refusal of a proof of the caller's own record, or of the record of the maker of the key that calls.
     */
    private static function own(): Refusal
    {
        return new Refusal(RefusalCode::OwnRecord, 'You can\'t record your own proof. Another person records it.', 'The path names the caller\'s own record, or the record of the person who made the integration key that calls, and nobody records their own proof (MEM-23).');
    }
}
