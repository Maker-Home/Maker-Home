<?php

declare(strict_types=1);

namespace App\Providers;

use App\Enums\Purchases\PurchaseType;
use App\Services\Joining\JoiningNotices;
use App\Services\Joining\MembershipPurchaseType;
use App\Support\Joining\JoiningSettings;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\Purchases\PurchaseTypes;
use App\Support\SettingDeclarations;
use App\Support\Settings\SettingChecks;
use Illuminate\Support\ServiceProvider;

/**
 * The joining part (docs/design.md MEM-4, MEM-5, D224): a membership as a type of purchase, for a visitor
 * with no record and for a person on record who joins as themselves.
 *
 * It adds the membership's class to the registry of purchase types, and declares its settings and the two
 * notices a membership's start sends.
 */
final class JoiningServiceProvider extends ServiceProvider
{
    /**
     * Add the type, and declare the settings and the notices.
     */
    public function boot(): void
    {
        $this->app->make(PurchaseTypes::class)->add(PurchaseType::Membership, fn (): MembershipPurchaseType => $this->app->make(MembershipPurchaseType::class));

        foreach (JoiningSettings::declarations() as $declaration) {
            $this->app->make(SettingDeclarations::class)->declare($declaration);
            $this->app->make(SettingChecks::class)->add($declaration->name, SettingChecks::atLeast(1));
        }

        $catalogue = $this->app->make(NotificationCatalogue::class);
        foreach (JoiningNotices::entries() as $entry) {
            $catalogue->declare($entry);
        }
    }
}
