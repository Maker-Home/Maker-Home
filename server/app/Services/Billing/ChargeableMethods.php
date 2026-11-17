<?php

declare(strict_types=1);

namespace App\Services\Billing;

use App\Enums\Integrations\PluginState;
use App\Enums\Integrations\PluginWork;
use App\Models\Payments\PaymentMethod;
use App\Models\People\Person;
use App\Services\Integrations\PluginRegistry;
use App\Services\Payments\PaymentMethods;
use App\Support\Integrations\InstalledPlugin;
use Illuminate\Database\Eloquent\Builder;

/**
 * Whether a payer's saved method can be charged now (docs/design.md PAY-20, PAY-49, R669): its payment
 * company's plugin is installed, fits and takes ongoing work, as the billing schedule asks before it
 * charges one, so a plugin that is closing still charges what it keeps. It answers that for one payer, and
 * as a query of the people with such a method, read in a fixed number of statements whatever the number
 * of people. It reads and writes nothing else.
 */
final readonly class ChargeableMethods
{
    /**
     * @param  PaymentMethods  $methods  Each payer's saved method and its plugin.
     * @param  PluginRegistry  $registry  The plugins installed.
     */
    public function __construct(
        private PaymentMethods $methods,
        private PluginRegistry $registry,
    ) {}

    /**
     * Whether a payer holds a saved method that can be charged now.
     *
     * @param  Person  $payer  The payer.
     */
    public function holdsOne(Person $payer): bool
    {
        $method = $this->methods->savedFor($payer);
        $plugin = $method === null ? null : $this->methods->pluginOf($method);

        return $plugin !== null && self::charges($plugin);
    }

    /**
     * Whether a payer known by their id is on file and holds no saved method that can be charged now.
     *
     * @param  string  $payerId  The payer's public id.
     */
    public function lacksOne(string $payerId): bool
    {
        $payer = Person::query()->where('public_id', $payerId)->first();

        return $payer !== null && ! $this->holdsOne($payer);
    }

    /**
     * The row keys of the people whose saved method can be charged now, as a query to filter by.
     *
     * @return Builder<PaymentMethod>
     */
    public function holders(): Builder
    {
        return $this->savedAt(array_values(array_filter($this->registry->installed(), self::charges(...))));
    }

    /**
     * The row keys of the people whose saved method is kept by a payment company whose plugin is closing,
     * as a query to filter by.
     *
     * @return Builder<PaymentMethod>
     */
    public function holdersAtClosing(): Builder
    {
        return $this->savedAt(array_values(array_filter($this->registry->installed(), static fn (InstalledPlugin $plugin): bool => $plugin->state === PluginState::Closing)));
    }

    /**
     * Whether a plugin charges the methods it keeps now.
     *
     * @param  InstalledPlugin  $plugin  The plugin.
     */
    private static function charges(InstalledPlugin $plugin): bool
    {
        return $plugin->fits() === true && PluginWork::Ongoing->allowedIn($plugin->state);
    }

    /**
     * The row keys of the people whose saved method is kept by one of some plugins.
     *
     * @param  list<InstalledPlugin>  $plugins  The plugins.
     * @return Builder<PaymentMethod>
     */
    private function savedAt(array $plugins): Builder
    {
        $keys = array_values(array_filter(array_map(static fn (InstalledPlugin $plugin): ?int => $plugin->recordId, $plugins), static fn (?int $key): bool => $key !== null));

        return PaymentMethod::query()->select('person_id')->whereNotNull('saved_at')->whereNull('ended_at')->whereIn('plugin_id', $keys);
    }
}
