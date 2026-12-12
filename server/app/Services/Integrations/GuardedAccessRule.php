<?php

declare(strict_types=1);

namespace App\Services\Integrations;

use App\Contracts\Capabilities\AccessRule;
use App\Contracts\Capabilities\AccessRuleRequest;
use App\Contracts\Capabilities\AccessRuleVerdict;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Refusal;
use App\Support\Stubs\RuleCalls;

/**
 * A plugin's access rule as the core is handed it (docs/design.md INT-10, INT-11): every check is asked
 * through {@see RuleCalls::access()}, which makes the rule inside the call, so whatever the rule wrote is
 * rolled back and a rule that fails, cannot be made or whose plugin does not fit answers
 * {@see AccessRuleVerdict::failed()}.
 */
final readonly class GuardedAccessRule
{
    /**
     * @param  RuleCalls  $calls  The one way a rule is asked.
     * @param  InstalledPlugin  $plugin  Which plugin it is.
     * @param  \Closure(\Closure(\Closure(): mixed): mixed, \Closure(string): void): (AccessRule|Refusal)  $make  Makes the plugin itself, as {@see RuleCalls::access()} asks.
     */
    public function __construct(
        private RuleCalls $calls,
        private InstalledPlugin $plugin,
        private \Closure $make,
    ) {}

    /**
     * The plugin the rule is of.
     */
    public function plugin(): InstalledPlugin
    {
        return $this->plugin;
    }

    /**
     * Ask the rule, guarded.
     *
     * @param  AccessRuleRequest  $request  Who, where, when and by what.
     * @param  float  $seconds  The time it is given from now, as {@see RuleCalls::access()} takes it.
     */
    public function check(AccessRuleRequest $request, float $seconds): AccessRuleVerdict
    {
        return $this->calls->access($this->plugin, $this->make, $request, $seconds);
    }
}
