<?php

declare(strict_types=1);

namespace App\Http\Resources\Roles;

/**
 * One page of the roles in use (docs/design.md PRM-3, API-5).
 */
final readonly class RoleList
{
    /**
     * @param  list<Role>  $items  The roles, oldest first.
     * @param  ?string  $nextCursor  The cursor of the next page; null on the last page.
     */
    public function __construct(
        public array $items,
        public ?string $nextCursor,
    ) {}
}
