<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

use App\Enums\Integrations\PluginReferenceType;

/**
 * A record of the system's that a cell of a plugin's table names (INT-6): its type and its id, as the API
 * gives it. The core reads its name; an id of no record leaves the cell empty.
 */
final readonly class PluginRecordReference
{
    /** The most characters an id has. */
    public const int ID_MAX_LENGTH = 40;

    /**
     * @param  PluginReferenceType  $recordType  The type of record.
     * @param  string  $id  Its id, as the API gives it.
     *
     * @throws PluginNonsense When the id is empty or too long.
     */
    public function __construct(
        public PluginReferenceType $recordType,
        public string $id,
    ) {
        PluginPageLimits::requireWords($id, self::ID_MAX_LENGTH, 'record\'s id');
    }
}
