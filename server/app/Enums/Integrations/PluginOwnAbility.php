<?php

declare(strict_types=1);

namespace App\Enums\Integrations;

use App\Contracts\Capabilities\PluginAbility;
use App\Contracts\Capabilities\PluginFactReporter;

/**
 * The optional abilities any plugin may declare, whatever its capability (docs/design.md INT-4, R575).
 */
enum PluginOwnAbility: string implements PluginAbility
{
    /**
     * It says a few short things of itself for its page, without a call to its outside system
     * ({@see PluginFactReporter}).
     */
    case ReportsFacts = 'reportsFacts';
}
