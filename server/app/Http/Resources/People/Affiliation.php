<?php

declare(strict_types=1);

namespace App\Http\Resources\People;

use App\Contracts\PersonRecordResource;
use App\Enums\Catalogue\Permission;
use App\Enums\Contract\StringFormat;
use App\Http\Resources\Reference;
use App\Models\People\Affiliation as AffiliationRecord;
use App\Models\People\AffiliationType;
use App\Models\People\Person;
use App\Services\People\Affiliations;
use App\Support\Contract\AlwaysPresent;
use App\Support\Contract\Derived;
use App\Support\Contract\Example;
use App\Support\Contract\Format;
use App\Support\Contract\References;
use App\Support\Contract\ShownForRecord;
use App\Support\Contract\ShownWith;
use App\Support\PublicId;

/**
 * An affiliation for a lower price, as the API gives it (MEM-23, SEC-10): its type, the day it
 * expires, whether it holds today, when it was recorded and, once ended early, when. Nothing of the
 * document. It belongs to the person who holds it, and is given whole to a caller who may see that
 * person's name, or not at all. Who recorded it, who ended it and why are given only to a caller who
 * reads people's affiliations, so a person reading their own is not given them.
 */
#[Example(['id' => 'Bs5kD8tL', 'personId' => 'Lt4wQ9zN', 'expiresOn' => '2030-12-31', 'holds' => true, 'recordedAt' => '2030-01-15T14:05:00Z', 'endedAt' => null, 'endReason' => null])]
final readonly class Affiliation implements PersonRecordResource, ShownForRecord
{
    /**
     * @param  PublicId  $id  The affiliation's id.
     * @param  PublicId  $personId  Who holds it.
     * @param  Reference  $affiliationType  Its type, by id and name.
     * @param  string  $expiresOn  The last day it holds, in the organization's time zone.
     * @param  bool  $holds  Whether it holds today: not ended, and today is on or before the day it expires.
     * @param  \DateTimeInterface  $recordedAt  When it was recorded.
     * @param  ?\DateTimeInterface  $endedAt  When it was ended early; null while it is not.
     * @param  ?Reference  $recordedBy  Who recorded it; null where an integration key did.
     * @param  ?Reference  $recordedByIntegrationKey  The integration key that recorded it; null where an admin did.
     * @param  ?Reference  $endedBy  Who ended it; null where it is not ended, or a key ended it.
     * @param  ?Reference  $endedByIntegrationKey  The integration key that ended it; null where none did.
     * @param  ?string  $endReason  Why it was ended; null while it is not.
     * @param  ?Person  $record  The person the permission of the fields shown with one is asked of; null where the caller is to be given none of them.
     */
    public function __construct(
        #[AlwaysPresent] public PublicId $id,
        #[AlwaysPresent] public PublicId $personId,
        #[AlwaysPresent] #[References('affiliationType')] public Reference $affiliationType,
        #[AlwaysPresent] #[Format(StringFormat::Date)] public string $expiresOn,
        #[AlwaysPresent] #[Derived] public bool $holds,
        #[AlwaysPresent] public \DateTimeInterface $recordedAt,
        public ?\DateTimeInterface $endedAt,
        #[ShownWith(Permission::MembersAffiliationView)] #[References('person')] public ?Reference $recordedBy,
        #[ShownWith(Permission::MembersAffiliationView)] #[References('integrationKey')] public ?Reference $recordedByIntegrationKey,
        #[ShownWith(Permission::MembersAffiliationView)] #[References('person')] public ?Reference $endedBy,
        #[ShownWith(Permission::MembersAffiliationView)] #[References('integrationKey')] public ?Reference $endedByIntegrationKey,
        #[ShownWith(Permission::MembersAffiliationView)] public ?string $endReason,
        private ?Person $record = null,
    ) {}

    /**
     * The answer for an affiliation as stored.
     *
     * @param  AffiliationRecord  $affiliation  The affiliation.
     * @param  Person  $person  Who holds it.
     * @param  AffiliationType  $type  Its type.
     * @param  string  $today  Today, `Y-m-d`, which whether it holds is judged on.
     * @param  ?Person  $recordedBy  Who recorded it; null where an integration key did.
     * @param  ?Reference  $recordedByKey  The integration key that recorded it; null where an admin did.
     * @param  ?Person  $endedBy  Who ended it; null for none.
     * @param  ?Reference  $endedByKey  The integration key that ended it; null for none.
     */
    public static function of(AffiliationRecord $affiliation, Person $person, AffiliationType $type, string $today, ?Person $recordedBy, ?Reference $recordedByKey, ?Person $endedBy = null, ?Reference $endedByKey = null): self
    {
        return new self(
            $affiliation->publicId(),
            $person->publicId(),
            Reference::byId($type->publicId(), $type->name),
            substr($affiliation->expires_on, 0, 10),
            Affiliations::holds($affiliation, $today),
            $affiliation->recorded_at,
            $affiliation->ended_at,
            $recordedBy === null ? null : Reference::of($recordedBy),
            $recordedByKey,
            $endedBy === null ? null : Reference::of($endedBy),
            $endedByKey,
            $affiliation->end_reason,
            $person,
        );
    }

    /**
     * The person who holds it.
     */
    #[\Override]
    public function personId(): PublicId
    {
        return $this->personId;
    }

    /**
     * The person whose affiliations the caller must read to be given who recorded and ended it, and why.
     */
    #[\Override]
    public function shownFor(): ?Person
    {
        return $this->record;
    }
}
