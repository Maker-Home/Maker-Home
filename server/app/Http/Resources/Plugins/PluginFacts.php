<?php

declare(strict_types=1);

namespace App\Http\Resources\Plugins;

/**
 * A section of facts on a plugin's page (INT-6): lines of a label and a value. The core's own, keyed
 * `facts`, holds first what the part that owns its capability says of it, to a caller who holds that
 * part's permission, then what the plugin says of itself, to a caller who may view plugins' settings; a
 * plugin that describes its page may give more of its own.
 */
final readonly class PluginFacts
{
    /**
     * @param  list<PluginFact>  $lines  The lines, in the order to show them.
     */
    public function __construct(
        public array $lines,
    ) {}
}
