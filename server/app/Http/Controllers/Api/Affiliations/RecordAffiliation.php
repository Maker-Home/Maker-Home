<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Affiliations;

use App\Enums\Catalogue\RefusalCode;
use App\Http\Requests\People\RecordAffiliationRequest;
use App\Http\Resources\People\Affiliation;
use App\Http\Resources\Reference;
use App\Models\People\Person;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Services\IntegrationKeys\ResponsiblePerson;
use App\Services\People\Affiliations;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * Record an affiliation for a lower price (docs/design.md MEM-23, PRM-10): an admin's page of a person calls it
 * once the organization has confirmed the person holds an affiliation of a type, such as student, with the day it expires. Nothing of
 * the document is kept. Nobody records their own: another person looks at the document, so nobody gives
 * themselves a lower price. An integration key given the permission records one, which names the key as
 * who recorded it (API-22), and a key never records its maker's. A repeat sent with the same idempotency
 * key answers the affiliation it first recorded, and records no other.
 */
final readonly class RecordAffiliation
{
    /**
     * @param  Affiliations  $affiliations  Records it.
     * @param  ActedByCaller  $actors  Who records: the person signed in, or an integration key.
     * @param  ResponsiblePerson  $responsible  Whether the record is a key's maker's.
     */
    public function __construct(
        private Affiliations $affiliations,
        private ActedByCaller $actors,
        private ResponsiblePerson $responsible,
    ) {}

    /**
     * Record it.
     *
     * @param  RecordAffiliationRequest  $request  The type and the day it expires.
     * @param  Person  $personId  The person the path named, who holds it.
     * @return Affiliation|Refusal A refusal with code `ownRecord` for the caller's own, or a key's maker's;
     *                             `unknownReference` for a type retired; `invalidArgument` for a day before today.
     */
    public function __invoke(RecordAffiliationRequest $request, Person $personId): Affiliation|Refusal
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
        $type = $request->affiliationType();
        if ($type === null || $type->retired_at !== null) {
            return new Refusal(RefusalCode::UnknownReference, 'Choose an affiliation type from the list.', 'The affiliation type is unknown or retired.', ['affiliationTypeId' => 'Choose an affiliation type from the list.']);
        }
        if ($request->expiresOn() < $this->affiliations->today()) {
            return StandardRefusals::invalidArgument(['expiresOn' => 'An affiliation expires today or later.'], 'The day it expires is before today.');
        }
        $affiliation = $this->affiliations->record($personId, $type, $request->expiresOn(), $recordedBy);

        return Affiliation::of($affiliation, $personId, $type, $this->affiliations->today(), $recordedBy->person, Reference::ofAny($recordedBy->key));
    }

    /**
     * The refusal of an affiliation of the caller's own record, or of the record of the maker of the key that calls.
     */
    private static function own(): Refusal
    {
        return new Refusal(RefusalCode::OwnRecord, 'You can\'t record your own affiliation. Another person records it.', 'The path names the caller\'s own record, or the record of the person who made the integration key that calls, and nobody records their own affiliation (MEM-23).');
    }
}
