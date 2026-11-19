<?php

declare(strict_types=1);

namespace App\Http\Resources\System;

/**
 * One page of the database's migrations (docs/design.md ADM-17, API-5).
 */
final readonly class MigrationList
{
    /**
     * @param  list<Migration>  $items  The migrations, the newest first by name.
     * @param  ?string  $nextCursor  The cursor of the next page; null on the last page.
     */
    public function __construct(
        public array $items,
        public ?string $nextCursor,
    ) {}
}
