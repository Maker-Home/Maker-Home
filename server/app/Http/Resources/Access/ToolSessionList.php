<?php

declare(strict_types=1);

namespace App\Http\Resources\Access;

/**
 * One page of the tool sessions (docs/design.md ACC-9, API-5).
 */
final readonly class ToolSessionList
{
    /**
     * @param  list<ToolSession>  $items  The sessions, newest first.
     * @param  ?string  $nextCursor  The cursor of the next page; null on the last page.
     */
    public function __construct(
        public array $items,
        public ?string $nextCursor,
    ) {}
}
