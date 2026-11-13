<?php

declare(strict_types=1);

namespace App\Http\Resources\Audit;

/**
 * One page of the stored log, newest first (docs/design.md LOG-4, API-5).
 */
final readonly class LogEntryList
{
    /**
     * @param  list<LogEntry>  $items  The lines.
     * @param  ?string  $nextCursor  The cursor of the next page; null on the last page.
     */
    public function __construct(
        public array $items,
        public ?string $nextCursor,
    ) {}
}
