<?php

declare(strict_types=1);

namespace App\Support\Admin\Lists;

use App\ApiClient\PermissionKey;

/**
 * One order of an admin list, as the list declares it (docs/design.md ADM-1): a value of the operation's
 * `sort`, what the Sort menu says for it, and what shows the field it orders by, as the contract names it
 * (`x-shownWith`), any one of which is enough: an operation's id that asks the permission, or the permission.
 */
final readonly class ListOrder
{
    /** @var list<PermissionKey|string> What shows its field, each an operation's id or a permission; none where the list's own does. */
    public array $shownWith;

    /**
     * @param  string  $value  The value of `sort`, as the operation takes it.
     * @param  string  $label  What the Sort menu says.
     * @param  PermissionKey|string  ...$shownWith  What shows its field: an operation's id, or a permission.
     */
    public function __construct(
        public string $value,
        public string $label,
        PermissionKey|string ...$shownWith,
    ) {
        $this->shownWith = array_values($shownWith);
    }
}
