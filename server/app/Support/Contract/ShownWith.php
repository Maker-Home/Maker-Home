<?php

declare(strict_types=1);

namespace App\Support\Contract;

use App\Enums\Catalogue\Permission;
use App\Support\Api\ResponseWriter;

/**
 * A field that only a caller who holds a permission is given (docs/design.md R581, R585,
 * docs/codingStandards.md, Declaring an operation): `#[ShownWith(Permission::MembersMembershipPersonCreate, Permission::MembersMembershipPersonMineCreate)]
 * public ?array $people`. Where it names several, a caller who holds any one of them is given it. Where
 * the resource names a record ({@see ShownForRecord}), the permission is asked of that record; where it
 * names none, the caller must hold the permission for every record. The answer writer
 * ({@see ResponseWriter}) leaves the field out for any other caller, never written null for them, and
 * writes it as any other field for one who holds it, null where it has no value. The contract carries
 * the permission as `x-shownWith`, always a list of those it names, and never lists the field as
 * required. A field that is always
 * there ({@see AlwaysPresent}) is never shown with a permission. On a person's record it is beside the
 * field's visibility class, and both must let the caller see it.
 *
 * Where the resource names no record, asking whether the caller holds the permission for every record
 * stamps the role that gives it as used (docs/design.md PRM-8), as any question of the permission function
 * does. A field declared `countsAsUse: false` is decided by the question that stamps nothing: it is one of
 * the facts an answer carries on a record the caller would have been given anyway, whose use is stamped,
 * where there is one, by the part that gives what only the permission lets in.
 */
#[\Attribute(\Attribute::TARGET_PROPERTY)]
final readonly class ShownWith
{
    /** @var list<Permission> The permissions that show the field, any one of them enough. */
    public array $permissions;

    /**
     * @param  Permission  $permission  The permission that shows the field.
     * @param  ?Permission  $orPermission  Another that shows it too; null for none.
     * @param  ?Permission  $orAnother  A third that shows it too; null for none.
     * @param  bool  $countsAsUse  Whether deciding the field for every record stamps the role that gives the permission as used; false for a fact whose use is stamped elsewhere.
     */
    public function __construct(Permission $permission, ?Permission $orPermission = null, ?Permission $orAnother = null, public bool $countsAsUse = true)
    {
        $this->permissions = array_values(array_filter([$permission, $orPermission, $orAnother], static fn (?Permission $one): bool => $one !== null));
    }
}
