<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\People\PersonReferenceHolder;
use App\Services\CalendarFeeds\CalendarFeedCallers;
use App\Services\CalendarFeeds\CalendarFeedFiles;
use App\Services\CalendarFeeds\CalendarFeedReferenceHolder;
use App\Services\CalendarFeeds\CalendarFeeds;
use App\Support\CalendarFeeds\CalendarFeedAddresses;
use App\Support\People\PersonReferenceHolders;
use Illuminate\Support\ServiceProvider;

/**
 * The calendar feeds part (docs/design.md EVT-14, API-23): the public feed of the events, and each person's
 * private feed at a secret address.
 *
 * It gives the addresses the server's own address, and registers its holder of references to people, so a
 * merge deletes the merged person's feed.
 */
final class CalendarFeedsServiceProvider extends ServiceProvider
{
    /**
     * Give the addresses the server's own address.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->singleton(CalendarFeedAddresses::class, static fn (): CalendarFeedAddresses => new CalendarFeedAddresses((string) config('app.url')));
        $this->app->singleton(CalendarFeedCallers::class);
        $this->app->singleton(CalendarFeedFiles::class);
        $this->app->singleton(CalendarFeedReferenceHolder::class);
        $this->app->singleton(CalendarFeeds::class);
    }

    /**
     * Add the holder.
     */
    public function boot(): void
    {
        $this->app->make(PersonReferenceHolders::class)->register(fn (): PersonReferenceHolder => $this->app->make(CalendarFeedReferenceHolder::class));
    }
}
