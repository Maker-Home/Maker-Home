<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

use App\Enums\Integrations\PluginOwnAbility;
use App\Support\Stubs\RuleCalls;

/**
 * A plugin's access rule (docs/design.md INT-10, INT-12): a check it adds to the access decision without
 * owning it. Any plugin may bring one, whatever its capability, by declaring
 * {@see PluginOwnAbility::AddsAccessRule} and giving this contract's version as `accessRuleVersion` in its
 * manifest; its main class implements this beside {@see PluginInterface}.
 *
 * A rule reads and answers, and never writes: it is asked only through {@see RuleCalls::access()}, which
 * rolls back whatever it wrote. It is handed its request, its settings and only the services its manifest
 * names from the fixed list (SEC-25). One that throws, takes too long, answers something that is not a
 * verdict, or changes the level of transactions has failed, which counts as a denial.
 */
interface AccessRule
{
    /** The contract's version (INT-12). */
    public const string RULE_VERSION = '1';

    /**
     * Whether the rule lets a person in at a place now.
     *
     * @param  AccessRuleRequest  $request  Who, where, when and by what.
     */
    public function check(AccessRuleRequest $request): AccessRuleVerdict;
}
