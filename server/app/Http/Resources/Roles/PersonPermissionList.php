<?php

declare(strict_types=1);

namespace App\Http\Resources\Roles;

/**
 * One page of what one person may do (docs/design.md PRM-8, PRM-11, API-5).
 */
final readonly class PersonPermissionList
{
    /**
     * @param  list<PersonPermission>  $items  The permissions, in the catalogue's order.
     * @param  ?string  $nextCursor  The cursor of the next page; null on the last page.
     */
    public function __construct(
        public array $items,
        public ?string $nextCursor,
    ) {}
}
