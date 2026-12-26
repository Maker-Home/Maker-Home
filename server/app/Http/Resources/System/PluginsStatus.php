<?php

declare(strict_types=1);

namespace App\Http\Resources\System;

use App\Support\Contract\Example;

/**
 * What waits on an admin among the plugins, as the API gives it (INT-12, INT-15): counts
 * alone, as `mh plugins waiting` counts them.
 */
#[Example(['waitingCount' => 0, 'settingsWaitingCount' => 0])]
final readonly class PluginsStatus
{
    /**
     * @param  int  $waitingCount  Plugins in use that are handed to nothing, because they do not fit or their folder is missing.
     * @param  int  $settingsWaitingCount  Settings that send work to a plugin that cannot take it.
     */
    public function __construct(
        public int $waitingCount,
        public int $settingsWaitingCount,
    ) {}
}
