<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

use App\Enums\Integrations\PluginCellType;

/**
 * One column of a plugin's table (INT-6): its key, which each row's cells are by, its heading and the
 * type of its cells.
 */
final readonly class PluginColumn
{
    /** The most characters a heading has. */
    public const int HEADING_MAX_LENGTH = 40;

    /**
     * @param  string  $key  Its key, unique in its table.
     * @param  string  $heading  Its heading, in plain words.
     * @param  PluginCellType  $type  The type of its cells.
     *
     * @throws PluginNonsense When the key or the heading breaks its limit.
     */
    public function __construct(
        public string $key,
        public string $heading,
        public PluginCellType $type,
    ) {
        PluginPageLimits::requireKey($key, 'column');
        PluginPageLimits::requireWords($heading, self::HEADING_MAX_LENGTH, 'column\'s heading');
    }
}
