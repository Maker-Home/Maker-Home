<?php

declare(strict_types=1);

namespace Tests\Support\Integrations\Conformance;

use App\Contracts\ActorContext;
use App\Contracts\Capabilities\AccessRuleRequest;
use App\Contracts\Capabilities\AccessRuleVerdict;
use App\Enums\Access\AccessCredentialType;
use App\Enums\Hardware\HardwareLocationType;
use App\Enums\Integrations\AccessRuleOutcome;
use App\Enums\Integrations\PluginState;
use App\Services\Integrations\GuardedAccessRule;
use App\Services\Integrations\PluginAdministration;
use App\Services\Integrations\PluginFolders;
use App\Services\Integrations\PluginRegistry;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Integrations\IntegrationSettings;
use App\Support\Seams\RuleCalls;
use Illuminate\Support\Facades\DB;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Tests\Support\FakeActorContext;
use Tests\TestCase;

/**
 * The conformance suite of the access rule contract (docs/design.md INT-5, INT-10): a test of any plugin
 * that brings an access rule extends it, in the Feature suite, since its rule is asked as the core asks
 * it, through the registry and {@see RuleCalls::access()}, against the database. Each test switches the
 * plugin on, with the settings its subclass gives, as an admin would. The rule answers a verdict of the
 * contract, and never a failure, for a request at a tool, at an area and at no place; a denial's code is
 * of its form; what it writes is not kept, inside a caller's transaction or with none, where the database
 * refuses it; and it answers within the limit of a plugin's call, with no fault recorded.
 */
abstract class AccessRuleConformance extends TestCase
{
    /**
     * The folder that holds the plugin's own folder.
     */
    abstract protected function pluginFolders(): string;

    /**
     * The plugin's name, which is its folder's.
     */
    abstract protected function pluginName(): string;

    /**
     * The settings the plugin is switched on with.
     *
     * @return array<string, string|int|float|bool|null>
     */
    protected function settings(): array
    {
        return [];
    }

