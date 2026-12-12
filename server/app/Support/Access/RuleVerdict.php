<?php

declare(strict_types=1);

namespace App\Support\Access;

use App\Contracts\Capabilities\AccessRuleVerdict;
use App\Enums\Access\AccessReason;
use App\Enums\Integrations\AccessRuleDecision;
use App\Services\Access\AccessDecision;

/**
 * One plugin's access rule's answer to one request (docs/design.md INT-10, ACC-2 step 8), with the name of
 * the plugin whose rule it is: what {@see AccessDecision} reads at step 8. A denial refuses with
 * `ruleDenied` and a failure with `ruleFailed`; an allow and no opinion change nothing.
 */
final readonly class RuleVerdict
{
    /**
     * @param  string  $plugin  The name of the plugin whose rule answered.
     * @param  AccessRuleVerdict  $verdict  What it answered, or that it failed.
     */
    public function __construct(
        public string $plugin,
        public AccessRuleVerdict $verdict,
    ) {}

    /**
     * The reason it refuses for: `ruleDenied` for a denial, `ruleFailed` for a failure; null for an allow
     * or no opinion, which refuse nothing.
     */
    public function reason(): ?AccessReason
    {
        return match ($this->verdict->outcome) {
            AccessRuleDecision::Deny => AccessReason::RuleDenied,
            AccessRuleDecision::Failed => AccessReason::RuleFailed,
            AccessRuleDecision::Allow, AccessRuleDecision::NoOpinion => null,
        };
    }

    /**
     * The rule's own reason code for a denial; null for a failure and for every other answer.
     */
    public function code(): ?string
    {
        return $this->verdict->code;
    }

    /**
     * Why, in words for the log alone: a denial's, or the core's words for a failure; null for an allow or
     * no opinion.
     */
    public function words(): ?string
    {
        return $this->verdict->words;
    }
}
