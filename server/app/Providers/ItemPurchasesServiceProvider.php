<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\Donations\DonationOffers;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Purchases\PurchaseType;
use App\Enums\SettingGroup;
use App\Services\Items\DonationReceipts;
use App\Services\Items\ItemDonationOffers;
use App\Services\Items\ItemPurchaseType;
use App\Support\Items\ItemPurchaseSettings;
use App\Support\Ledger\DueItem;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\Pricing\QuotableThings;
use App\Support\Pricing\QuoteAsk;
use App\Support\Purchases\PurchaseTypes;
use App\Support\SettingDeclarations;
use App\Support\Settings\SettingChecks;
use Illuminate\Support\ServiceProvider;

/**
 * Buying an item with a card entered, and donations (POR-20, PAY-18): an item as a type of
 * purchase, a donation toward an item added to another purchase, a donation item's price asked of the price
 * quote, and the receipt of a donation.
 *
 * {@see ItemDonationOffers} fulfils the purchases part's {@see DonationOffers}, bound with `singleton()`,
 * so it stands over the default whichever service provider runs first. The setting is how long a
 * purchase of an item stays payable.
 */
final class ItemPurchasesServiceProvider extends ServiceProvider
{
    /**
     * Fulfil the contract of a donation added to a purchase.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->singleton(DonationOffers::class, ItemDonationOffers::class);
    }

    /**
     * Declare the setting with its check, and join the registries the part takes part in.
     */
    public function boot(): void
    {
        $this->app->make(PurchaseTypes::class)->add(PurchaseType::Item, fn (): ItemPurchaseType => $this->app->make(ItemPurchaseType::class));
        $this->app->make(QuotableThings::class)->add(InvoiceLineType::Donation, fn (QuoteAsk $ask): ?DueItem => $this->app->make(ItemDonationOffers::class)->dueItem($ask));

        foreach (ItemPurchaseSettings::declarations() as $declaration) {
            $this->app->make(SettingDeclarations::class)->declare($declaration, SettingGroup::OpsSettings);
            $this->app->make(SettingChecks::class)->add($declaration->name, SettingChecks::atLeast(1));
        }
        $catalogue = $this->app->make(NotificationCatalogue::class);
        foreach (DonationReceipts::entries() as $entry) {
            $catalogue->declare($entry);
        }
    }
}
