<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

/**
 * One row of a plugin's table (INT-6): its cells by their columns' keys. A column it gives no cell for is
 * drawn empty.
 */
final readonly class PluginRow
{
    /**
     * @param  array<string, PluginCell>  $cells  Its cells, by column key.
     */
    public function __construct(
        public array $cells,
    ) {}
}
