<?php

declare(strict_types=1);

namespace Tests\Unit\Contract\Samples;

use App\Contracts\PersonRecordResource;
use App\Enums\Catalogue\Permission;
use App\Support\Contract\AlwaysPresent;
use App\Support\Contract\ShownWith;
use App\Support\PublicId;

/**
 * A person's review of a sketch that says one field is both always there and shown with a permission,
 * which no field can be.
 */
final readonly class SketchReviewAlways implements PersonRecordResource
{
    /**
     * @param  PublicId  $id  The reviewer's id.
     * @param  ?string  $review  The review.
     */
    public function __construct(
        #[AlwaysPresent] public PublicId $id,
        #[AlwaysPresent] #[ShownWith(Permission::MoneyDisputeView)] public ?string $review,
    ) {}

    /**
     * The reviewer.
     */
    #[\Override]
    public function personId(): PublicId
    {
        return $this->id;
    }
}