    /**
     * Make the rule write before it answers, where the plugin can be told to, so the suite sees the write
     * undone. A plugin that cannot be told to has nothing to do here: what it writes is not kept all the same.
     */
    protected function makeItWrite(): void {}

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(PluginFolders::class, new PluginFolders([$this->pluginFolders()], $this->app->make(LoggerInterface::class)));
        $this->app->forgetInstance(PluginRegistry::class);
    }

    public function test_it_answers_a_verdict_of_the_contract_at_a_tool_at_an_area_and_at_no_place(): void
    {
        $rule = $this->switchedOn();

        foreach ([HardwareLocationType::Tool, HardwareLocationType::Area, null] as $placeType) {
            $verdict = $this->ask($rule, $this->request($placeType));

            $this->assertFalse($verdict->isFailed(), 'It answers allow, deny or no opinion, and never fails.');
        }
    }

    public function test_a_denial_it_gives_has_a_code_of_the_form_and_short_words(): void
    {
        $rule = $this->switchedOn();

        foreach ([HardwareLocationType::Tool, HardwareLocationType::Area, null] as $placeType) {
            $verdict = $this->ask($rule, $this->request($placeType));
            if ($verdict->outcome !== AccessRuleOutcome::Deny) {
                $this->assertNull($verdict->code, 'Only a denial carries a code.');

                continue;
            }
            $this->assertTrue(AccessRuleVerdict::isCode((string) $verdict->code));
            $this->assertLessThanOrEqual(AccessRuleVerdict::WORDS_MAX_LENGTH, mb_strlen((string) $verdict->words));
        }
    }

    public function test_a_write_it_makes_is_not_kept(): void
    {
        $rule = $this->switchedOn();
        $recordId = (int) $rule->plugin()->recordId;
        $kept = DB::table('plugin_store_entries')->where('plugin_id', $recordId)->orderBy('key')->get(['key', 'value'])->all();
        $this->makeItWrite();

        $alone = $this->ask($rule, $this->request(HardwareLocationType::Tool));
        $inside = DB::transaction(fn (): AccessRuleVerdict => $this->ask($rule, $this->request(HardwareLocationType::Area)));

        $this->assertSame(AccessRuleVerdict::class, $inside::class, 'Inside a caller\'s transaction its write is refused: it may have failed, and it answers a verdict all the same.');
        $this->assertSame(AccessRuleVerdict::class, $alone::class, 'With no caller\'s transaction its write is refused as well.');
        $this->assertEquals($kept, DB::table('plugin_store_entries')->where('plugin_id', $recordId)->orderBy('key')->get(['key', 'value'])->all(), 'Its own store is as it was.');
        $this->assertSame(0, DB::transactionLevel());
    }

    public function test_it_answers_within_the_limit_of_a_call_with_no_fault(): void
    {
        $rule = $this->switchedOn();
        $recordId = (int) $rule->plugin()->recordId;
        $faults = DB::table('plugin_faults')->where('plugin_id', $recordId)->count();

        $verdict = $this->ask($rule, $this->request(HardwareLocationType::Tool));

        $this->assertFalse($verdict->isFailed());
        $this->assertSame($faults, DB::table('plugin_faults')->where('plugin_id', $recordId)->count(), 'No fault was recorded: it took no longer than a call may.');
    }

    /**
     * Switch the plugin on as an admin would, and take its rule as the core is handed it.
     */
    private function switchedOn(): GuardedAccessRule
    {
        $administration = $this->app->make(PluginAdministration::class);
        $registry = $this->app->make(PluginRegistry::class);
        $this->app->make(ActorContext::class)->actingAs(FakeActorContext::person(), fn (): InstalledPlugin => DB::transaction(function () use ($administration, $registry): InstalledPlugin {
            $plugin = $this->installed($registry);
            if ($this->settings() !== []) {
                $changed = $administration->changeSettings($plugin, $this->settings());
                $this->assertInstanceOf(InstalledPlugin::class, $changed);
                $plugin = $this->installed($registry);
            }
            $changed = $administration->changeState($plugin, PluginState::InUse);
            $this->assertInstanceOf(InstalledPlugin::class, $changed);

            return $changed;
        }));
        foreach ($registry->accessRules() as $rule) {
            if ($rule->plugin()->name() === $this->pluginName()) {
                return $rule;
            }
        }
        $this->fail("The plugin {$this->pluginName()} is on and the registry hands out no rule of it.");
    }

    /**
     * Ask the rule as the core does, for a person at a reader.
     *
     * @param  GuardedAccessRule  $rule  The rule.
     * @param  AccessRuleRequest  $request  The request.
     */
    private function ask(GuardedAccessRule $rule, AccessRuleRequest $request): AccessRuleVerdict
    {
        return $this->app->make(ActorContext::class)->actingAs(FakeActorContext::person(), static fn (): AccessRuleVerdict => $rule->check($request, IntegrationSettings::DEFAULT_ACCESS_RULES_SECONDS));
    }

    /**
     * The plugin as installed.
     *
     * @param  PluginRegistry  $registry  The registry.
     */
    private function installed(PluginRegistry $registry): InstalledPlugin
    {
        foreach ($registry->installed() as $plugin) {
            if ($plugin->name() === $this->pluginName()) {
                $this->assertNull($plugin->unfit, 'It fits the contracts this server has.');

                return $plugin;
            }
        }
        $this->fail("No plugin {$this->pluginName()} is installed.");
    }

    /**
     * A request at a place of a type, or at none.
     *
     * @param  ?HardwareLocationType  $placeType  The type of place; null for no place.
     */
    private function request(?HardwareLocationType $placeType): AccessRuleRequest
    {
        $at = \DateTimeImmutable::createFromInterface($this->app->make(ClockInterface::class)->now())->setTimezone(new \DateTimeZone('UTC'));

        return new AccessRuleRequest(
            'conformancePerson',
            $placeType,
            $placeType === null ? null : 'conformancePlace',
            $placeType === null ? [] : ['conformanceRoom', 'conformanceBuilding'],
            $at,
            AccessCredentialType::Badge,
        );
    }
}
