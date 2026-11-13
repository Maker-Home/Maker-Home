<?php

declare(strict_types=1);

namespace App\Http\Resources\People;

use App\Contracts\PersonRecordAnswer;
use App\Enums\Catalogue\VisibilityClass;
use App\Http\Resources\Roles\PersonSummary;
use App\Models\People\Person as PersonRecord;
use App\Support\Api\Visibility;
use App\Support\Contract\AlwaysPresent;
use App\Support\PublicId;

/**
 * A household, as the API gives it (docs/design.md MEM-2, D142): persons whose memberships are paid
 * together by one payer. It is the account of each of its people, so its fields are of the class
 * `account`, judged for the person of the household through whom the caller reached it.
 */
final readonly class Household implements PersonRecordAnswer
{
    /**
     * @param  PublicId  $id  The household's id.
     * @param  PersonSummary  $payer  Who pays.
     * @param  list<PersonSummary>  $people  Everyone in the household, the payer included.
     * @param  PublicId  $seenThrough  The person of the household whose account the caller sees it as.
     */
    public function __construct(
        #[Visibility(VisibilityClass::Account)] #[AlwaysPresent] public PublicId $id,
        #[Visibility(VisibilityClass::Account)] #[AlwaysPresent] public PersonSummary $payer,
        #[Visibility(VisibilityClass::Account)] #[AlwaysPresent] public array $people,
        private PublicId $seenThrough,
    ) {}

    /**
     * The answer for a household.
     *
     * @param  PublicId  $id  The household's id.
     * @param  PersonRecord  $payer  Who pays.
     * @param  list<PersonRecord>  $people  Its people the caller may name.
     * @param  PersonRecord  $seenThrough  The person through whom the caller reached it.
     */
    public static function of(PublicId $id, PersonRecord $payer, array $people, PersonRecord $seenThrough): self
    {
        return new self($id, PersonSummary::of($payer), array_map(PersonSummary::of(...), $people), $seenThrough->publicId());
    }

    /**
     * The person through whom the caller reached it.
     */
    #[\Override]
    public function belongsTo(): PublicId
    {
        return $this->seenThrough;
    }
}
