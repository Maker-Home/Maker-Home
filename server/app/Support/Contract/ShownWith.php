<?php

declare(strict_types=1);

namespace App\Support\Contract;

use App\Enums\Catalogue\Permission;
use App\Support\Api\AnswerWriter;

/**
 * A field that only a caller who holds a permission is given (docs/design.md R581, R585,
 * docs/codingStandards.md, Declaring an operation): `#[ShownWith(Permission::MembersHouseholdManage)]
 * public ?array $people`. Where it names several, a caller who holds any one of them is given it. Where
 * the resource names a record ({@see ShownForRecord}), the permission is asked of that record; where it
 * names none, the caller must hold the permission for every record. The answer writer
 * ({@see AnswerWriter}) leaves the field out for any other caller, never written null for them, and
 * writes it as any other field for one who holds it, null where it has no value. The contract carries
 * the permission as `x-shownWith`, a list of them where it names several, and never lists the field as
 * required. A field that is always
 * there ({@see AlwaysPresent}) is never shown with a permission. On a person's record it is beside the
 * field's visibility class, and both must let the caller see it.
 */
#[\Attribute(\Attribute::TARGET_PROPERTY)]
final readonly class ShownWith
{
    /** @var list<Permission> The permissions that show the field, any one of them enough. */
    public array $permissions;

    /**
     * @param  Permission  $permission  The permission that shows the field.
     * @param  Permission  ...$orPermissions  Others, any one of which shows it too.
     */
    public function __construct(Permission $permission, Permission ...$orPermissions)
    {
        $this->permissions = [$permission, ...array_values($orPermissions)];
    }
}
