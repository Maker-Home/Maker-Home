<?php

declare(strict_types=1);

namespace App\Support\Integrations;

use App\Enums\Integrations\PluginState;
use App\Support\PublicId;

/**
 * A plugin an admin gave a state it is handed in whose folder is not found (docs/design.md INT-12, INT-15,
 * R220, LOG-5): an update removed the folder, or its manifest no longer reads. It is known only by its
 * record, so it has no manifest and is handed to nothing; the work it was given has stopped, so it is
 * listed by `mh plugins waiting` and is a fault while it holds. Disable is given it, and switches it off.
 */
final readonly class MissingPlugin
{
    /** Why it is handed to nothing, for an admin. */
    public const string REASON = 'Its folder is missing or cannot be read, so it is not used. Put its folder back as it was, or install the plugin again.';

    /**
     * @param  string  $name  Its name, as its record keeps it.
     * @param  PublicId  $id  Its record's id.
     * @param  PluginState  $state  The state its record holds: one it is handed in, or off once it is disabled.
     * @param  int  $recordId  The row key of its record. Never leaves the server.
     */
    public function __construct(
        public string $name,
        public PublicId $id,
        public PluginState $state,
        public int $recordId,
    ) {}
}
