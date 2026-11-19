<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\NoShows\NoShows;
use App\Contracts\NoShows\RegistrationBlocks;
use App\Contracts\People\PersonReferenceHolder;
use App\Services\NoShows\NoShowLadder;
use App\Services\NoShows\NoShowNotices;
use App\Services\NoShows\NoShowReferenceHolder;
use App\Services\NoShows\NoShowsTable;
use App\Services\NoShows\RegistrationBlockReader;
use App\Support\NoShows\NoShowSettings;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\People\PersonReferenceHolders;
use App\Support\SettingDeclarations;
use App\Support\Settings\SettingChecks;
use Illuminate\Support\ServiceProvider;

/**
 * The no-show policy (docs/design.md EVT-21): the ladder of each person's no-shows, the block from
 * registering it calls for, which waits for an admin, and the notice of a no-show that counts.
 *
 * It fulfils the contracts of the no-shows and of the blocks that hold, declares and checks the policy's
 * settings, registers its holder of references to people for a merge, and declares its notice.
 */
final class NoShowsServiceProvider extends ServiceProvider
{
    /**
     * Fulfil the part's contracts.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->singleton(NoShowsTable::class);
        $this->app->singleton(NoShows::class, NoShowLadder::class);
        $this->app->singleton(RegistrationBlocks::class, RegistrationBlockReader::class);
    }

    /**
     * Declare the part's settings, holder and notice.
     */
    public function boot(): void
    {
        $settings = $this->app->make(SettingDeclarations::class);
        foreach (NoShowSettings::declarations() as $declaration) {
            $settings->declare($declaration);
        }
        $checks = $this->app->make(SettingChecks::class);
        $checks->add(NoShowSettings::WINDOW_DAYS, SettingChecks::atLeast(1));
        $checks->add(NoShowSettings::BLOCK_DAYS, NoShowSettings::blockDaysProblem(...));

        $this->app->make(PersonReferenceHolders::class)->register(fn (): PersonReferenceHolder => $this->app->make(NoShowReferenceHolder::class));

        $catalogue = $this->app->make(NotificationCatalogue::class);
        foreach (NoShowNotices::entries() as $entry) {
            $catalogue->declare($entry);
        }
    }
}
