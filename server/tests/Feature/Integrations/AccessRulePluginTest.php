<?php

declare(strict_types=1);

namespace Tests\Feature\Integrations;

use App\Contracts\ActorContext;
use App\Contracts\Capabilities\AccessRule;
use App\Contracts\Capabilities\AccessRuleRequest;
use App\Contracts\Capabilities\AccessRuleVerdict;
use App\Contracts\Capabilities\ChallengeInterface;
use App\Contracts\Capabilities\PluginStore;
use App\Enums\Access\AccessCredentialType;
use App\Enums\Catalogue\Permission;
use App\Enums\Hardware\HardwareLocationType;
use App\Enums\Integrations\AccessRuleDecision;
use App\Enums\Integrations\Capability;
use App\Enums\Integrations\PluginFaultType;
use App\Enums\Integrations\PluginOwnAbility;
use App\Enums\Integrations\PluginState;
use App\Services\Integrations\GuardedAccessRule;
use App\Services\Integrations\PluginFaults;
use App\Services\Integrations\PluginRegistry;
use App\Services\Tasks\Details\SystemFaults;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Integrations\IntegrationSettings;
use App\Support\Stubs\RuleCalls;
use Illuminate\Support\Facades\DB;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Tests\Support\FakeActorContext;
use Tests\Support\Integrations\ChallengeAndAccessRulePlugin;
use Tests\Support\Integrations\FakeAccessRulePlugin;
use Tests\Support\Integrations\ScriptedPlugin;
use Tests\Support\MemoryLogger;

/**
 * A plugin's access rule: how a plugin brings one in its manifest, which rules the registry hands out, and how a rule
 * that throws, takes too long, answers nonsense or changes the level of transactions is answered as failed with nothing
 * it wrote kept (INT-4, INT-10, INT-11, INT-12, INT-15).
 */
