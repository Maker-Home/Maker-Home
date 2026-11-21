<?php

declare(strict_types=1);

namespace App\Services\PaymentReports;

use App\Contracts\SettingsReader;
use App\Enums\Integrations\Capability;
use App\Enums\Integrations\PaymentAbility;
use App\Enums\Integrations\PluginState;
use App\Services\Integrations\PluginRegistry;
use App\Services\Payments\PaymentPluginUses;
use App\Support\Integrations\InstalledPlugin;
use App\Support\PaymentReports\PaymentReportsSettings;

/**
 * The check of the setting that names, for each import source, the payment plugin its payments are
 * refunded through (docs/design.md PAY-10, PAY-50, INT-15): each key the name of an installed import
 * source, and each value the id of a payment plugin that is on, fits and can refund a charge made
 * elsewhere. A source the setting does not name is not refunded here. The same answer is the save's check
 * and the line `mh plugins waiting` prints for a value already stored, and the payment settings page draws
 * each choice by it.
 */
final readonly class ImportedPaymentsPlugins
{
    /** The words of a value that names a payment plugin that cannot refund imported payments. */
    public const string CANNOT_REFUND = 'Only a payment plugin that is on and can refund charges made elsewhere can refund imported payments.';

    /** Why a plugin cannot be chosen that cannot refund a charge made elsewhere, as a page shows it. */
    public const string NO_REFUND_REASON = 'Can\'t refund charges made elsewhere.';

    /**
     * @param  PluginRegistry  $registry  The installed import sources and payment plugins.
     * @param  SettingsReader  $settings  The setting, as stored now.
     */
    public function __construct(
        private PluginRegistry $registry,
        private SettingsReader $settings,
    ) {}

    /**
     * The installed import sources, in name order.
     *
     * @return list<InstalledPlugin>
     */
    public function sources(): array
    {
        $sources = array_values(array_filter($this->registry->installed(), static fn (InstalledPlugin $plugin): bool => $plugin->manifest->capability === Capability::ImportSourceInterface));
        usort($sources, static fn (InstalledPlugin $one, InstalledPlugin $other): int => strcmp($one->name(), $other->name()));

        return $sources;
    }

    /**
     * What is wrong with a value of the setting, for the admin who sent it, or with one already stored.
     *
     * @param  string|int|bool|array<array-key, mixed>  $value  The value, as decoded.
     * @return ?string Null when it may be stored, or is stored and each source it names is still refunded.
     */
    public function problem(string|int|bool|array $value): ?string
    {
        if (! is_array($value) || ($value !== [] && array_is_list($value))) {
            return 'This setting names a payment plugin\'s id for each import source, by the source\'s name.';
        }
        $sources = array_map(static fn (InstalledPlugin $source): string => $source->name(), $this->sources());
        foreach ($value as $source => $pluginId) {
            if (! in_array((string) $source, $sources, true)) {
                return "No import source named {$source} is installed.";
            }
            $plugin = is_string($pluginId) ? $this->registry->find($pluginId) : null;
            if ($plugin === null || $plugin->manifest->capability !== Capability::PaymentInterface || self::refusalOf($plugin) !== null) {
                return self::CANNOT_REFUND;
            }
        }

        return null;
    }

    /**
     * Why a payment plugin cannot be chosen to refund imported payments, in a few words for the page; null
     * where it can.
     *
     * @param  InstalledPlugin  $plugin  A payment plugin, as installed now.
     */
    public static function refusalOf(InstalledPlugin $plugin): ?string
    {
        if ($plugin->state !== PluginState::InUse) {
            return PaymentPluginUses::OFF_REASON;
        }
        if ($plugin->fits() !== true) {
            return PaymentPluginUses::UNFIT_REASON;
        }
        if (! $plugin->can(PaymentAbility::RefundsChargesMadeElsewhere)) {
            return self::NO_REFUND_REASON;
        }

        return null;
    }

    /**
     * The names of the import sources the setting, as stored now, names a plugin for, read past the
     * process's snapshot: for the check of what depends on a plugin, made under the lock every writer of the
     * setting takes first.
     *
     * @param  InstalledPlugin  $plugin  The plugin.
     * @return list<string> In name order.
     */
    public function sourcesNaming(InstalledPlugin $plugin): array
    {
        $named = [];
        foreach ($this->settings->storedStructured(PaymentReportsSettings::IMPORTED_PAYMENTS_PLUGIN) as $source => $pluginId) {
            if ($pluginId === $plugin->id->value) {
                $named[] = (string) $source;
            }
        }
        sort($named, SORT_STRING);

        return $named;
    }

    /**
     * The payment plugin a value of the setting, as a read of it answered it, names for an import source;
     * null where it names none.
     *
     * @param  array<array-key, mixed>|\stdClass  $value  The value, as decoded.
     * @param  InstalledPlugin  $source  The import source.
     */
    public static function namedIn(array|\stdClass $value, InstalledPlugin $source): ?string
    {
        $named = ((array) $value)[$source->name()] ?? null;

        return is_string($named) ? $named : null;
    }
}
