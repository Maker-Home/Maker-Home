<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

use App\Enums\Catalogue\Permission;
use App\Enums\Integrations\PluginCellType;

/**
 * A section of a table on a plugin's page (INT-6, API-5): its columns, each of a type, and its rows, all
 * that one call gives, which the core pages by the API's cursors. Each cell is of its column's type.
 */
final readonly class PluginTable
{
    /** The most columns a table has. */
    public const int MOST_COLUMNS = 12;

    /** The most rows a plugin gives of a table. */
    public const int MOST_ROWS = 2000;

    /**
     * @param  string  $key  Its key, unique on the page.
     * @param  list<PluginColumn>  $columns  Its columns, in order, at least one.
     * @param  list<PluginRow>  $rows  Its rows, in order.
     * @param  bool  $hasMore  Whether the outside system holds more rows than were given.
     * @param  ?string  $title  Its heading; null for none.
     * @param  Permission  $permission  The permission that shows it.
     *
     * @throws PluginNonsense When a limit is broken, two columns share a key, or a cell names no column or is of another type.
     */
    public function __construct(
        public string $key,
        public array $columns,
        public array $rows,
        public bool $hasMore = false,
        public ?string $title = null,
        public Permission $permission = Permission::SystemPluginSettingView,
    ) {
        PluginPageLimits::requireKey($key, 'section');
        PluginPageLimits::requireOptionalWords($title, PluginPageLimits::TITLE_MAX_LENGTH, 'section\'s title');
        if ($columns === [] || count($columns) > self::MOST_COLUMNS) {
            throw new PluginNonsense('A table has from 1 to '.self::MOST_COLUMNS.' columns.');
        }
        if (count($rows) > self::MOST_ROWS) {
            throw new PluginNonsense('A table gives at most '.self::MOST_ROWS.' rows.');
        }
        /** @var array<string, PluginCellType> $types */
        $types = [];
        foreach ($columns as $column) {
            if (isset($types[$column->key])) {
                throw new PluginNonsense('A table\'s columns each have a key of their own.');
            }
            $types[$column->key] = $column->type;
        }
        foreach ($rows as $row) {
            foreach ($row->cells as $key => $cell) {
                if (($types[$key] ?? null) !== $cell->type) {
                    throw new PluginNonsense('Each cell of a row is of its column\'s type.');
                }
            }
        }
    }
}
