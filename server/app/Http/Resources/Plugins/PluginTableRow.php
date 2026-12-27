<?php

declare(strict_types=1);

namespace App\Http\Resources\Plugins;

use App\Contracts\Capabilities\PluginTable;
use App\Support\Contract\AtMost;
use App\Support\Contract\Example;

/**
 * One row of a table on a plugin's page (INT-6): its cells, each naming its column by key. A column it
 * holds no cell for is drawn empty.
 */
#[Example(['cells' => []])]
final readonly class PluginTableRow
{
    /**
     * @param  list<PluginTableCell>  $cells  Its cells, in the columns' order.
     */
    public function __construct(
        #[AtMost(PluginTable::MOST_COLUMNS)] public array $cells,
    ) {}
}