final class AccessRulePluginTest extends IntegrationsTestCase
{
    private MemoryLogger $log;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->log = new MemoryLogger;
        $this->swap(LoggerInterface::class, $this->log);
        $this->readFolders();
    }

    public function test_a_plugin_that_brings_only_a_rule_names_no_capability_and_fits(): void
    {
        $plugin = $this->plugin($this->placeRule());

        $this->assertNull($plugin->manifest->capability);
        $this->assertNull($plugin->manifest->contractVersion);
        $this->assertSame(AccessRule::RULE_VERSION, $plugin->manifest->accessRuleVersion);
        $this->assertTrue($plugin->can(PluginOwnAbility::AddsAccessRule));
        $this->assertNull($plugin->unfit);
    }

    public function test_a_plugin_of_a_capability_may_declare_a_rule_beside_it(): void
    {
        $plugin = $this->plugin($this->placeChallengeWithRule());

        $this->assertSame(Capability::ChallengeInterface, $plugin->manifest->capability);
        $this->assertTrue($plugin->can(PluginOwnAbility::AddsAccessRule));
        $this->assertNull($plugin->unfit);
    }

    public function test_a_manifest_that_gives_the_rule_or_its_version_without_the_other_or_no_capability_is_refused(): void
    {
        $noVersion = $this->placeRule(['accessRuleVersion' => null]);
        $noAbility = $this->placePlugin(['accessRuleVersion' => AccessRule::RULE_VERSION]);
        $nothing = $this->placeRule(['abilities' => [], 'accessRuleVersion' => null]);
        $versionAlone = $this->placeRule(['contractVersion' => '2']);
        $names = array_map(static fn (InstalledPlugin $one): string => $one->name(), $this->app->make(PluginRegistry::class)->installed());

        $this->assertNotContains($noVersion, $names);
        $this->assertNotContains($noAbility, $names);
        $this->assertNotContains($nothing, $names);
        $this->assertNotContains($versionAlone, $names);
        $warned = array_column(array_column(array_filter($this->log->entries(), static fn (array $entry): bool => $entry['message'] === 'Plugin folder not listed'), 'context'), 'reason', 'plugin');
        $this->assertSame("The manifest of {$noVersion} has no accessRuleVersion.", $warned[$noVersion] ?? null);
        $this->assertSame("The manifest of {$noAbility} gives an accessRuleVersion, and it does not declare addsAccessRule.", $warned[$noAbility] ?? null);
        $this->assertSame("The manifest of {$nothing} has no capability.", $warned[$nothing] ?? null);
        $this->assertSame("The manifest of {$versionAlone} gives a contractVersion and names no capability.", $warned[$versionAlone] ?? null);
    }

    public function test_a_rule_declared_and_not_implemented_implemented_and_not_declared_or_of_another_version_does_not_fit(): void
    {
        $notImplemented = $this->plugin($this->placePlugin(['abilities' => ['carriesEmail', 'addsAccessRule'], 'accessRuleVersion' => AccessRule::RULE_VERSION]));
        $notDeclared = $this->plugin($this->placeChallengeWithRule(['abilities' => [], 'accessRuleVersion' => null]));
        $otherVersion = $this->plugin($this->placeRule(['accessRuleVersion' => '0']));

        $this->assertSame('It says it adds a check to access, and its code does not do what its contract for that asks. Ask its developer for a version that works with this server.', $notImplemented->unfit);
        $this->assertSame('Its code adds a check to access, and its manifest does not say so, as its contract asks. Ask its developer for a version that works with this server.', $notDeclared->unfit);
        $this->assertSame('It was built for another version of this server: its contract for a check to access is of version 0, and this server takes version '.AccessRule::RULE_VERSION.'. Install the version of the plugin built for this server.', $otherVersion->unfit);
        foreach ([$notImplemented, $notDeclared, $otherVersion] as $plugin) {
            $this->assertStringNotContainsString('accessRule', (string) $plugin->unfit, 'A reason an admin reads names no contract by its key.');
            $this->assertStringNotContainsString('Interface', (string) $plugin->unfit);
        }
    }

    public function test_a_rule_that_is_on_and_stops_fitting_has_failed_and_is_reported(): void
    {
        $versioned = $this->enable($this->placeRule());
        $unimplemented = $this->enable($this->placeRule());
        $missing = $this->enable($this->placeRule());
        $undeclared = $this->enable($this->placeChallengeWithRule());
        $this->updateManifest($versioned->name(), ['accessRuleVersion' => '0']);
        $this->updateManifest($unimplemented->name(), ['class' => ScriptedPlugin::class]);
        $this->updateManifest($missing->name(), ['class' => FakeAccessRulePlugin::class.'Missing']);
        $this->updateManifest($undeclared->name(), ['abilities' => [], 'accessRuleVersion' => null]);
        $registry = $this->app->make(PluginRegistry::class);

        $handed = self::names($registry->accessRules());
        $challenges = array_map(static fn (InstalledPlugin $one): string => $one->name(), $registry->ofCapability(Capability::ChallengeInterface));

        foreach ([$versioned, $unimplemented, $missing] as $plugin) {
            $this->assertContains($plugin->name(), $handed, 'A rule that does not fit is never left out.');
            $verdict = $this->rule($plugin)->check($this->request(), IntegrationSettings::DEFAULT_ACCESS_RULES_SECONDS);
            $this->assertTrue($verdict->isFailed(), 'It has failed, which counts as a denial.');
            $lines = $this->failureLines($plugin);
            $this->assertCount(1, $lines);
            $this->assertSame(SystemFaults::SHOWN_AS_UNFIT_PLUGIN, $lines[0]['context'][SystemFaults::SHOWN_AS] ?? null, 'The list shows it as the plugin that does not fit, once.');
        }
        $this->assertStringStartsWith('It says it adds a check to access', (string) $this->plugin($unimplemented->name())->unfit);
        $this->assertNotContains($undeclared->name(), $handed, 'A plugin that declares no rule brings none.');
        $this->assertNotContains($undeclared->name(), $challenges);
        $reported = array_column(array_column(array_filter($this->log->entries(), static fn (array $entry): bool => $entry['level'] === 'error' && $entry['message'] === 'A plugin in use is not being used'), 'context'), 'reason', 'plugin');
        foreach ([$versioned, $unimplemented, $missing, $undeclared] as $plugin) {
            $this->assertSame($this->plugin($plugin->name())->unfit, $reported[$plugin->name()] ?? null);
        }
    }

    public function test_the_rules_handed_out_are_those_on_in_the_order_of_the_plugins_names_and_none_of_one_that_is_off(): void
    {
        $first = $this->enable($this->placeRule());
        $second = $this->enable($this->placeChallengeWithRule());
        $third = $this->enable($this->placeRule());
        $off = $this->enable($this->placeRule(), PluginState::Off);
        $unfit = $this->enable($this->placeRule());
        $this->updateManifest($unfit->name(), ['accessRuleVersion' => '0']);
        $ours = [$first->name(), $second->name(), $third->name(), $off->name(), $unfit->name()];
        $expected = [$first->name(), $second->name(), $third->name(), $unfit->name()];
        sort($expected, SORT_STRING);

        $handed = array_values(array_intersect(self::names($this->app->make(PluginRegistry::class)->accessRules()), $ours));

        $this->assertSame($expected, $handed);
    }

    public function test_a_rule_whose_plugin_cannot_be_made_has_failed_its_fault_recorded(): void
    {
        $plugin = $this->enable($this->placeRule());
        $this->script->misbehave($plugin->name(), 'make', 'throw');

        $rules = self::names($this->app->make(PluginRegistry::class)->accessRules());
        $verdict = $this->rule($plugin)->check($this->request(), IntegrationSettings::DEFAULT_ACCESS_RULES_SECONDS);

        $this->assertContains($plugin->name(), $rules, 'A rule that cannot be made is never left out.');
        $this->assertTrue($verdict->isFailed());
        $faults = DB::table('plugin_faults')->where('plugin_id', $plugin->recordId)->get(['public_id', 'type', 'action'])->all();
        $this->assertCount(1, $faults);
        $this->assertSame(['threw', 'accessRule.make'], [$faults[0]->type, $faults[0]->action]);
        $lines = $this->failureLines($plugin);
        $this->assertCount(1, $lines);
        $this->assertSame($faults[0]->public_id, $lines[0]['context'][PluginFaults::LOGGED_FAULT_ID] ?? null);
    }

    public function test_a_rule_is_handed_its_request_and_its_verdict_passes_through(): void
    {
        $plugin = $this->enable($this->placeRule());
        $this->script->respondToAccess($plugin->name(), static fn (AccessRuleRequest $request): AccessRuleVerdict => $request->placeType === HardwareLocationType::Tool ? AccessRuleVerdict::deny('twoPeopleNeeded', 'Nobody else is at the tool.') : AccessRuleVerdict::allow());
        $request = $this->request();

        $denied = $this->rule($plugin)->check($request, IntegrationSettings::DEFAULT_ACCESS_RULES_SECONDS);
        $allowed = $this->rule($plugin)->check(new AccessRuleRequest($request->personId, HardwareLocationType::Area, 'someArea', [], $request->at, null), IntegrationSettings::DEFAULT_ACCESS_RULES_SECONDS);

        $this->assertSame(AccessRuleDecision::Deny, $denied->outcome);
        $this->assertSame('twoPeopleNeeded', $denied->code);
        $this->assertSame('Nobody else is at the tool.', $denied->words);
        $this->assertSame(AccessRuleDecision::Allow, $allowed->outcome);
        $this->assertSame($request, $this->script->accessRequests[$plugin->name()][0] ?? null);
        $this->assertSame([], DB::table('plugin_faults')->where('plugin_id', $plugin->recordId)->pluck('type')->all());
        $this->assertFalse($this->log->has('error', 'An access rule failed and counts as a denial'));
    }

    public function test_a_rule_that_throws_has_failed_its_fault_recorded_and_logged_by_its_class_alone(): void
    {
        $plugin = $this->enable($this->placeRule());
        $this->script->misbehave($plugin->name(), 'check', 'throw');

        $verdict = $this->rule($plugin)->check($this->request(), IntegrationSettings::DEFAULT_ACCESS_RULES_SECONDS);

        $this->assertFailed($plugin, $verdict, 'threw', 'RuntimeException');
        $this->assertSame(['It threw RuntimeException.'], DB::table('plugin_faults')->where('plugin_id', $plugin->recordId)->pluck('summary')->all());
        $faultLines = array_values(array_filter($this->log->entries(), static fn (array $entry): bool => $entry['message'] === 'Plugin fault'));
        $otherLines = array_values(array_filter($this->log->entries(), static fn (array $entry): bool => $entry['message'] !== 'Plugin fault'));
        $this->assertStringContainsString('RuntimeException: The scripted plugin was told to throw.', (string) json_encode(array_column(array_column($faultLines, 'context'), 'detail')), 'What it threw is the detail of its fault\'s line.');
        $this->assertStringNotContainsString('told to throw', (string) json_encode($otherLines), 'What it threw is written in no other line.');
    }

    public function test_a_rule_that_takes_longer_than_a_call_may_has_failed(): void
    {
        $plugin = $this->enable($this->placeRule());
        $this->script->misbehave($plugin->name(), 'check', 'slow');

        $verdict = $this->rule($plugin)->check($this->request(), IntegrationSettings::DEFAULT_ACCESS_RULES_SECONDS);

        $this->assertFailed($plugin, $verdict, 'timedOut', null);
    }

    public function test_a_rule_that_answers_something_that_is_not_a_verdict_has_failed(): void
    {
        $plugin = $this->enable($this->placeRule());
        $this->script->respondToAccess($plugin->name(), static fn (): string => 'allow');

        $verdict = $this->rule($plugin)->check($this->request(), IntegrationSettings::DEFAULT_ACCESS_RULES_SECONDS);

        $this->assertFailed($plugin, $verdict, 'nonsense', \TypeError::class);
    }

    public function test_a_rule_that_denies_with_a_malformed_code_or_words_has_failed(): void
    {
        $badCode = $this->enable($this->placeRule());
        $longWords = $this->enable($this->placeRule());
        $brokenWords = $this->enable($this->placeRule());
        $this->script->respondToAccess($brokenWords->name(), static fn (): AccessRuleVerdict => AccessRuleVerdict::deny('twoPeopleNeeded', "Two are needed.\nAsk at the desk."));
        $this->script->respondToAccess($badCode->name(), static fn (): AccessRuleVerdict => AccessRuleVerdict::deny('2 people', 'Two are needed.'));
        $this->script->respondToAccess($longWords->name(), static fn (): AccessRuleVerdict => AccessRuleVerdict::deny('twoPeopleNeeded', str_repeat('x', AccessRuleVerdict::WORDS_MAX_LENGTH + 1)));

        $this->assertFailed($badCode, $this->rule($badCode)->check($this->request(), IntegrationSettings::DEFAULT_ACCESS_RULES_SECONDS), 'nonsense', 'App\\Contracts\\Capabilities\\PluginNonsense');
        $this->assertFailed($longWords, $this->rule($longWords)->check($this->request(), IntegrationSettings::DEFAULT_ACCESS_RULES_SECONDS), 'nonsense', 'App\\Contracts\\Capabilities\\PluginNonsense');
        $this->assertFailed($brokenWords, $this->rule($brokenWords)->check($this->request(), IntegrationSettings::DEFAULT_ACCESS_RULES_SECONDS), 'nonsense', 'App\\Contracts\\Capabilities\\PluginNonsense');
    }

    public function test_a_rule_that_leaves_a_transaction_open_or_closes_one_has_failed_and_the_level_is_put_back(): void
    {
        $opens = $this->enable($this->placeRule());
        $closes = $this->enable($this->placeRule());
        $this->script->respondToAccess($opens->name(), static function (): AccessRuleVerdict {
            DB::beginTransaction();

            return AccessRuleVerdict::allow();
        });
        $this->script->respondToAccess($closes->name(), static function (): AccessRuleVerdict {
            DB::commit();

            return AccessRuleVerdict::allow();
        });

        $opened = DB::transaction(fn (): array => [$this->rule($opens)->check($this->request(), IntegrationSettings::DEFAULT_ACCESS_RULES_SECONDS), DB::transactionLevel()]);
        $closed = DB::transaction(fn (): array => [$this->rule($closes)->check($this->request(), IntegrationSettings::DEFAULT_ACCESS_RULES_SECONDS), DB::transactionLevel()]);

        $this->assertFailed($opens, $opened[0], 'nonsense', null);
        $this->assertSame(1, $opened[1], 'The caller is back at its own level.');
        $this->assertFailed($closes, $closed[0], 'nonsense', null);
        $this->assertSame(1, $closed[1]);
        $this->assertSame(0, DB::transactionLevel());
    }

    public function test_a_rule_that_answers_failed_itself_has_failed_with_the_cores_words(): void
    {
        $plugin = $this->enable($this->placeRule());
        $this->script->respondToAccess($plugin->name(), static fn (): AccessRuleVerdict => AccessRuleVerdict::failed('A rule saying it failed.'));

        $verdict = $this->rule($plugin)->check($this->request(), IntegrationSettings::DEFAULT_ACCESS_RULES_SECONDS);

        $this->assertFailed($plugin, $verdict, 'nonsense', null);
        $this->assertSame("The access rule of the {$plugin->name()} plugin failed, so it counts as a denial.", $verdict->words);
    }

    public function test_a_rule_that_writes_inside_a_callers_transaction_is_refused_the_write_and_has_failed(): void
    {
        $plugin = $this->enable($this->placeRule());
        $this->script->respondToAccess($plugin->name(), static function (AccessRuleRequest $request, PluginStore $store): AccessRuleVerdict {
            $store->put('lastPerson', $request->personId);

            return AccessRuleVerdict::allow();
        });

        $inside = $this->asPerson(fn (): AccessRuleVerdict => DB::transaction(fn (): AccessRuleVerdict => $this->rule($plugin)->check($this->request(), IntegrationSettings::DEFAULT_ACCESS_RULES_SECONDS)));

        $this->assertTrue($inside->isFailed(), 'Its write was refused, so it did not answer.');
        $this->assertSame(0, DB::table('plugin_store_entries')->where('plugin_id', $plugin->recordId)->count(), 'The write to its own store was not kept.');
        $this->assertSame(0, DB::transactionLevel());
    }

    public function test_a_rule_asked_with_no_callers_transaction_is_refused_every_write_and_has_failed_whatever_it_commits(): void
    {
        $writes = $this->enable($this->placeRule());
        $commitsOut = $this->enable($this->placeRule());
        $hidesRefusal = $this->enable($this->placeRule());
        $this->script->respondToAccess($writes->name(), static function (AccessRuleRequest $request, PluginStore $store): AccessRuleVerdict {
            $store->put('lastPerson', $request->personId);

            return AccessRuleVerdict::allow();
        });
        $this->script->respondToAccess($commitsOut->name(), static function (AccessRuleRequest $request, PluginStore $store): AccessRuleVerdict {
            while (DB::transactionLevel() > 0) {
                DB::commit();
            }
            $store->put('lastPerson', $request->personId);

            return AccessRuleVerdict::allow();
        });
        $this->script->respondToAccess($hidesRefusal->name(), static function (AccessRuleRequest $request, PluginStore $store): AccessRuleVerdict {
            try {
                $store->put('lastPerson', $request->personId);
            } catch (\Throwable) {
                // It swallows the refusal and allows all the same.
            }

            return AccessRuleVerdict::allow();
        });

        $verdicts = [];
        foreach ([$writes, $commitsOut, $hidesRefusal] as $plugin) {
            $verdicts[] = $this->asPerson(fn (): AccessRuleVerdict => $this->rule($plugin)->check($this->request(), IntegrationSettings::DEFAULT_ACCESS_RULES_SECONDS));
        }

        foreach ([$writes, $commitsOut, $hidesRefusal] as $index => $plugin) {
            $this->assertTrue($verdicts[$index]->isFailed(), "The rule of {$plugin->name()} has failed.");
            $this->assertSame(0, DB::table('plugin_store_entries')->where('plugin_id', $plugin->recordId)->count(), 'Nothing it wrote was kept.');
            $this->assertCount(1, DB::table('plugin_faults')->where('plugin_id', $plugin->recordId)->get()->all(), 'Its fault is kept.');
        }
        $this->assertSame(0, DB::transactionLevel());
        $this->assertSame('off', DB::selectOne('SHOW default_transaction_read_only')->default_transaction_read_only, 'Nothing is left read only for what follows.');
        $this->assertSame('off', DB::selectOne('SHOW transaction_read_only')->transaction_read_only);
    }

    public function test_a_rule_that_commits_out_and_opens_its_own_back_up_has_failed_and_leaves_the_connection_writable(): void
    {
        $plugin = $this->enable($this->placeRule());
        $this->script->respondToAccess($plugin->name(), static function (AccessRuleRequest $request, PluginStore $store): AccessRuleVerdict {
            $found = DB::transactionLevel();
            while (DB::transactionLevel() > 0) {
                DB::commit();
            }
            try {
                $store->put('lastPerson', $request->personId);
            } catch (\Throwable) {
                // It swallows the refusal, then opens its own transactions back up to the level it was asked at.
            }
            while (DB::transactionLevel() < $found) {
                DB::beginTransaction();
            }

            return AccessRuleVerdict::allow();
        });

        $verdict = $this->asPerson(fn (): AccessRuleVerdict => $this->rule($plugin)->check($this->request(), IntegrationSettings::DEFAULT_ACCESS_RULES_SECONDS));
        // The next write is made in a transaction, where a refused write is not retried on a new session.
        DB::transaction(fn (): ?string => $this->app->make(PluginFaults::class)->record($plugin, RuleCalls::ACCESS_RULE_CHECK, PluginFaultType::Threw, 'A write after the call.'));

        $this->assertTrue($verdict->isFailed());
        $this->assertSame(0, DB::table('plugin_store_entries')->where('plugin_id', $plugin->recordId)->count(), 'Nothing it wrote was kept.');
        $this->assertCount(2, DB::table('plugin_faults')->where('plugin_id', $plugin->recordId)->get()->all(), 'Its fault, and the next write on the same connection, are kept.');
        $this->assertSame(0, DB::transactionLevel());
    }

    public function test_what_a_rules_constructor_writes_is_not_kept(): void
    {
        $plugin = $this->enable($this->placeRule());
        $this->script->whenMade($plugin->name(), static function (PluginStore $store): void {
            $store->put('madeAt', 'now');
        });

        $inside = $this->asPerson(fn (): AccessRuleVerdict => DB::transaction(fn (): AccessRuleVerdict => $this->rule($plugin)->check($this->request(), IntegrationSettings::DEFAULT_ACCESS_RULES_SECONDS)));
        $alone = $this->asPerson(fn (): AccessRuleVerdict => $this->rule($plugin)->check($this->request(), IntegrationSettings::DEFAULT_ACCESS_RULES_SECONDS));

        $this->assertTrue($inside->isFailed(), 'Made inside the caller\'s transaction, its write is refused, so it could not be made.');
        $this->assertTrue($alone->isFailed(), 'Made with no caller\'s transaction, the same.');
        $this->assertSame(0, DB::table('plugin_store_entries')->where('plugin_id', $plugin->recordId)->count());
    }

    public function test_a_failure_is_one_item_of_the_faults_task_list(): void
    {
        $plugin = $this->enable($this->placeRule());
        $this->script->misbehave($plugin->name(), 'check', 'throw');

        $this->rule($plugin)->check($this->request(), IntegrationSettings::DEFAULT_ACCESS_RULES_SECONDS);

        $faultId = DB::table('plugin_faults')->where('plugin_id', $plugin->recordId)->value('public_id');
        $errors = array_values(array_filter($this->log->entries(), static fn (array $entry): bool => $entry['level'] === 'error' && ($entry['context']['plugin'] ?? null) === $plugin->name()));
        $this->assertCount(2, $errors, 'The fault, and the rule\'s failure.');
        foreach ($errors as $error) {
            $this->assertSame($faultId, $error['context'][PluginFaults::LOGGED_FAULT_ID] ?? null, 'Each line names the one fault, so the list shows it once.');
        }
    }

    public function test_a_rules_fault_outlasts_the_rollback_of_the_callers_transaction(): void
    {
        $throws = $this->enable($this->placeRule());
        $saysFailed = $this->enable($this->placeRule());
        $this->script->misbehave($throws->name(), 'check', 'throw');
        $this->script->respondToAccess($saysFailed->name(), static fn (): AccessRuleVerdict => AccessRuleVerdict::failed('A rule saying it failed.'));

        DB::beginTransaction();
        $this->rule($throws)->check($this->request(), IntegrationSettings::DEFAULT_ACCESS_RULES_SECONDS);
        $this->rule($saysFailed)->check($this->request(), IntegrationSettings::DEFAULT_ACCESS_RULES_SECONDS);
        DB::rollBack();

        $this->assertSame(['threw'], DB::table('plugin_faults')->where('plugin_id', $throws->recordId)->pluck('type')->all(), 'The guard\'s fault is kept, once.');
        $this->assertSame(['nonsense'], DB::table('plugin_faults')->where('plugin_id', $saysFailed->recordId)->pluck('type')->all(), 'The fault the rules\' caller records is kept, once.');
    }

    public function test_the_answer_of_a_plugin_that_brings_only_a_rule_has_no_capability_and_lists_the_ability(): void
    {
        $plugin = $this->enable($this->placeRule(), PluginState::Off);
        [$adminId, $as] = $this->person([Permission::SystemPluginView, Permission::SystemPluginFaultView, Permission::SystemPluginSettingView]);
        $this->permissions->authorize($adminId, $plugin->id);

        $response = $this->callOperation('GET', '/api/v1/plugins/'.$plugin->id->value, headers: $as);

        $response->assertStatus(200)->assertJsonPath('name', $plugin->name())->assertJsonPath('capability', null)
            ->assertJsonPath('sections.0.settings.abilities', ['addsAccessRule'])
            ->assertJsonPath('sections.0.settings.interfaceVersion', null)
            ->assertJsonPath('sections.0.settings.accessRuleVersion', AccessRule::RULE_VERSION)
            ->assertJsonPath('sections.0.settings.fits', true);
    }

    /**
     * Assert a rule failed: the caller's failure, one fault of the check of the type, and one error line
     * that names the plugin and the class of what it threw.
     *
     * @param  InstalledPlugin  $plugin  The plugin.
     * @param  AccessRuleVerdict  $verdict  What its check was answered.
     * @param  string  $type  The type of its fault.
     * @param  ?string  $thrown  The class of what it threw; null where it threw nothing.
     */
    private function assertFailed(InstalledPlugin $plugin, AccessRuleVerdict $verdict, string $type, ?string $thrown): void
    {
        $this->assertTrue($verdict->isFailed());
        $this->assertSame(AccessRuleDecision::Failed, $verdict->outcome);
        $this->assertNull($verdict->code);
        $faults = DB::table('plugin_faults')->where('plugin_id', $plugin->recordId)->get(['type', 'action'])->all();
        $this->assertCount(1, $faults);
        $this->assertSame([$type, RuleCalls::ACCESS_RULE_CHECK], [$faults[0]->type, $faults[0]->action], (string) DB::table('plugin_faults')->where('plugin_id', $plugin->recordId)->value('summary'));
        $lines = $this->failureLines($plugin);
        $this->assertCount(1, $lines);
        $this->assertSame('error', $lines[0]['level']);
        $faultId = DB::table('plugin_faults')->where('plugin_id', $plugin->recordId)->value('public_id');
        $this->assertSame(['plugin' => $plugin->name(), 'fault' => $thrown, PluginFaults::LOGGED_FAULT_ID => $faultId], $lines[0]['context'], 'It names the fault it reports, so the list shows the failure once.');
    }

    /**
     * The lines that say a plugin's rule failed.
     *
     * @param  InstalledPlugin  $plugin  The plugin.
     * @return list<array{level: string, message: string, context: array<string, mixed>}>
     */
    private function failureLines(InstalledPlugin $plugin): array
    {
        return array_values(array_filter($this->log->entries(), static fn (array $entry): bool => $entry['message'] === 'An access rule failed and counts as a denial' && ($entry['context']['plugin'] ?? null) === $plugin->name()));
    }

    /**
     * Run as a person at a reader, as the core asks a rule.
     *
     * @template TResult
     *
     * @param  \Closure(): TResult  $call  The call.
     * @return TResult
     */
    private function asPerson(\Closure $call): mixed
    {
        return $this->app->make(ActorContext::class)->actingAs(FakeActorContext::person(), $call);
    }

    /**
     * The rule of a plugin, as the registry hands it out.
     *
     * @param  InstalledPlugin  $plugin  The plugin, which is on.
     */
    private function rule(InstalledPlugin $plugin): GuardedAccessRule
    {
        foreach ($this->app->make(PluginRegistry::class)->accessRules() as $rule) {
            if ($rule->plugin()->name() === $plugin->name()) {
                return $rule;
            }
        }
        $this->fail("The registry hands out no rule of {$plugin->name()}.");
    }

    /**
     * A request at a tool, now.
     */
    private function request(): AccessRuleRequest
    {
        $at = \DateTimeImmutable::createFromInterface($this->app->make(ClockInterface::class)->now())->setTimezone(new \DateTimeZone('UTC'));

        return new AccessRuleRequest($this->ids->next()->value, HardwareLocationType::Tool, $this->ids->next()->value, [$this->ids->next()->value], $at, AccessCredentialType::Badge);
    }

    /**
     * Place a plugin that brings only an access rule, the fake.
     *
     * @param  array<string, mixed>  $changes  What differs; a null leaves a field out.
     * @return string The plugin's name.
     */
    private function placeRule(array $changes = []): string
    {
        return $this->placePlugin([
            'capability' => null,
            'contractVersion' => null,
            'class' => FakeAccessRulePlugin::class,
            'abilities' => ['addsAccessRule'],
            'accessRuleVersion' => AccessRule::RULE_VERSION,
            'settings' => [],
            'leastAuthority' => null,
            'services' => [],
            'webhook' => null,
            ...$changes,
        ]);
    }

    /**
     * Place a challenge plugin that brings an access rule beside its capability.
     *
     * @param  array<string, mixed>  $changes  What differs; a null leaves a field out.
     * @return string The plugin's name.
     */
    private function placeChallengeWithRule(array $changes = []): string
    {
        return $this->placePlugin([
            'capability' => 'challengeInterface',
            'contractVersion' => ChallengeInterface::VERSION,
            'class' => ChallengeAndAccessRulePlugin::class,
            'abilities' => ['addsAccessRule'],
            'accessRuleVersion' => AccessRule::RULE_VERSION,
            'settings' => [],
            'leastAuthority' => null,
            'services' => [],
            'webhook' => null,
            ...$changes,
        ]);
    }

    /**
     * The names of the plugins of rules, in order.
     *
     * @param  list<GuardedAccessRule>  $rules  The rules.
     * @return list<string>
     */
    private static function names(array $rules): array
    {
        return array_map(static fn (GuardedAccessRule $rule): string => $rule->plugin()->name(), $rules);
    }
}
