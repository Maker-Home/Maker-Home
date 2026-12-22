<?php

declare(strict_types=1);

namespace App\Providers;

use App\Enums\Purchases\PurchaseType;
use App\Enums\SettingGroup;
use App\Listeners\Joining\InviteToChatAtJoining;
use App\Models\Joining\MembershipPurchase;
use App\Services\Audit\AuditRecordNames;
use App\Services\Joining\ChatInvitations;
use App\Services\Joining\JoiningNotices;
use App\Services\Joining\MembershipJoins;
use App\Services\Joining\MembershipPurchaseType;
use App\Support\Hooks\HookListeners;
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
 * It adds the membership's class to the registry of purchase types, declares its settings and the notices
 * a membership's start sends, and listens for a membership's start to invite the new member to chat
 * (SLK-3).
 */
final class JoiningServiceProvider extends ServiceProvider
{
    /**
     * Bind each of the part's stateless services once.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->singleton(ChatInvitations::class);
        $this->app->singleton(MembershipJoins::class);
        $this->app->singleton(MembershipPurchaseType::class);
    }

    /**
     * Add the type, declare the settings and the notices, and listen for a membership's start.
     */
    public function boot(): void
    {
        $recordNames = $this->app->make(AuditRecordNames::class);
        $recordNames->addThroughParent(MembershipPurchase::class);
        $this->app->make(PurchaseTypes::class)->add(PurchaseType::Membership, fn (): MembershipPurchaseType => $this->app->make(MembershipPurchaseType::class));

        foreach (JoiningSettings::declarations() as $declaration) {
            $this->app->make(SettingDeclarations::class)->declare($declaration, SettingGroup::OpsSettings);
            $this->app->make(SettingChecks::class)->add($declaration->name, SettingChecks::atLeast(1));
        }

        $catalogue = $this->app->make(NotificationCatalogue::class);
        foreach (JoiningNotices::entries() as $entry) {
            $catalogue->declare($entry);
        }

        $this->app->make(HookListeners::class)->listen(InviteToChatAtJoining::HOOK, InviteToChatAtJoining::class);
    }
}
