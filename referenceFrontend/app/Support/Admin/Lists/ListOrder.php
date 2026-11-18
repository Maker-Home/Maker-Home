<?php

declare(strict_types=1);

namespace App\Support\Admin\Lists;

use App\ApiClient\PermissionKey;

/**
 * One order of an admin list, as the list declares it (docs/design.md ADM-1): a value of the operation's
 * `sort`, what the Sort menu says for it, and the permissions that show the field it orders by, as the
 * contract names them (`x-shownWith`), any one of which is enough.
 */
final readonly class ListOrder
{
    /** @var list<PermissionKey> The permissions that show its field; none where the list's own does. */
    public array $shownWith;

    /**
     * @param  string  $value  The value of `sort`, as the operation takes it.
     * @param  string  $label  What the Sort menu says.
     * @param  PermissionKey  ...$shownWith  The permissions that show its field.
     */
    public function __construct(
        public string $value,
        public string $label,
        PermissionKey ...$shownWith,
    ) {
        $this->shownWith = array_values($shownWith);
    }
}
