<?php

declare(strict_types=1);

namespace Tests\Support\Integrations;

use App\Contracts\Capabilities\AccessRule;
use App\Contracts\Capabilities\AccessRuleRequest;
use App\Contracts\Capabilities\AccessRuleVerdict;
use App\Contracts\Capabilities\PluginContext;
use App\Contracts\Capabilities\PluginInterface;
use App\Contracts\Capabilities\SelfTestOutcome;

/**
 * A working access rule plugin in memory (docs/design.md INT-5, INT-10): it names no capability and brings
 * only its rule, whose manifest folder is `Plugins/FakeAccessRule`. It answers each request as the test
 * scripted in {@see PluginScript::respondToAccess()}, no opinion where nothing was scripted, after whatever
 * the script says the call does first ({@see PluginScript::before()}): throw, or take too long. Made, it
 * does what the script says it does then ({@see PluginScript::made()}).
 */
final readonly class FakeAccessRulePlugin implements AccessRule, PluginInterface
{
    /**
     * @param  PluginContext  $context  Its name, settings and store.
     * @param  PluginScript  $script  What the test says it answers.
     */
    public function __construct(
        private PluginContext $context,
        private PluginScript $script,
    ) {
        $this->script->made($this->context->name, $this->context->store);
    }

    /**
     * It always passes.
     */
    #[\Override]
    public function selfTest(): SelfTestOutcome
    {
        return new SelfTestOutcome(true, 'The fake access rule is ready.');
    }

    /**
     * Answer as the test scripted.
     *
     * @param  AccessRuleRequest  $request  Who, where, when and by what.
     */
    #[\Override]
    public function check(AccessRuleRequest $request): AccessRuleVerdict
    {
        $this->script->before($this->context->name, 'check');
        /** @var AccessRuleVerdict $answer A scripted answer of another type is a type error, as a plugin's would be. */
        $answer = $this->script->accessResult($this->context->name, $request, $this->context->store);

        return $answer;
    }
}
