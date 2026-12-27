<?php

declare(strict_types=1);

namespace App\Http\Resources\Plugins;

use App\Contracts\Capabilities\PluginTable;
use App\Support\Api\PageRequest;
use App\Support\Contract\AtMost;
use App\Support\Contract\Example;
use App\Support\Contract\MayBeLeftOut;

/**
 * A section of a table on a plugin's page (INT-6, API-5): its columns and one page of its rows, paged by
 * the API's cursors as every list is. The read of the plugin gives the first page; `readPluginSection`
 * gives another. The total is what the plugin gave, and is more where the outside system holds more.
 */
#[Example(['columns' => [], 'items' => [], 'nextCursor' => null, 'previousCursor' => null])]
final readonly class PluginTableSection
{
    /**
     * @param  list<PluginColumnHeading>  $columns  Its columns, in order.
     * @param  list<PluginTableRow>  $items  One page of its rows, in the plugin's order.
     * @param  ?string  $nextCursor  The cursor of the next page; null on the last.
     * @param  ?string  $previousCursor  The cursor of the page before; null on the first.
     * @param  ?int  $totalSize  How many rows the plugin gave; null where not asked.
     * @param  ?bool  $totalSizeIsMore  Whether the outside system holds more rows than were given; null with the total.
     */
    public function __construct(
        #[AtMost(PluginTable::MOST_COLUMNS)] public array $columns,
        #[AtMost(PageRequest::MAXIMUM_LIMIT)] public array $items,
        public ?string $nextCursor,
        public ?string $previousCursor,
        #[MayBeLeftOut] public ?int $totalSize = null,
        #[MayBeLeftOut] public ?bool $totalSizeIsMore = null,
    ) {}
}
