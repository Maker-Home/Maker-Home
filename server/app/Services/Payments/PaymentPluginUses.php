<?php

declare(strict_types=1);

namespace App\Services\Payments;

use App\Contracts\SettingsReader;
use App\Enums\Integrations\Capability;
use App\Enums\Integrations\PluginWork;
use App\Enums\Payments\PaymentPluginUse;
use App\Services\Integrations\PluginRegistry;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Payments\PaymentsSettings;

/**
 * The one decider of what each payment plugin is used for (docs/design.md PAY-4, PAY-49, PAY-50, ADM-18,
 * INT-15): the matrix of the payment settings, a yes or a no for each payment plugin in each of the three
 * columns ({@see PaymentPluginUse}). Nothing else reads the setting ({@see PaymentsSettings::PLUGIN_USES}).
 *
 * A plugin is on whatever its row says, and its row says nothing of its state: a plugin a column does not
 * name is not used for it, and an empty column uses none. Three uses are not in the matrix and never ask it:
 * the system's own renewal, charged where the member's method is saved (PAY-46), a refund, which goes back
 * through the company that took the payment (PAY-50), and the refund of an import source's payments, which
 * has its own setting (PAY-10).
 */
final readonly class PaymentPluginUses
{
    /** The words of a yes given to a plugin that is not on, or does not fit. */
    public const string NOT_ON = 'Only a payment plugin that is on can be given a yes.';

    /** The words of a yes in a customer column given to a plugin that takes no payment at checkout. */
    public const string NO_CHECKOUT = 'Only a payment plugin that takes payments at checkout can be offered to customers.';

    /** Why a yes in a customer column cannot be given a plugin that takes no payment at checkout, as a page shows it. */
    public const string NO_CHECKOUT_REASON = 'Can\'t take payments at checkout.';

    /** Why a yes cannot be given a plugin that is off, as a page shows it. */
    public const string OFF_REASON = 'Off. Enable it on its page first.';

    /** Why a yes cannot be given a plugin that does not fit, as a page shows it. */
    public const string UNFIT_REASON = 'Doesn\'t fit. See its page.';

    /**
     * @param  SettingsReader  $settings  The matrix.
     * @param  PluginRegistry  $registry  The payment plugins installed, and those handed out now.
     */
    public function __construct(
        private SettingsReader $settings,
        private PluginRegistry $registry,
    ) {}

    /**
     * The plugins with a yes for a use, in that column's order, among those the registry hands out for new
     * work now.
     *
     * @param  PaymentPluginUse  $use  The use.
     * @return list<InstalledPlugin>
     */
    public function pluginsOf(PaymentPluginUse $use): array
    {
        $handed = [];
        foreach ($this->registry->ofCapability(Capability::PaymentInterface, PluginWork::New) as $plugin) {
            $handed[$plugin->id->value] = $plugin;
        }
        $plugins = [];
        foreach (self::idsOf($this->settings->structured(PaymentsSettings::PLUGIN_USES), $use) as $id) {
            if (isset($handed[$id])) {
                $plugins[] = $handed[$id];
            }
        }

        return $plugins;
    }

    /**
     * Whether a plugin has a yes for a use.
     *
     * @param  InstalledPlugin  $plugin  The plugin.
     * @param  PaymentPluginUse  $use  The use.
     */
    public function allows(InstalledPlugin $plugin, PaymentPluginUse $use): bool
    {
        return in_array($plugin->id->value, self::idsOf($this->settings->structured(PaymentsSettings::PLUGIN_USES), $use), true);
    }

    /**
     * The uses a plugin has a yes for as the matrix is stored now, read past the process's snapshot: for
     * the check of what depends on a plugin, made under the lock every writer of the matrix takes first.
     *
     * @param  InstalledPlugin  $plugin  The plugin.
     * @return list<PaymentPluginUse> In the columns' order.
     */
    public function storedUsesOf(InstalledPlugin $plugin): array
    {
        return self::usesIn($this->settings->storedStructured(PaymentsSettings::PLUGIN_USES), $plugin);
    }

    /**
     * The uses a plugin has a yes for in a value of the matrix, as a read of the setting answered it.
     *
     * @param  array<array-key, mixed>|\stdClass  $matrix  The value, as decoded.
     * @param  InstalledPlugin  $plugin  The plugin.
     * @return list<PaymentPluginUse> In the columns' order.
     */
    public static function usesIn(array|\stdClass $matrix, InstalledPlugin $plugin): array
    {
        $matrix = (array) $matrix;

        return array_values(array_filter(PaymentPluginUse::cases(), static fn (PaymentPluginUse $use): bool => in_array($plugin->id->value, self::idsOf($matrix, $use), true)));
    }

    /**
     * What is wrong with a value of the matrix, for the admin who sent it, or with one already stored, for
     * `mh plugins waiting`: it is exactly the three lists, each of distinct ids, each id an installed payment
     * plugin that is on and fits, and each id of a customer list one that takes payments at checkout.
     *
     * @param  string|int|bool|array<array-key, mixed>  $value  The value, as decoded.
     * @return ?string Null when it may be stored, or is stored and every yes it gives still holds.
     */
    public function problem(string|int|bool|array $value): ?string
    {
        $uses = array_map(static fn (PaymentPluginUse $use): string => $use->value, PaymentPluginUse::cases());
        $keys = is_array($value) ? array_map('strval', array_keys($value)) : [];
        if (! is_array($value) || ($value !== [] && array_is_list($value)) || count($keys) !== count($uses) || array_diff($uses, $keys) !== []) {
            return 'This setting is three lists of payment plugins\' ids: '.implode(', ', $uses).'.';
        }
        foreach (PaymentPluginUse::cases() as $use) {
            $ids = $value[$use->value];
            if (! is_array($ids) || ! array_is_list($ids) || array_filter($ids, is_string(...)) !== $ids) {
                return "The list {$use->value} is a list of payment plugins' ids.";
            }
            if (count(array_unique($ids)) !== count($ids)) {
                return "The list {$use->value} names each plugin once.";
            }
            foreach ($ids as $id) {
                $plugin = $this->registry->find($id);
                if ($plugin === null || $plugin->manifest->capability !== Capability::PaymentInterface) {
                    return self::NOT_ON;
                }
                $refused = self::refusalOf($plugin, $use);
                if ($refused !== null) {
                    return $refused === self::NO_CHECKOUT_REASON ? self::NO_CHECKOUT : self::NOT_ON;
                }
            }
        }

        return null;
    }

    /**
     * Why a payment plugin cannot be given a yes for a use, in a few words for the page; null where it can.
     *
     * @param  InstalledPlugin  $plugin  A payment plugin, as installed now.
     * @param  PaymentPluginUse  $use  The use.
     */
    public static function refusalOf(InstalledPlugin $plugin, PaymentPluginUse $use): ?string
    {
        if (! $plugin->state->isHanded()) {
            return self::OFF_REASON;
        }
        if ($plugin->fits() !== true) {
            return self::UNFIT_REASON;
        }
        if ($use->isCustomers() && $plugin->manifest->presents === null) {
            return self::NO_CHECKOUT_REASON;
        }

        return null;
    }

    /**
     * The ids one column of a matrix names, in its order; none for a value that is not one.
     *
     * @param  array<array-key, mixed>  $matrix  The matrix, as decoded.
     * @param  PaymentPluginUse  $use  The column.
     * @return list<string>
     */
    private static function idsOf(array $matrix, PaymentPluginUse $use): array
    {
        $ids = $matrix[$use->value] ?? [];

        return is_array($ids) ? array_values(array_filter($ids, is_string(...))) : [];
    }
}
