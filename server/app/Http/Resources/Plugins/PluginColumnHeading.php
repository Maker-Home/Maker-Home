<?php

declare(strict_types=1);

namespace App\Http\Resources\Plugins;

use App\Contracts\Capabilities\PluginColumn;
use App\Enums\Integrations\PluginCellType;
use App\Support\Contract\Example;

/**
 * One column of a table on a plugin's page (INT-6): the key each row's cells are by, its heading and the
 * type of its cells, which says which field of a cell is filled.
 */
#[Example(['key' => 'paidAt', 'heading' => 'Paid', 'type' => 'moment'])]
final readonly class PluginColumnHeading
{
    /**
     * @param  string  $key  Its key, unique in its table.
     * @param  string  $heading  Its heading, in plain words.
     * @param  PluginCellType  $type  The type of its cells.
     */
    public function __construct(
        public string $key,
        public string $heading,
        public PluginCellType $type,
    ) {}

    /** The answer for a column. */
    public static function of(PluginColumn $column): self
    {
        return new self($column->key, $column->heading, $column->type);
    }
}
