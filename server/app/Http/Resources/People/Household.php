<?php

declare(strict_types=1);

namespace App\Http\Resources\People;

use App\Contracts\PersonRecordResource;
use App\Enums\Catalogue\VisibilityClass;
use App\Http\Requests\Memberships\PlanFields;
use App\Http\Resources\Reference;
use App\Models\Memberships\Plan as PlanRecord;
use App\Models\People\Person as PersonRecord;
use App\Support\Api\Visibility;
use App\Support\Contract\AlwaysPresent;
use App\Support\Contract\AtMost;
use App\Support\Contract\Derived;
use App\Support\Contract\Example;
use App\Support\Contract\References;
use App\Support\PublicId;

/**
 * A household, as the API gives it (MEM-2): persons whose memberships are
 * paid together by one payer, and the plan the account is on. It is the account of each of its people,
 * so its fields are of the class `account`, judged for the person of the household through whom the
 * caller reached it, so a person under 18 on it reads who is on it, who pays and which plan it is.
 */
#[Example(['id' => 'Bs5kD8tL'])]
final readonly class Household implements PersonRecordResource
{
    /**
     * @param  PublicId  $id  The household's id.
     * @param  Reference  $payer  Who pays.
     * @param  list<Reference>  $people  Everyone in the household, the payer included.
     * @param  ?Reference  $plan  The plan the household's account is on now. Null where no membership covers it now.
     * @param  PublicId  $seenThrough  The person of the household whose account the caller sees it as.
     */
    public function __construct(
        #[Visibility(VisibilityClass::Account)] #[AlwaysPresent] public PublicId $id,
        #[Visibility(VisibilityClass::Account)] #[AlwaysPresent] #[References('person')] public Reference $payer,
        #[Visibility(VisibilityClass::Account)] #[AlwaysPresent] #[References('person')] #[AtMost(PlanFields::MOST_PEOPLE_COVERED)] public array $people,
        #[Visibility(VisibilityClass::Account)] #[AlwaysPresent] #[Derived] #[References('plan')] public ?Reference $plan,
        private PublicId $seenThrough,
    ) {}

    /**
     * The answer for a household.
     *
     * @param  PublicId  $id  The household's id.
     * @param  PersonRecord  $payer  Who pays.
     * @param  list<PersonRecord>  $people  Its people whose mention the caller is given.
     * @param  ?PlanRecord  $plan  The plan its account is on now, or null.
     * @param  PersonRecord  $seenThrough  The person through whom the caller reached it.
     */
    public static function of(PublicId $id, PersonRecord $payer, array $people, ?PlanRecord $plan, PersonRecord $seenThrough): self
    {
        return new self($id, Reference::of($payer), array_map(Reference::of(...), $people), $plan === null ? null : Reference::of($plan), $seenThrough->publicId());
    }

    /**
     * The person through whom the caller reached it.
     */
    #[\Override]
    public function personId(): PublicId
    {
        return $this->seenThrough;
    }
}
