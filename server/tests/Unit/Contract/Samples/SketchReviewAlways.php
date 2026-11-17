<?php

declare(strict_types=1);

namespace Tests\Unit\Contract\Samples;

use App\Contracts\PersonRecordAnswer;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Support\Api\Visibility;
use App\Support\Contract\AlwaysPresent;
use App\Support\Contract\ShownWith;
use App\Support\PublicId;

/**
 * A person's review of a sketch that says one field is both always there and shown with a permission,
 * which no field can be.
 */
final readonly class SketchReviewAlways implements PersonRecordAnswer
{
    /**
     * @param  PublicId  $id  The reviewer's id.
     * @param  ?string  $review  The review.
     */
    public function __construct(
        #[Visibility(VisibilityClass::Name)] #[AlwaysPresent] public PublicId $id,
        #[Visibility(VisibilityClass::Name)] #[AlwaysPresent] #[ShownWith(Permission::MoneyDisputeView)] public ?string $review,
    ) {}

    /**
     * The reviewer.
     */
    #[\Override]
    public function belongsTo(): PublicId
    {
        return $this->id;
    }
}
