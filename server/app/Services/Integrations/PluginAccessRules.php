<?php

declare(strict_types=1);

namespace App\Services\Integrations;

use App\Contracts\Access\AccessRules;
use App\Contracts\Capabilities\AccessRuleRequest;
use App\Contracts\Capabilities\AccessRuleVerdict;
use App\Contracts\SettingsReader;
use App\Enums\Integrations\PluginFaultType;
use App\Enums\Integrations\PluginOwnAbility;
use App\Support\Access\RuleVerdict;
use App\Support\Integrations\IntegrationSettings;
use App\Support\Stubs\RuleCalls;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * The rules plugins add to the access decision, asked (docs/design.md ACC-2 step 8, INT-10, INT-11): each
 * rule the registry hands out ({@see PluginRegistry::accessRules()}), asked once, in its order, through its
 * guard, and answered with its plugin's name. A rule whose plugin cannot be made or does not fit answers
 * that it failed, as the registry hands it out, and is never left out.
 *
 * Where no plugin folder declares a rule, nothing is read and nothing asked, so a decision with no rule
 * costs what it cost before rules were asked.
 *
 * The rules of one request share one time: the setting `accessRulesSeconds` together, read only where a
 * plugin folder declares a rule, counted from the first rule asked on the clock the guard times each call
 * by. Each rule is given what is left of it, which also bounds each of its statements and its waits for a
 * lock ({@see RuleCalls::access()}). A rule that answers past it has failed, whatever it answered: its
 * fault is kept as one of time, and it is logged as any rule that failed is. A rule reached once the time
 * is spent is not asked and has failed too, logged by its plugin's name. Nothing in one process can stop a
 * call that waits on something outside the database, such as another machine: such a call is ended by the
 * request's own limit, and the reader that asked keeps its door shut once its own wait is over.
 */
final readonly class PluginAccessRules implements AccessRules
{
    /**
     * @param  PluginRegistry  $registry  The rules of the plugins that are on.
     * @param  PluginFolders  $folders  Whether any plugin folder declares a rule.
     * @param  ClockInterface  $clock  Times the rules.
     * @param  PluginFaults  $faults  Keeps the fault of a rule past its time.
     * @param  LoggerInterface  $log  The log.
     * @param  SettingsReader  $settings  The time the rules of one request share.
     */
    public function __construct(
        private PluginRegistry $registry,
        private PluginFolders $folders,
        private ClockInterface $clock,
        private PluginFaults $faults,
        private LoggerInterface $log,
        private SettingsReader $settings,
    ) {}

    /**
     * Each rule's answer for one request, in the order of the plugins' names.
     *
     * @param  AccessRuleRequest  $request  Who, where, when and by what.
     * @return list<RuleVerdict>
     */
    #[\Override]
    public function listVerdicts(AccessRuleRequest $request): array
    {
        if (! $this->hasRules()) {
            return [];
        }
        $limit = max(1, $this->settings->integer(IntegrationSettings::ACCESS_RULES_SECONDS));
        $verdicts = [];
        $started = null;
        foreach ($this->registry->accessRules() as $rule) {
            $plugin = $rule->plugin();
            $started ??= $this->seconds();
            $left = $limit - ($this->seconds() - $started);
            if ($left <= 0) {
                $this->log->warning('An access rule was not asked, since the rules of the check had run out of time, and counts as a denial', ['plugin' => $plugin->name()]);
                $verdicts[] = new RuleVerdict($plugin->name(), AccessRuleVerdict::failed("The access rule of the {$plugin->name()} plugin was not asked in time, so it counts as a denial."));

                continue;
            }
            $verdict = $rule->check($request, $left);
            $spent = $this->seconds() - $started;
            if ($spent > $limit && ! $verdict->isFailed()) {
                $faultId = $this->faults->record($plugin, RuleCalls::ACCESS_RULE_CHECK, PluginFaultType::TimedOut, sprintf('It answered %.1f seconds after the rules of the check began, past the %d they may take together.', $spent, $limit));
                $this->log->error('An access rule failed and counts as a denial', ['plugin' => $plugin->name(), 'fault' => null, ...($faultId === null ? [] : [PluginFaults::LOGGED_FAULT_ID => $faultId])]);
                $verdict = AccessRuleVerdict::failed("The access rule of the {$plugin->name()} plugin answered too late, so it counts as a denial.");
            }
            $verdicts[] = new RuleVerdict($plugin->name(), $verdict);
        }

        return $verdicts;
    }

    /**
     * Whether any plugin folder declares a rule, read from the folders alone, with no statement. A plugin
     * that declares one and is off is asked nothing by {@see listVerdicts()}.
     */
    #[\Override]
    public function hasRules(): bool
    {
        foreach ($this->folders->found() as $found) {
            if ($found->manifest->declares(PluginOwnAbility::AddsAccessRule)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The clock's moment, in seconds.
     */
    private function seconds(): float
    {
        return (float) $this->clock->now()->format('U.u');
    }
}
