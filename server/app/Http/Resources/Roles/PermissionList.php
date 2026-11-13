<?php

declare(strict_types=1);

namespace App\Http\Resources\Roles;

/**
 * One page of the catalogue of permissions (docs/design.md PRM-1, PRM-8, API-5).
 */
final readonly class PermissionList
{
    /**
     * @param  list<Permission>  $items  The permissions, in the catalogue's order.
     * @param  ?string  $nextCursor  The cursor of the next page; null on the last page.
     */
    public function __construct(
        public array $items,
        public ?string $nextCursor,
    ) {}
}
