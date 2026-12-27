<?php

declare(strict_types=1);

namespace App\Enums\Tools;

use App\Contracts\Includes\RecordIncludeName;

/**
 * The includes of the read of a tool (API-25, ACC-30): what a caller may ask for by name in `include`, answered
 * beside it under `included`.
 *
 * Each is the first page of a list that has an operation of its own, which goes on from the page's `nextCursor`.
 */
enum ToolInclude: string implements RecordIncludeName
{
    /** What a person must have to use it, agreements signed and the ID check, its area's first and then each area's above, fifty to a page, as listToolRequirements lists them. Given to whoever reads the tool. */
    case Requirements = 'requirements';

    /**
     * The read of a tool.
     */
    #[\Override]
    public static function read(): string
    {
        return 'readTool';
    }
}
