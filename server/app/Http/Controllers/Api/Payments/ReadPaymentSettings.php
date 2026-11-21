<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Payments;

use App\Enums\Integrations\Capability;
use App\Enums\Integrations\PluginState;
use App\Enums\Payments\PaymentPluginUse;
use App\Http\Resources\Payments\PaymentsSettings;
use App\Http\Resources\Payments\PaymentsSettingsChoice;
use App\Http\Resources\Payments\PaymentsSettingsColumn;
use App\Http\Resources\Payments\PaymentsSettingsPlugin;
use App\Http\Resources\Payments\PaymentsSettingsSource;
use App\Http\Resources\Settings\Setting;
use App\Services\Integrations\PluginRegistry;
use App\Services\PaymentReports\ImportedPaymentsPlugins;
use App\Services\Payments\PaymentPluginUses;
use App\Services\Settings\SettingsStore;
use App\Support\Integrations\InstalledPlugin;
use App\Support\PaymentReports\PaymentReportsSettings;
use App\Support\Payments\PaymentsSettings as PaymentsSettingNames;
use App\Support\PublicId;
use App\Support\SettingDeclaration;
use App\Support\Settings\SettingView;

/**
 * Read the payment settings as their page draws them (docs/design.md PAY-4, PAY-10, ADM-18), in one call,
 * so the frontend works out nothing: the matrix of what each payment plugin that is on is used for, with
 * the reason a yes cannot be given where it cannot, and, for each import source, the payment plugin its
 * payments are refunded through and each that could be chosen. Each part comes with the setting it is saved
 * to, read from the table now, whose version tag a save sends in `If-Match`. It writes nothing.
 */
final readonly class ReadPaymentSettings
{
    /**
     * @param  SettingsStore  $store  The two settings, as stored now.
     * @param  PluginRegistry  $registry  The installed payment plugins.
     * @param  ImportedPaymentsPlugins  $imported  The import sources.
     */
    public function __construct(
        private SettingsStore $store,
        private PluginRegistry $registry,
        private ImportedPaymentsPlugins $imported,
    ) {}

    /**
     * The payment settings.
     */
    public function __invoke(): PaymentsSettings
    {
        $uses = $this->store->view($this->declared(PaymentsSettingNames::PLUGIN_USES));
        $imported = $this->store->view($this->declared(PaymentReportsSettings::IMPORTED_PAYMENTS_PLUGIN));
        $payments = array_values(array_filter($this->registry->installed(), static fn (InstalledPlugin $plugin): bool => $plugin->manifest->capability === Capability::PaymentInterface));
        usort($payments, static fn (InstalledPlugin $one, InstalledPlugin $other): int => strcmp($one->name(), $other->name()));
        $rows = [];
        foreach ($payments as $plugin) {
            if ($plugin->state === PluginState::InUse) {
                $rows[] = self::rowOf($plugin, self::valueOf($uses));
            }
        }
        $choices = array_map(static function (InstalledPlugin $plugin): PaymentsSettingsChoice {
            $reason = ImportedPaymentsPlugins::refusalOf($plugin);

            return new PaymentsSettingsChoice($plugin->id, $plugin->name(), $reason === null, $reason);
        }, $payments);
        $sources = array_map(static function (InstalledPlugin $source) use ($choices, $imported): PaymentsSettingsSource {
            $named = ImportedPaymentsPlugins::namedIn(self::valueOf($imported), $source);
            $id = $named === null ? null : PublicId::fromText($named);

            return new PaymentsSettingsSource($source->name(), $id instanceof PublicId ? $id : null, $choices);
        }, $this->imported->sources());

        return new PaymentsSettings(Setting::of($uses), $rows, Setting::of($imported), $sources);
    }

    /**
     * A row of the matrix.
     *
     * @param  InstalledPlugin  $plugin  A payment plugin that is on.
     * @param  array<array-key, mixed>|\stdClass  $matrix  The matrix, as read.
     */
    private static function rowOf(InstalledPlugin $plugin, array|\stdClass $matrix): PaymentsSettingsPlugin
    {
        $allowed = PaymentPluginUses::usesIn($matrix, $plugin);
        $column = static fn (PaymentPluginUse $use): PaymentsSettingsColumn => new PaymentsSettingsColumn(in_array($use, $allowed, true), PaymentPluginUses::refusalOf($plugin, $use));

        return new PaymentsSettingsPlugin(
            $plugin->id,
            $plugin->name(),
            $plugin->fits() === true,
            $plugin->unfit,
            $column(PaymentPluginUse::RecurringCharges),
            $column(PaymentPluginUse::SinglePayments),
            $column(PaymentPluginUse::AdminCharges),
        );
    }

    /**
     * A structured setting's value as read.
     *
     * @param  SettingView  $view  The setting.
     * @return array<array-key, mixed>|\stdClass
     */
    private static function valueOf(SettingView $view): array|\stdClass
    {
        return is_array($view->value) || $view->value instanceof \stdClass ? $view->value : [];
    }

    /**
     * A setting this page reads, which its part declares.
     *
     * @param  string  $name  The setting's name.
     *
     * @throws \LogicException When it is not declared.
     */
    private function declared(string $name): SettingDeclaration
    {
        return $this->store->declared($name) ?? throw new \LogicException("The setting {$name} is not declared.");
    }
}
