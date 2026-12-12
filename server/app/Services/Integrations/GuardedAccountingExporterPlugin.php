<?php

declare(strict_types=1);

namespace App\Services\Integrations;

use App\Contracts\Capabilities\AccountingBalance;
use App\Contracts\Capabilities\AccountingExporterInterface;
use App\Contracts\Capabilities\AccountingFeedEntry;
use App\Contracts\Capabilities\AccountingPosted;
use App\Contracts\Capabilities\AccountingRecord;
use App\Contracts\Capabilities\AccountingScope;
use App\Contracts\Capabilities\AccountingVoided;
use App\Contracts\Capabilities\SelfTestOutcome;
use App\Enums\Integrations\AccountingExporterAbility;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Refusal;

/**
 * An accounting exporter as the core is handed it (docs/design.md INT-11, PAY-15): every call goes through
 * the guard, and an optional call the plugin does not declare is never made. A post that answered after its
 * time is still passed on, since it says the books hold the object, which asking again would only find.
 */
final readonly class GuardedAccountingExporterPlugin implements AccountingExporterInterface
{
    /**
     * @param  PluginGuard  $guard  The boundary.
     * @param  InstalledPlugin  $plugin  Which plugin it is.
     * @param  AccountingExporterInterface  $inner  The plugin itself.
     */
    public function __construct(
        private PluginGuard $guard,
        private InstalledPlugin $plugin,
        private AccountingExporterInterface $inner,
    ) {}

    /**
     * The plugin's own test, guarded.
     */
    #[\Override]
    public function selfTest(): SelfTestOutcome|Refusal
    {
        return $this->guard->call($this->plugin, 'accountingExporterInterface.selfTest', fn (): SelfTestOutcome|Refusal => $this->inner->selfTest(), static fn (mixed $answer): bool => $answer instanceof SelfTestOutcome);
    }

    /**
     * Whose sales it posts, guarded: none where it faults.
     */
    #[\Override]
    public function scope(): AccountingScope
    {
        $scope = $this->guard->call($this->plugin, 'accountingExporterInterface.scope', fn (): AccountingScope => $this->inner->scope(), static fn (mixed $answer): bool => $answer instanceof AccountingScope);

        return $scope instanceof AccountingScope ? $scope : new AccountingScope;
    }

    /**
     * Post one record, guarded.
     *
     * @param  AccountingRecord  $record  The record.
     */
    #[\Override]
    public function post(AccountingRecord $record): AccountingPosted|Refusal
    {
        return $this->guard->call($this->plugin, 'accountingExporterInterface.post', fn (): AccountingPosted|Refusal => $this->inner->post($record), static fn (mixed $answer): bool => $answer instanceof AccountingPosted, keepLateAnswer: true);
    }

    /**
     * Whether an object is still in the books, guarded.
     *
     * @param  AccountingVoided  $posted  The object.
     */
    #[\Override]
    public function exists(AccountingVoided $posted): bool|Refusal
    {
        return $this->guard->call($this->plugin, 'accountingExporterInterface.exists', fn (): bool|Refusal => $this->inner->exists($posted), static fn (mixed $answer): bool => is_bool($answer));
    }

    /**
     * A company's own entries, guarded.
     *
     * @param  string  $paymentPlugin  The payment plugin's name.
     * @param  string  $from  The first day.
     * @param  string  $to  The last day.
     * @return list<AccountingFeedEntry>|Refusal
     *
     * @throws \LogicException When the plugin does not declare that it reconciles a feed.
     */
    #[\Override]
    public function listFeed(string $paymentPlugin, string $from, string $to): array|Refusal
    {
        $this->demand(AccountingExporterAbility::ReconcilesFeed);

        return $this->guard->call($this->plugin, 'accountingExporterInterface.listFeed', fn (): array|Refusal => $this->inner->listFeed($paymentPlugin, $from, $to), static fn (mixed $answer): bool => is_array($answer) && array_is_list($answer) && array_filter($answer, static fn (mixed $entry): bool => ! $entry instanceof AccountingFeedEntry) === []);
    }

    /**
     * The clearing accounts' balances, guarded.
     *
     * @return list<AccountingBalance>|Refusal
     *
     * @throws \LogicException When the plugin does not declare that it reports balances.
     */
    #[\Override]
    public function listBalances(): array|Refusal
    {
        $this->demand(AccountingExporterAbility::ReportsBalances);

        return $this->guard->call($this->plugin, 'accountingExporterInterface.listBalances', fn (): array|Refusal => $this->inner->listBalances(), static fn (mixed $answer): bool => is_array($answer) && array_is_list($answer) && array_filter($answer, static fn (mixed $balance): bool => ! $balance instanceof AccountingBalance) === []);
    }

    /**
     * Stop a call to an ability the plugin does not declare: the core asks before it relies on one.
     *
     * @param  AccountingExporterAbility  $ability  The ability.
     *
     * @throws \LogicException When it is not declared.
     */
    private function demand(AccountingExporterAbility $ability): void
    {
        if (! $this->plugin->can($ability)) {
            throw new \LogicException("The plugin {$this->plugin->name()} does not declare {$ability->value}; ask before relying on it.");
        }
    }
}
