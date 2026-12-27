<?php

declare(strict_types=1);

namespace App\Http\Resources\Plugins;

use App\Contracts\Capabilities\PluginActions;
use App\Support\Contract\AtMost;
use App\Support\Contract\Example;

/**
 * A section of actions on a plugin's page (INT-6): a row of buttons, each a named act of the plugin's that
 * `invokePluginAction` sends.
 */
#[Example(['actions' => []])]
final readonly class PluginActionsSection
{
    /**
     * @param  list<PluginActionEntry>  $actions  Its actions, in order.
     */
    public function __construct(
        #[AtMost(PluginActions::MOST)] public array $actions,
    ) {}
}
