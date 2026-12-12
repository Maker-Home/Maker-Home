<?php

declare(strict_types=1);

namespace App\Http\Resources\Plugins;

/**
 * The facts section of a plugin's page (docs/design.md R575): first what the part that owns its
 * capability says of it, to a caller who holds that part's permission, then what the plugin says of
 * itself, to a caller who may view plugins.
 */
final readonly class PluginDetails
{
    /**
     * @param  list<PluginDetailLine>  $lines  The lines, in the order to show them.
     */
    public function __construct(
        public array $lines,
    ) {}
}
