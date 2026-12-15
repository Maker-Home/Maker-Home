<?php

declare(strict_types=1);

namespace Tests\Support\Integrations;

use App\Contracts\Capabilities\AccessRule;
use App\Contracts\Capabilities\AccessRuleRequest;
use App\Contracts\Capabilities\AccessRuleVerdict;
use App\Contracts\Capabilities\Challenge;
use App\Contracts\Capabilities\ChallengeAnswer;
use App\Contracts\Capabilities\ChallengeInterface;
use App\Contracts\Capabilities\ChallengeRequest;
use App\Contracts\Capabilities\ChallengeVerdict;
use App\Contracts\Capabilities\PluginContext;
use App\Contracts\Capabilities\SelfTestResult;

/**
 * A plugin of a capability that brings an access rule beside it (docs/design.md INT-10): a challenge
 * plugin that refuses every challenge, and a rule that answers as the test scripted
 * ({@see PluginScript::respondToAccess()}).
 */
final readonly class ChallengeAndAccessRulePlugin implements AccessRule, ChallengeInterface
{
    /**
     * @param  PluginContext  $context  Its name, settings and store.
     * @param  PluginScript  $script  What the test says its rule answers.
     */
    public function __construct(
        private PluginContext $context,
        private PluginScript $script,
    ) {}

    /**
     * It always passes.
     */
    #[\Override]
    public function selfTest(): SelfTestResult
    {
        return new SelfTestResult(true, 'The challenge and its rule are ready.');
    }

    /**
     * Issue a challenge nobody passes.
     *
     * @param  ChallengeRequest  $request  The form and the caller.
     */
    #[\Override]
    public function issue(ChallengeRequest $request): Challenge
    {
        return new Challenge('challenge-'.$request->form->value, []);
    }

    /**
     * Refuse every answer.
     *
     * @param  ChallengeAnswer  $answer  The answer.
     */
    #[\Override]
    public function verify(ChallengeAnswer $answer): ChallengeVerdict
    {
        return new ChallengeVerdict(false, 'Nobody passes this challenge.');
    }

    /**
     * Answer as the test scripted.
     *
     * @param  AccessRuleRequest  $request  Who, where, when and by what.
     */
    #[\Override]
    public function check(AccessRuleRequest $request): AccessRuleVerdict
    {
        /** @var AccessRuleVerdict $answer A scripted answer of another type is a type error, as a plugin's would be. */
        $answer = $this->script->accessResult($this->context->name, $request, $this->context->store);

        return $answer;
    }
}
