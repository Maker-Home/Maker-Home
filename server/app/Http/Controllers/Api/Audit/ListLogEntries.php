<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Audit;

use App\Http\Requests\Audit\ListLogEntriesRequest;
use App\Http\Resources\Audit\LogEntry;
use App\Http\Resources\Audit\LogEntryList;
use App\Services\Lists\DayRanges;
use App\Services\System\StoredLog;
use App\Support\Refusal;

/**
 * Search the stored log (docs/design.md LOG-1, LOG-2, LOG-4): by time, by request, by person and by
 * level, newest first, without access to the server. Lines are kept for as long as a setting keeps
 * them.
 */
final readonly class ListLogEntries
{
    /**
     * @param  StoredLog  $log  The stored log.
     * @param  DayRanges  $ranges  Resolves a preset of days.
     */
    public function __construct(private StoredLog $log, private DayRanges $ranges) {}

    /**
     * One page of the lines asked for.
     *
     * @param  ListLogEntriesRequest  $request  The filters and the page.
     * @return LogEntryList|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     *
     * @throws \JsonException When a line's context is not JSON.
     */
    public function __invoke(ListLogEntriesRequest $request): LogEntryList|Refusal
    {
        $page = $this->log->page($request->filter($this->ranges), $request->page());
        if ($page instanceof Refusal) {
            return $page;
        }

        return new LogEntryList(array_map(LogEntry::of(...), $page->items), $page->nextCursor, $page->previousCursor, $page->totalSize, $page->totalSizeIsMore);
    }
}
