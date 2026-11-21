<?php

declare(strict_types=1);

namespace Tests\Feature\Integrations;

use App\Contracts\Capabilities\AccessRuleRequest;
use App\Contracts\Capabilities\AccessRuleVerdict;
use App\Contracts\Capabilities\PluginStore;
use Tests\Support\Integrations\Conformance\AccessRuleConformance;
use Tests\Support\Integrations\PluginScript;

/**
 * The fake access rule plugin passes the access rule contract's conformance suite (docs/design.md INT-5,
 * INT-10), told to write to its store before it answers, so the suite sees the write undone.
 */
final class FakeAccessRulePluginTest extends AccessRuleConformance
{
    private PluginScript $script;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->script = new PluginScript;
        $this->app->instance(PluginScript::class, $this->script);
    }

    /**
     * The test support folder of plugins.
     */
    #[\Override]
    protected function pluginFolders(): string
    {
        return base_path('tests/Support/Integrations/Plugins');
    }

    /**
     * The fake's name.
     */
    #[\Override]
    protected function pluginName(): string
    {
        return 'FakeAccessRule';
    }

    /**
     * Tell the fake to write to its store and then allow.
     */
    #[\Override]
    protected function makeItWrite(): void
    {
        $this->script->answerAccess($this->pluginName(), static function (AccessRuleRequest $request, PluginStore $store): AccessRuleVerdict {
            $store->put('lastPerson', $request->personId);

            return AccessRuleVerdict::allow();
        });
    }
}
