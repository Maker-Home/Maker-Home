<?php

declare(strict_types=1);

namespace App\Services\Billing;

use App\Enums\Integrations\Capability;
use App\Enums\Integrations\PluginState;
use App\Enums\Payments\PaymentPluginUse;
use App\Models\Payments\PaymentMethod;
use App\Models\People\Person;
use App\Services\Integrations\PluginRegistry;
use App\Services\Payments\PaymentMethods;
use App\Services\Payments\PaymentPluginUses;
use App\Support\Integrations\InstalledPlugin;
use Illuminate\Database\Eloquent\Builder;

/**
 * Whether a payer's saved method can be charged now (docs/design.md PAY-20, PAY-46, PAY-49, R669): its
 * payment company's plugin is installed, fits and is on, as the billing schedule asks before it charges
 * one, whatever the payment settings offer at checkout. It answers that for one payer, and as a query of
 * the people with such a method, and of the people whose method is at a plugin no customer column offers, read in a fixed number of statements whatever the number
 * of people. It reads and writes nothing else.
 */
final readonly class ChargeableMethods
{
    /**
     * @param  PaymentMethods  $methods  Each payer's saved method and its plugin.
     * @param  PluginRegistry  $registry  The plugins installed.
     * @param  PaymentPluginUses  $uses  Which plugins the payment settings offer at checkout.
     */
    public function __construct(
        private PaymentMethods $methods,
        private PluginRegistry $registry,
        private PaymentPluginUses $uses,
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
     * The row keys of the people whose saved method is kept by a payment plugin that neither customer
     * column of the payment settings names, as a query to filter by: those who have not moved to a
     * payment company that is offered (PAY-49).
     *
     * @return Builder<PaymentMethod>
     */
    public function holdersNotOffered(): Builder
    {
        return $this->savedAt(array_values(array_filter(
            $this->registry->installed(),
            fn (InstalledPlugin $plugin): bool => $plugin->manifest->capability === Capability::PaymentInterface
                && ! $this->uses->allows($plugin, PaymentPluginUse::RecurringCharges)
                && ! $this->uses->allows($plugin, PaymentPluginUse::SinglePayments),
        )));
    }

    /**
     * Whether a plugin charges the methods it keeps now.
     *
     * @param  InstalledPlugin  $plugin  The plugin.
     */
    private static function charges(InstalledPlugin $plugin): bool
    {
        return $plugin->fits() === true && $plugin->state === PluginState::InUse;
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
