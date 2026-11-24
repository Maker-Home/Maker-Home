<?php

declare(strict_types=1);

namespace Tests\Unit\Contract\Samples\Filters;

use App\Enums\Catalogue\Permission;
use App\Support\Contract\ShownWith;

/**
 * One row of a list of sketches that its filters read: a field every caller sees, one shown with a
 * permission, one shown with either of two, and one shown with the list's own permission.
 */
final readonly class FilteredSketch
{
    /**
     * @param  string  $title  Its title.
     * @param  ?int  $price  What it sells for.
     * @param  ?string  $notes  What its drawer noted.
     * @param  ?string  $listNote  What the people who list sketches noted.
     */
    public function __construct(
        public string $title,
        #[ShownWith(Permission::MoneyAccountView, Permission::MoneyAccountMineView)] public ?int $price,
        #[ShownWith(Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::SystemRoleView, Permission::SystemRoleMineView)] public ?string $notes,
        #[ShownWith(Permission::MembersPersonList)] public ?string $listNote,
    ) {}
}
