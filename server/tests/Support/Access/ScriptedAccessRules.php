<?php

declare(strict_types=1);

namespace Tests\Support\Access;

use App\Contracts\Access\AccessRules;
use App\Contracts\Capabilities\AccessRuleRequest;
use App\Contracts\Capabilities\AccessRuleVerdict;
use App\Support\Access\RuleVerdict;

/**
 * The rules plugins add, for a unit test of the decider: none unless the test gives some, each answering
 * as the test scripted it; each request asked is kept.
 */
final class ScriptedAccessRules implements AccessRules
{
    /** @var list<array{0: string, 1: AccessRuleVerdict}> Each rule's plugin and its answer, in the rules' order. */
    public array $results = [];

    /** @var list<AccessRuleRequest> Each request asked, in order. */
    public array $asked = [];

    /**
     * Whether the test gave any rule.
     */
    #[\Override]
    public function hasRules(): bool
    {
        return $this->results !== [];
    }

    /**
     * Each scripted rule's answer.
     *
     * @param  AccessRuleRequest  $request  The request, kept.
     * @return list<RuleVerdict>
     */
    #[\Override]
    public function listVerdicts(AccessRuleRequest $request): array
    {
        $this->asked[] = $request;

        return array_map(static fn (array $answer): RuleVerdict => new RuleVerdict($answer[0], $answer[1]), $this->results);
    }

    /**
     * Add a rule that answers so.
     *
     * @param  string  $plugin  The name of its plugin.
     * @param  AccessRuleVerdict  $verdict  Its answer to every request.
     */
    public function respond(string $plugin, AccessRuleVerdict $verdict): void
    {
        $this->results[] = [$plugin, $verdict];
    }
}
