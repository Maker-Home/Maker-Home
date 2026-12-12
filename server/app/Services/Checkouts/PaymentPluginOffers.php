<?php

declare(strict_types=1);

namespace App\Services\Checkouts;

use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\Capability;
use App\Enums\Integrations\PaymentAbility;
use App\Enums\Integrations\PaymentPresentationType;
use App\Enums\Payments\PaymentPluginUse;
use App\Services\Integrations\PluginFolders;
use App\Services\Integrations\PluginRegistry;
use App\Services\Payments\PaymentPluginUses;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Refusal;

/**
 * The payment plugins a checkout may be begun at (docs/design.md PAY-4, PAY-25, D137, INT-15; decisions
 * 23 and 25 of the plan): those the payment settings give a yes for what the checkout is for
 * ({@see PaymentPluginUse::forCheckout()}), in that column's order, that fit and take payments at checkout.
 * A plugin the column does not name is not offered, and an empty column offers none. Whether one saves a
 * method is whether it charges a saved method later, which its manifest declares. The script of a plugin
 * that shows its own fields is read from its own folder, and is answered with its digest, so a frontend
 * serves it from its own origin and knows it is the one the server holds.
 */
final readonly class PaymentPluginOffers
{
    /** The digest a checkout script's integrity is written with. */
    public const string SCRIPT_DIGEST = 'sha384';

    /**
     * @param  PluginRegistry  $registry  The installed plugins, for the name of one refused.
     * @param  PluginFolders  $folders  The plugins' folders, for a checkout script.
     * @param  PaymentPluginUses  $uses  What each payment plugin is used for.
     */
    public function __construct(
        private PluginRegistry $registry,
        private PluginFolders $folders,
        private PaymentPluginUses $uses,
    ) {}

    /**
     * The payment plugins offered now for a use, in its column's order.
     *
     * @param  PaymentPluginUse  $use  What the checkout is for.
     * @return list<InstalledPlugin>
     */
    public function offered(PaymentPluginUse $use): array
    {
        return array_values(array_filter($this->uses->pluginsOf($use), static fn (InstalledPlugin $plugin): bool => $plugin->fits() === true && $plugin->manifest->presents !== null));
    }

    /**
     * A payment plugin offered now for a use, by its id; the refusal of a checkout at any other.
     *
     * @param  string  $pluginId  Its public id, as sent.
     * @param  PaymentPluginUse  $use  What the checkout is for.
     * @return InstalledPlugin|Refusal A refusal with code `pluginNotOffered`, in the customer's words for
     *                                 a customer's column and in the admin's for theirs.
     */
    public function offeredFor(string $pluginId, PaymentPluginUse $use): InstalledPlugin|Refusal
    {
        foreach ($this->offered($use) as $plugin) {
            if ($plugin->id->value === $pluginId) {
                return $plugin;
            }
        }

        return $this->notOffered($this->registry->find($pluginId), $use);
    }

    /**
     * The refusal of a checkout at a plugin that is not offered for its use (PAY-4): the customer is asked
     * to choose another way to pay, and an admin is told to allow it in the payment settings first. Where
     * the column the checkout asks offers nothing, as on a site whose payment settings are not filled in
     * yet, a customer is told that online payment is not set up, whatever the other column holds, and an
     * admin who named no payment plugin to allow one for it there.
     *
     * @param  ?InstalledPlugin  $plugin  The plugin; null for an id that names none.
     * @param  PaymentPluginUse  $use  What the checkout is for.
     */
    public function notOffered(?InstalledPlugin $plugin, PaymentPluginUse $use): Refusal
    {
        $named = $plugin !== null && $plugin->manifest->capability === Capability::PaymentInterface ? $plugin : null;
        $message = match (true) {
            $use === PaymentPluginUse::AdminCharges && $named !== null => "You can't take a payment at {$named->name()} for someone else. Allow it in Payment settings first.",
            $use === PaymentPluginUse::AdminCharges && $this->offered($use) === [] => "You can't take a payment for someone else yet. Allow a payment plugin for it in Payment settings first.",
            $use->isCustomers() && $this->offered($use) === [] => 'Online payment isn\'t set up yet.',
            default => 'This way to pay is not offered for this. Choose another.',
        };

        return new Refusal(
            RefusalCode::PluginNotOffered,
            $message,
            "The plugin has no yes for {$use->value} in the payment settings, or takes no checkout now: read listPaymentPlugins with use={$use->value}.",
            ['pluginId' => 'This is not a plugin offered for this.'],
        );
    }

    /**
     * A payment plugin offered now for any use, by its id; null for any other id.
     *
     * @param  string  $pluginId  Its public id.
     */
    public function offeredForAny(string $pluginId): ?InstalledPlugin
    {
        foreach (PaymentPluginUse::cases() as $use) {
            foreach ($this->offered($use) as $plugin) {
                if ($plugin->id->value === $pluginId) {
                    return $plugin;
                }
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
        return $plugin->can(PaymentAbility::ChargesPaymentMethods);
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
        if ($plugin->manifest->presents !== PaymentPresentationType::Fields || $file === null) {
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
