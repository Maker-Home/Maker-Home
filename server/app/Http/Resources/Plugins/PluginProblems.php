<?php

declare(strict_types=1);

namespace App\Http\Resources\Plugins;

/**
 * The problems section of a plugin's page (docs/design.md INT-6): the problems with its settings the
 * plugin reports, to a caller who may view plugins. It is answered only where there is one.
 */
final readonly class PluginProblems
{
    /**
     * @param  list<PluginProblemLine>  $problems  The problems, in the order the plugin gives them.
     */
    public function __construct(
        public array $problems,
    ) {}
}
