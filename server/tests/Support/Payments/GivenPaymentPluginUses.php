<?php

declare(strict_types=1);

namespace Tests\Support\Payments;

use App\Enums\Integrations\Capability;
use App\Enums\Payments\PaymentPluginUse;
use App\Services\Integrations\PluginRegistry;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Payments\PaymentsSettings;
use Tests\Support\StaticSettings;

/**
 * The payment settings' matrix as a test gives it (docs/design.md PAY-4), for every test base that enables
 * a payment plugin: a plugin put in use is given a yes in every column, after those named already, and one
 * wound down or switched off is taken out of each first, as an admin would, so the tests of other things
 * pay through it as before. A test of the matrix itself sets it as it needs.
 */
final readonly class GivenPaymentPluginUses
{
    /**
     * Give a plugin a yes in every column, or in those named, after the plugins each names already.
     *
     * @param  StaticSettings  $settings  The test's settings.
     * @param  InstalledPlugin  $plugin  The plugin.
     * @param  list<PaymentPluginUse>|null  $uses  The columns; null for all three.
     */
    public static function give(StaticSettings $settings, InstalledPlugin $plugin, ?array $uses = null): void
    {
        $matrix = self::matrixOf($settings);
        foreach ($uses ?? PaymentPluginUse::cases() as $use) {
            if (! in_array($plugin->id->value, $matrix[$use->value], true)) {
                $matrix[$use->value][] = $plugin->id->value;
            }
        }
        $settings->set(PaymentsSettings::PLUGIN_USES, $matrix);
    }

    /**
     * Give every payment plugin in use a yes in every column, for a run in a process of its own that reads
     * its settings from the declared defaults, as the test's own process gives its plugins theirs.
     *
     * @param  StaticSettings  $settings  The run's settings.
     * @param  PluginRegistry  $registry  The plugins the run reads.
     */
    public static function giveEveryPluginInUse(StaticSettings $settings, PluginRegistry $registry): void
    {
        foreach ($registry->ofCapability(Capability::PaymentInterface) as $plugin) {
            self::give($settings, $plugin);
        }
    }

    /**
     * Take a plugin out of every column, or out of those named.
     *
     * @param  StaticSettings  $settings  The test's settings.
     * @param  InstalledPlugin  $plugin  The plugin.
     * @param  list<PaymentPluginUse>|null  $uses  The columns; null for all three.
     */
    public static function remove(StaticSettings $settings, InstalledPlugin $plugin, ?array $uses = null): void
    {
        $matrix = self::matrixOf($settings);
        foreach ($uses ?? PaymentPluginUse::cases() as $use) {
            $matrix[$use->value] = array_values(array_filter($matrix[$use->value], static fn (string $id): bool => $id !== $plugin->id->value));
        }
        $settings->set(PaymentsSettings::PLUGIN_USES, $matrix);
    }

    /**
     * The matrix as the test's settings hold it, each column a list of ids.
     *
     * @param  StaticSettings  $settings  The test's settings.
     * @return array<string, list<string>>
     */
    private static function matrixOf(StaticSettings $settings): array
    {
        $given = $settings->has(PaymentsSettings::PLUGIN_USES) ? $settings->structured(PaymentsSettings::PLUGIN_USES) : [];
        $matrix = [];
        foreach (PaymentPluginUse::cases() as $use) {
            $ids = $given[$use->value] ?? [];
            $matrix[$use->value] = is_array($ids) ? array_values(array_filter($ids, is_string(...))) : [];
        }

        return $matrix;
    }
}
