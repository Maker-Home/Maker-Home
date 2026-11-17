<?php

declare(strict_types=1);

namespace App\Support\Contract;

use App\Enums\Catalogue\Permission;

/**
 * A field that only a caller who holds a permission is given (docs/design.md R581,
 * docs/codingStandards.md, Declaring an operation): `#[ShownWith(Permission::MoneyDisputeView)]`. The
 * answer writer leaves it out for a caller who does not hold the permission for every record, and writes
 * it as any other field for one who does, null where it has no value. The contract carries the
 * permission as `x-shownWith` and never lists the field as required. A field that is always there
 * ({@see AlwaysPresent}) is never shown with a permission.
 */
#[\Attribute(\Attribute::TARGET_PROPERTY)]
final readonly class ShownWith
{
    /**
     * @param  Permission  $permission  The permission that shows the field.
     */
    public function __construct(public Permission $permission) {}
}
