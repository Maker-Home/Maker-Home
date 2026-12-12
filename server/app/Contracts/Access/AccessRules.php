<?php

declare(strict_types=1);

namespace App\Contracts\Access;

use App\Contracts\Capabilities\AccessRuleRequest;
use App\Services\Access\AccessDecision;
use App\Support\Access\RuleVerdict;

/**
 * What the access decision reads of the rules plugins add (docs/design.md ACC-2 step 8, INT-10, P3, P5):
 * the answer of each rule asked now, in the order of the plugins' names, each with its plugin's name. A
 * rule that fails, cannot be made, does not fit or runs past its time answers that it failed, and is never
 * left out. It decides nothing: what an answer does to the decision is {@see AccessDecision}'s alone. The
 * integrations part implements it, so the decision names no plugin and no registry.
 */
interface AccessRules
{
    /**
     * Whether any rule may be asked now, answered with no statement: false where no plugin brings one,
     * when {@see listVerdicts()} would answer none, so the decision builds no request and costs nothing more.
     */
    public function hasRules(): bool;

    /**
     * Each rule's answer for one request.
     *
     * @param  AccessRuleRequest  $request  Who, where, when and by what, in public ids alone.
     * @return list<RuleVerdict> One for each rule asked, in the order of the plugins' names; empty where no plugin that brings a rule is on.
     */
    public function listVerdicts(AccessRuleRequest $request): array;
}
