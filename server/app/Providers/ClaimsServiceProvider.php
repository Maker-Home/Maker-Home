<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\People\PersonReferenceHolder;
use App\Contracts\SignInPages\SetUpLinks;
use App\Services\Claims\ClaimNotices;
use App\Services\Claims\ClaimsReferenceHolder;
use App\Services\SignInPages\QueuedSetUpLinks;
use App\Support\Claims\ClaimsSettings;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\People\PersonReferenceHolders;
use App\Support\SettingDeclarations;
use App\Support\Settings\SettingChecks;
use Illuminate\Support\ServiceProvider;

/**
 * The claims part (docs/design.md MIG-4, MIG-25, W-72, NTF-9, MEM-4): invitations to claim a record the
 * move brought, and the set-up links a new person is sent.
 *
 * It binds {@see SetUpLinks}, the contract by which joining and a family plan's addition send a new
 * person their set-up link, to the sign-in pages' queued sender. It declares its settings with their
 * checks and its notice of a claimed record, and registers its holder of references to people for a
 * merge. The claim's pages and links are the sign-in pages' own.
 */
final class ClaimsServiceProvider extends ServiceProvider
{
    /**
     * Bind the set-up links.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->singleton(SetUpLinks::class, QueuedSetUpLinks::class);
    }

    /**
     * Declare what the part adds.
     */
    public function boot(): void
    {
        $settings = $this->app->make(SettingDeclarations::class);
        foreach (ClaimsSettings::declarations() as $declaration) {
            $settings->declare($declaration);
        }
        $checks = $this->app->make(SettingChecks::class);
        foreach (ClaimsSettings::checks() as $name => $check) {
            $checks->add($name, $check);
        }

        $catalogue = $this->app->make(NotificationCatalogue::class);
        foreach (ClaimNotices::entries() as $entry) {
            $catalogue->declare($entry);
        }

        $this->app->make(PersonReferenceHolders::class)->register(fn (): PersonReferenceHolder => $this->app->make(ClaimsReferenceHolder::class));
    }
}
