<?php

declare(strict_types=1);

namespace Tests\Unit\Contract\Samples\Filters;

use App\Enums\Catalogue\Permission;
use App\Support\Contract\ShownWith;

/**
 * One row of a list of sketches that its filters read: a field every caller sees, one shown with a
 * permission, one shown with either of two, one shown with the list's own permission, and the moments it
 * was drawn and seen and the day it was sold, which a range bounds.
 */
final readonly class FilteredSketch
{
    /**
     * @param  string  $title  Its title.
     * @param  ?int  $price  What it sells for.
     * @param  ?string  $notes  What its drawer noted.
     * @param  ?string  $listNote  What the people who list sketches noted.
     * @param  ?string  $drawnAt  When it was drawn.
     * @param  ?string  $at  When it was last seen.
     * @param  ?string  $soldOn  The day it was sold.
     */
    public function __construct(
        public string $title,
        #[ShownWith(Permission::MoneyAccountView)] public ?int $price,
        #[ShownWith(Permission::MembersPersonView, Permission::SystemRoleView)] public ?string $notes,
        #[ShownWith(Permission::MembersPersonListView)] public ?string $listNote,
        public ?string $drawnAt = null,
        public ?string $at = null,
        public ?string $soldOn = null,
    ) {}
}
