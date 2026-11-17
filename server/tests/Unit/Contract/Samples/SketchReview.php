<?php

declare(strict_types=1);

namespace Tests\Unit\Contract\Samples;

use App\Enums\Catalogue\Permission;
use App\Support\Contract\ShownWith;

/**
 * A sketch with a review that only a caller who holds a permission is shown.
 */
final readonly class SketchReview
{
    /**
     * @param  string  $title  Its title, which every caller is given.
     * @param  ?string  $review  Its review, given only with the permission; null for none.
     */
    public function __construct(
        public string $title,
        #[ShownWith(Permission::MoneyDisputeView)] public ?string $review,
    ) {}
}
