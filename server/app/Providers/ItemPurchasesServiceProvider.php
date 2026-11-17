<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\Donations\DonationOffers;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Purchases\PurchaseType;
use App\Enums\SignIn\SinglePurposeLinkSubject;
use App\Enums\SignIn\SinglePurposeLinkType;
use App\Services\Items\DonationReceipts;
use App\Services\Items\DonationStopLinks;
use App\Services\Items\ItemDonationOffers;
use App\Services\Items\ItemPurchaseType;
use App\Support\Items\ItemPurchaseSettings;
use App\Support\Ledger\DueItem;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\Pricing\QuotableThings;
use App\Support\Pricing\QuoteAsk;
use App\Support\Purchases\PurchaseTypes;
use App\Support\Seams\SinglePurposeLinkTypes;
use App\Support\SettingDeclarations;
use App\Support\Settings\SettingChecks;
use App\Support\SignIn\LinkSubject;
use App\Support\SignIn\LinkSubjects;
use Illuminate\Http\Request;
use Illuminate\Support\ServiceProvider;

/**
 * Buying an item with a card entered, and donations (docs/design.md POR-20, PAY-18, SEC-32): an item as a
 * type of purchase, a donation toward an item added to another purchase, a donation item's price asked of
 * the price quote, the receipt of a donation, and the link that stops a monthly one.
 *
 * It fulfils the purchases part's seam {@see DonationOffers} with {@see ItemDonationOffers}, bound with
 * `singleton()`, so it stands over the default whichever service provider runs first. It adds the type of
 * purchase `item`, the quotable type `donation`, the records the link `stopDonation` is issued for and
 * whether it still works, the setting of how long a purchase of an item stays payable, and the notice
 * `donation.received`.
 */
final class ItemPurchasesServiceProvider extends ServiceProvider
{
    /**
     * Fulfil the seam of a donation added to a purchase.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->singleton(DonationOffers::class, ItemDonationOffers::class);
    }

    /**
     * Add the type of purchase, the quotable type and the link, and declare the setting and the notice.
     */
    public function boot(): void
    {
        $this->app->make(PurchaseTypes::class)->add(PurchaseType::Item, fn (): ItemPurchaseType => $this->app->make(ItemPurchaseType::class));
        $this->app->make(QuotableThings::class)->add(InvoiceLineType::Donation, fn (QuoteAsk $ask): ?DueItem => $this->app->make(ItemDonationOffers::class)->dueItem($ask));
        $this->app->make(LinkSubjects::class)->add(SinglePurposeLinkSubject::RecurringItem, fn (string $id): ?LinkSubject => $this->app->make(DonationStopLinks::class)->subject($id));
        $this->app->make(SinglePurposeLinkTypes::class)->own(SinglePurposeLinkType::StopDonation, fn (string $id): bool => $this->app->make(DonationStopLinks::class)->standsFor($id, $this->app->make(Request::class)));

        foreach (ItemPurchaseSettings::declarations() as $declaration) {
            $this->app->make(SettingDeclarations::class)->declare($declaration);
            $this->app->make(SettingChecks::class)->add($declaration->name, SettingChecks::atLeast(1));
        }
        $catalogue = $this->app->make(NotificationCatalogue::class);
        foreach (DonationReceipts::entries() as $entry) {
            $catalogue->declare($entry);
        }
    }
}
