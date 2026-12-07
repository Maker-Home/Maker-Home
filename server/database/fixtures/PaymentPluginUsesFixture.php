<?php

declare(strict_types=1);

namespace Database\Fixtures;

use App\Enums\Integrations\Capability;
use App\Enums\Integrations\PluginState;
use App\Enums\Payments\PaymentPluginUse;
use App\Services\Integrations\PluginAdministration;
use App\Services\Integrations\PluginRegistry;
use App\Services\Payments\PaymentPluginUses;
use App\Services\Settings\SettingsStore;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Payments\PaymentsSettings;
use App\Support\Refusal;
use App\Support\Settings\SettingView;
use Illuminate\Database\ConnectionInterface;

/**
 * A payment plugin given a yes in every column of the payment settings (docs/design.md PAY-4), for the
 * samples and the screens' fixtures that put the development payment plugin in use, through the one store
 * every setting is written by, with its check. The other plugins the matrix names keep their places, and a
 * plugin that has every yes already writes nothing, so a second load adds nothing. The browser stage's run
 * puts the development payment plugin in use with every yes before any spec ({@see development()}), as an
 * install's admin fills the matrix before anything is sold.
 *
 * The caller sets who is acting, as with {@see PersonFixture}.
 */
final readonly class PaymentPluginUsesFixture
{
    /** The development payment plugin, by its manifest's name. */
    public const string DEVELOPMENT_PLUGIN = 'SamplePayments';

    /**
     * @param  SettingsStore  $settings  Writes the matrix.
     * @param  PaymentPluginUses  $uses  What the plugin has a yes for already.
     * @param  PluginRegistry  $registry  The plugins the matrix names, of which one that can no longer take its yes is left out.
     * @param  ConnectionInterface  $database  The transaction the write runs in.
     * @param  PluginAdministration  $administration  Puts the development payment plugin in use.
     */
    public function __construct(
        private SettingsStore $settings,
        private PaymentPluginUses $uses,
        private PluginRegistry $registry,
        private ConnectionInterface $database,
        private PluginAdministration $administration,
    ) {}

    /**
     * Put the development payment plugin in use where it is not, and give it a yes in every column.
     *
     * @return bool Whether it is: false where it is not on this machine or cannot be put in use.
     *
     * @throws \LogicException When the matrix is not declared, or its check refuses the yes.
     */
    public function development(): bool
    {
        foreach ($this->registry->installed() as $plugin) {
            if ($plugin->manifest->capability !== Capability::PaymentInterface || $plugin->manifest->name !== self::DEVELOPMENT_PLUGIN) {
                continue;
            }
            $inUse = $plugin->state === PluginState::InUse ? $plugin : $this->database->transaction(fn (): InstalledPlugin|Refusal => $this->administration->changeState($plugin, PluginState::InUse));
            if (! $inUse instanceof InstalledPlugin) {
                return false;
            }
            $this->giveEveryYes($inUse);

            return true;
        }

        return false;
    }

    /**
     * Give a payment plugin that is on a yes in every column, after those the matrix names already that can
     * still take theirs.
     *
     * @param  InstalledPlugin  $plugin  The plugin, on and fitting.
     *
     * @throws \LogicException When the matrix is not declared, or its check refuses the yes.
     */
    public function giveEveryYes(InstalledPlugin $plugin): void
    {
        if (count($this->uses->storedUsesOf($plugin)) === count(PaymentPluginUse::cases())) {
            return;
        }
        $declaration = $this->settings->declared(PaymentsSettings::PLUGIN_USES) ?? throw new \LogicException('The payment settings\' matrix is not declared.');
        $set = $this->database->transaction(function () use ($declaration, $plugin): SettingView|Refusal {
            $stored = (array) $this->settings->storedValue($declaration);
            $value = [];
            foreach (PaymentPluginUse::cases() as $use) {
                $ids = is_array($stored[$use->value] ?? null) ? array_values(array_filter($stored[$use->value], fn (mixed $id): bool => is_string($id) && $this->canTake($id, $use))) : [];
                $value[$use->value] = in_array($plugin->id->value, $ids, true) ? $ids : [...$ids, $plugin->id->value];
            }

            return $this->settings->set($declaration, $value);
        });
        if ($set instanceof Refusal) {
            throw new \LogicException("The payment settings refused a yes for {$plugin->name()}: {$set->devMessage}");
        }
    }

    /**
     * Whether the plugin an id names can still take a yes for a use.
     *
     * @param  string  $id  The plugin's id, as the matrix holds it.
     * @param  PaymentPluginUse  $use  The use.
     */
    private function canTake(string $id, PaymentPluginUse $use): bool
    {
        $plugin = $this->registry->find($id);

        return $plugin !== null && $plugin->manifest->capability === Capability::PaymentInterface && PaymentPluginUses::refusalOf($plugin, $use) === null;
    }
}
