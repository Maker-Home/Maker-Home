<?php

declare(strict_types=1);

namespace App\Http\Resources\IdentityChecks;

use App\Contracts\PersonRecordResource;
use App\Enums\IdentityChecks\IdentityDocumentType;
use App\Http\Resources\Reference;
use App\Models\IdentityChecks\IdentityCheck as IdentityCheckRecord;
use App\Models\People\Person;
use App\Support\Contract\AlwaysPresent;
use App\Support\Contract\Example;
use App\Support\Contract\References;
use App\Support\PublicId;

/**
 * An identity check, as the API gives it (MEM-18): the type of document looked at, who
 * looked at it and when, and nothing the document says. It belongs to the person whose document it was, and is given whole to a caller who may
 * see that person's name, or not at all. Who checked it is named where the caller may see that person's
 * name too, and is left out otherwise.
 */
#[Example(['id' => 'Bs5kD8tL', 'personId' => 'Lt4wQ9zN', 'documentType' => 'drivingLicense', 'checkedAt' => '2030-05-04T18:30:00Z'])]
final readonly class IdentityCheck implements PersonRecordResource
{
    /**
     * @param  PublicId  $id  The check's id.
     * @param  PublicId  $personId  Whose document it was.
     * @param  IdentityDocumentType  $documentType  The type of document.
     * @param  ?Reference  $checkedBy  Who looked at it; null where an integration key recorded it. Left out to a caller not signed in.
     * @param  \DateTimeInterface  $checkedAt  When.
     * @param  ?Reference  $checkedByIntegrationKey  The integration key that recorded it, where a key did; null where an admin did.
     */
    public function __construct(
        #[AlwaysPresent] public PublicId $id,
        #[AlwaysPresent] public PublicId $personId,
        #[AlwaysPresent] public IdentityDocumentType $documentType,
        #[References('person')] public ?Reference $checkedBy,
        #[AlwaysPresent] public \DateTimeInterface $checkedAt,
        #[References('integrationKey')] public ?Reference $checkedByIntegrationKey = null,
    ) {}

    /**
     * The answer for a check as stored.
     *
     * @param  IdentityCheckRecord  $check  The check.
     * @param  Person  $person  Whose document it was.
     * @param  ?Person  $checkedBy  Who looked at it; null where an integration key recorded it.
     * @param  ?Reference  $checkedByKey  The integration key that recorded it; null where an admin did.
     */
    public static function of(IdentityCheckRecord $check, Person $person, ?Person $checkedBy, ?Reference $checkedByKey = null): self
    {
        return new self($check->publicId(), $person->publicId(), $check->document_type, $checkedBy === null ? null : Reference::of($checkedBy), $check->checked_at, $checkedByKey);
    }

    /**
     * The person whose document it was.
     */
    #[\Override]
    public function personId(): PublicId
    {
        return $this->personId;
    }
}
