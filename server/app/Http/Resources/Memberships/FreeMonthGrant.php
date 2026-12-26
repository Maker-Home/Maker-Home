<?php

declare(strict_types=1);

namespace App\Http\Resources\Memberships;

use App\Contracts\PersonRecordResource;
use App\Enums\Catalogue\VisibilityClass;
use App\Http\Resources\Reference;
use App\Models\Memberships\FreeMonthGrant as Grant;
use App\Models\People\Person;
use App\Support\Api\Visibility;
use App\Support\Contract\AlwaysPresent;
use App\Support\Contract\Derived;
use App\Support\Contract\Example;
use App\Support\Contract\References;
use App\Support\PublicId;

/**
 * Free months given to a membership, as the API gives them (PAY-73): how many, why, in words
 * written for the member, how many of them renewals have used, when they were given and when they were taken
 * back. Each free month covers one renewal, and a free month is never money. Its payer and holder see it;
 * who gave it and who took it back are the admin class, and neither is given where the system gave it.
 */
#[Example(['id' => 'Bs5kD8tL', 'membershipId' => 'Jx4pS9mC', 'months' => 1, 'reason' => 'Thanks for running the open house.', 'monthsUsed' => 0, 'grantedAt' => '2030-01-15T14:05:00Z', 'takenBackAt' => null])]
final readonly class FreeMonthGrant implements PersonRecordResource
{
    /**
     * @param  PublicId  $id  The grant's id.
     * @param  PublicId  $membershipId  The membership it was given to.
     * @param  int  $months  How many free months it gives, 1 to 12.
     * @param  string  $reason  Why, written for the member, whose invoice shows it.
     * @param  int  $monthsUsed  How many of its months renewals have used, worked out now: the months a membership's renewals use are counted against its grants not taken back, the oldest first. Always 0 for one taken back.
     * @param  \DateTimeInterface  $grantedAt  When it was given.
     * @param  ?\DateTimeInterface  $takenBackAt  When an admin took it back, which they do only while none of its months is used; null while it stands. One taken back gives no month.
     * @param  ?Reference  $grantedBy  The admin who gave it; null where an integration key or the system did, and left out where the caller may not see the admin's name.
     * @param  ?Reference  $grantedByIntegrationKey  The integration key that gave it, where a key did; null otherwise.
     * @param  ?Reference  $takenBackBy  The admin who took it back; null where a key did or it stands, and left out where the caller may not see the admin's name.
     * @param  ?Reference  $takenBackByIntegrationKey  The integration key that took it back, where a key did; null otherwise.
     * @param  PublicId  $memberId  The person the membership belongs to now; not a field of the answer.
     */
    public function __construct(
        #[Visibility(VisibilityClass::Account)] #[AlwaysPresent] public PublicId $id,
        #[Visibility(VisibilityClass::Account)] #[AlwaysPresent] public PublicId $membershipId,
        #[Visibility(VisibilityClass::Account)] #[AlwaysPresent] public int $months,
        #[Visibility(VisibilityClass::Account)] #[AlwaysPresent] public string $reason,
        #[Visibility(VisibilityClass::Account)] #[AlwaysPresent] #[Derived] public int $monthsUsed,
        #[Visibility(VisibilityClass::Account)] #[AlwaysPresent] public \DateTimeInterface $grantedAt,
        #[Visibility(VisibilityClass::Account)] #[AlwaysPresent] public ?\DateTimeInterface $takenBackAt,
        #[Visibility(VisibilityClass::Admin)] #[References('person')] public ?Reference $grantedBy,
        #[Visibility(VisibilityClass::Admin)] #[References('integrationKey')] public ?Reference $grantedByIntegrationKey,
        #[Visibility(VisibilityClass::Admin)] #[References('person')] public ?Reference $takenBackBy,
        #[Visibility(VisibilityClass::Admin)] #[References('integrationKey')] public ?Reference $takenBackByIntegrationKey,
        private PublicId $memberId,
    ) {}

    /**
     * The answer for a grant.
     *
     * @param  Grant  $grant  The grant.
     * @param  PublicId  $membershipId  Its membership's id.
     * @param  int  $monthsUsed  How many of its months are used.
     * @param  array<int, Person>  $people  The people who gave and took back grants, by their row keys.
     * @param  array<int, Reference>  $keys  The integration keys that did, by their row keys.
     * @param  PublicId  $memberId  The person the membership belongs to now.
     */
    public static function of(Grant $grant, PublicId $membershipId, int $monthsUsed, array $people, array $keys, PublicId $memberId): self
    {
        $person = static fn (?int $key): ?Reference => $key === null || ! isset($people[$key]) ? null : Reference::of($people[$key]);

        return new self(
            $grant->publicId(),
            $membershipId,
            $grant->months,
            $grant->reason,
            $monthsUsed,
            $grant->created_at,
            $grant->taken_back_at,
            $person($grant->granted_by_person_id),
            $grant->granted_by_integration_key_id === null ? null : ($keys[$grant->granted_by_integration_key_id] ?? null),
            $person($grant->taken_back_by_person_id),
            $grant->taken_back_by_integration_key_id === null ? null : ($keys[$grant->taken_back_by_integration_key_id] ?? null),
            $memberId,
        );
    }

    /**
     * The person the membership belongs to.
     */
    #[\Override]
    public function personId(): PublicId
    {
        return $this->memberId;
    }
}
