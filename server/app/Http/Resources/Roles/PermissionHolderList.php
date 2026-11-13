<?php

declare(strict_types=1);

namespace App\Http\Resources\Roles;

/**
 * One page of the people who hold a permission (docs/design.md PRM-8, API-5).
 */
final readonly class PermissionHolderList
{
    /**
     * @param  list<PermissionHolder>  $items  The people, in the order they were first recorded.
     * @param  ?string  $nextCursor  The cursor of the next page; null on the last page.
     */
    public function __construct(
        public array $items,
        public ?string $nextCursor,
    ) {}
}
