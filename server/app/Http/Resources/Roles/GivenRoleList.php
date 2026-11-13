<?php

declare(strict_types=1);

namespace App\Http\Resources\Roles;

/**
 * One page of holdings of roles (docs/design.md PRM-4, PRM-8, API-5).
 */
final readonly class GivenRoleList
{
    /**
     * @param  list<GivenRole>  $items  The holdings, oldest first.
     * @param  ?string  $nextCursor  The cursor of the next page; null on the last page.
     */
    public function __construct(
        public array $items,
        public ?string $nextCursor,
    ) {}
}
