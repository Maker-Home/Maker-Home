<?php

declare(strict_types=1);

namespace App\Http\Resources\IdentityChecks;

use App\Contracts\PersonRecordAnswer;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\IdentityChecks\IdentityDocumentType;
use App\Http\Resources\Roles\PersonSummary;
use App\Models\IdentityChecks\IdentityCheck as IdentityCheckRecord;
use App\Models\People\Person;
use App\Support\Api\Visibility;
use App\Support\Contract\AlwaysPresent;
use App\Support\Contract\ShownWith;
use App\Support\PublicId;

/**
 * An identity check, as the API gives it (docs/design.md MEM-18): the type of document looked at, who
 * looked at it and when, and nothing the document says. It belongs to the person whose document it was, and is given whole to a caller who may
 * see that person's name, or not at all. Who checked it is named where the caller may see that person's
 * name too, and is left out otherwise.
 */
final readonly class IdentityCheck implements PersonRecordAnswer
{
    /**
     * @param  PublicId  $id  The check's id.
     * @param  PublicId  $personId  Whose document it was.
     * @param  IdentityDocumentType  $documentType  The type of document.
     * @param  ?PersonSummary  $checkedBy  Who looked at it; null where an integration key recorded it. Left out where the caller may not see their name.
     * @param  \DateTimeInterface  $checkedAt  When.
     * @param  ?PublicId  $checkedByIntegrationKeyId  The integration key that recorded it, where a key did; null where an admin did. Given only to a caller who may see integration keys.
     */
    public function __construct(
        #[Visibility(VisibilityClass::Name)] #[AlwaysPresent] public PublicId $id,
        #[Visibility(VisibilityClass::Name)] #[AlwaysPresent] public PublicId $personId,
        #[Visibility(VisibilityClass::Name)] #[AlwaysPresent] public IdentityDocumentType $documentType,
        #[Visibility(VisibilityClass::Name)] public ?PersonSummary $checkedBy,
        #[Visibility(VisibilityClass::Name)] #[AlwaysPresent] public \DateTimeInterface $checkedAt,
        #[Visibility(VisibilityClass::Name)] #[ShownWith(Permission::SystemIntegrationKeyView)] public ?PublicId $checkedByIntegrationKeyId = null,
    ) {}

    /**
     * The answer for a check as stored.
     *
     * @param  IdentityCheckRecord  $check  The check.
     * @param  Person  $person  Whose document it was.
     * @param  ?Person  $checkedBy  Who looked at it; null where an integration key recorded it.
     * @param  ?PublicId  $checkedByKey  The integration key that recorded it; null where an admin did.
     */
    public static function of(IdentityCheckRecord $check, Person $person, ?Person $checkedBy, ?PublicId $checkedByKey = null): self
    {
        return new self($check->publicId(), $person->publicId(), $check->document_type, $checkedBy === null ? null : PersonSummary::of($checkedBy), $check->checked_at, $checkedByKey);
    }

    /**
     * The person whose document it was.
     */
    #[\Override]
    public function belongsTo(): PublicId
    {
        return $this->personId;
    }
}
