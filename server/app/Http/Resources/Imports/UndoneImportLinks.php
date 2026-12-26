<?php

declare(strict_types=1);

namespace App\Http\Resources\Imports;

use App\Contracts\PersonRecordResource;
use App\Enums\Catalogue\VisibilityClass;
use App\Models\Imports\ImportLink;
use App\Models\Memberships\Membership;
use App\Support\Api\Visibility;
use App\Support\Contract\AlwaysPresent;
use App\Support\Contract\Example;
use App\Support\Imports\UndoneLinks;
use App\Support\PublicId;

/**
 * What undoing the links of a person's records ended, and what those records placed that stays as it is for
 * an admin to settle, as the API gives it (MIG-3).
 *
 * The fields are the person's account's, which only a caller who may see the account reads.
 */
#[Example(['personId' => 'Lt4wQ9zN', 'sourceReferences' => ['SRC-55102'], 'membershipIds' => [], 'householdId' => null, 'leftHouseholdId' => null])]
final readonly class UndoneImportLinks implements PersonRecordResource
{
    /**
     * @param  PublicId  $personId  The person whose links were undone.
     * @param  list<string>  $sourceReferences  The source's own ids for the person's records whose links were undone. Each waits to be linked again by hand.
     * @param  list<PublicId>  $membershipIds  The memberships those records placed that no record of the source leads to now. The source writes them no more, and nothing of them changed: each still reads as its spans say until an admin settles it.
     * @param  ?PublicId  $householdId  The household the source brought that the person still pays for, and so still has a place in: they stay until a run gives it another payer, and that run takes them out. Null for none.
     * @param  ?PublicId  $leftHouseholdId  The household the source brought that the undoing took the person out of, their place in it closed today, so from tomorrow they stand through its membership no more. Null for none.
     */
    public function __construct(
        #[AlwaysPresent] public PublicId $personId,
        #[Visibility(VisibilityClass::Account)] public array $sourceReferences,
        #[Visibility(VisibilityClass::Account)] public array $membershipIds,
        #[Visibility(VisibilityClass::Account)] public ?PublicId $householdId,
        #[Visibility(VisibilityClass::Account)] public ?PublicId $leftHouseholdId,
    ) {}

    /**
     * The answer for an undoing.
     */
    public static function of(PublicId $personId, UndoneLinks $undone): self
    {
        return new self(
            $personId,
            array_map(static fn (ImportLink $link): string => $link->source_reference, $undone->people),
            array_map(static fn (Membership $membership): PublicId => $membership->publicId(), $undone->leftOver),
            $undone->household?->publicId(),
            $undone->left?->publicId(),
        );
    }

    /**
     * The person whose fields these are.
     */
    #[\Override]
    public function personId(): PublicId
    {
        return $this->personId;
    }
}
