<?php

declare(strict_types=1);

namespace App\Services\Checkouts;

use App\Contracts\SettingsReader;
use App\Enums\Integrations\Capability;
use App\Enums\Integrations\PaymentAbility;
use App\Enums\Integrations\PaymentPresentationKind;
use App\Enums\Integrations\PluginWork;
use App\Services\Integrations\PluginFolders;
use App\Services\Integrations\PluginRegistry;
use App\Support\Checkouts\CheckoutsSettings;
use App\Support\Integrations\InstalledPlugin;

/**
 * The payment plugins a checkout may be begun at (docs/design.md PAY-4, PAY-25, D137, INT-15; decisions
 * 23 and 25 of the plan): every installed payment plugin that fits and takes new work in its state, the
 * ones the setting names first in its order and the rest after them by name. A plugin that is closing or
 * history only takes no new checkout, as the registry decides by the work asked for. Whether one saves a
 * method is whether it charges a saved method later, which its manifest declares. The script of a plugin
 * that shows its own fields is read from its own folder, and is answered with its digest, so a frontend
 * serves it from its own origin and knows it is the one the server holds.
 */
final readonly class PaymentPluginOffers
{
    /** The digest a checkout script's integrity is written with. */
    public const string SCRIPT_DIGEST = 'sha384';

    /**
     * @param  PluginRegistry  $registry  The installed plugins.
     * @param  PluginFolders  $folders  The plugins' folders, for a checkout script.
     * @param  SettingsReader  $settings  The order.
     */
    public function __construct(
        private PluginRegistry $registry,
        private PluginFolders $folders,
        private SettingsReader $settings,
    ) {}

    /**
     * The payment plugins on offer now, in order.
     *
     * @return list<InstalledPlugin>
     */
    public function offered(): array
    {
        $byId = [];
        foreach ($this->registry->ofCapability(Capability::PaymentInterface, PluginWork::New) as $plugin) {
            if ($plugin->fits() === true && $plugin->manifest->presents !== null) {
                $byId[$plugin->id->value] = $plugin;
            }
        }
        uasort($byId, static fn (InstalledPlugin $one, InstalledPlugin $other): int => strcmp($one->name(), $other->name()));
        $ordered = [];
        foreach ($this->settings->structured(CheckoutsSettings::PLUGIN_ORDER) as $id) {
            if (is_string($id) && isset($byId[$id])) {
                $ordered[] = $byId[$id];
                unset($byId[$id]);
            }
        }

        return [...$ordered, ...array_values($byId)];
    }

    /**
     * A payment plugin on offer now, by its id; null for any other id.
     *
     * @param  string  $pluginId  Its public id.
     */
    public function offeredAs(string $pluginId): ?InstalledPlugin
    {
        foreach ($this->offered() as $plugin) {
            if ($plugin->id->value === $pluginId) {
                return $plugin;
            }
        }

        return null;
    }

    /**
     * Whether a plugin saves the method a payer enters, to be charged later.
     *
     * @param  InstalledPlugin  $plugin  The plugin.
     */
    public static function savesMethod(InstalledPlugin $plugin): bool
    {
        return $plugin->can(PaymentAbility::ChargesSavedMethod);
    }

    /**
     * The text of a plugin's own checkout script, for one on offer that shows its own fields; null for
     * one that sends the payer away, or whose script is not in its folder.
     *
     * @param  InstalledPlugin  $plugin  The plugin.
     */
    public function scriptOf(InstalledPlugin $plugin): ?string
    {
        $file = $plugin->manifest->checkoutScript;
        if ($plugin->manifest->presents !== PaymentPresentationKind::Fields || $file === null) {
            return null;
        }

        return $this->folders->fileText($plugin->name(), $file);
    }

    /**
     * The integrity value of a script's text, as a page writes it: the digest's name, a dash, and the
     * digest in base 64.
     *
     * @param  string  $script  The script's text.
     */
    public static function integrityOf(string $script): string
    {
        return self::SCRIPT_DIGEST.'-'.base64_encode(hash(self::SCRIPT_DIGEST, $script, true));
    }
}
