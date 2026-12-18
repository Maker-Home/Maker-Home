<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\People\PersonReferenceHolder;
use App\Models\CalendarFeeds\CalendarFeed;
use App\Services\Audit\AuditRecordNames;
use App\Services\CalendarFeeds\CalendarFeedCallers;
use App\Services\CalendarFeeds\CalendarFeedFiles;
use App\Services\CalendarFeeds\CalendarFeedReferenceHolder;
use App\Services\CalendarFeeds\CalendarFeeds;
use App\Support\CalendarFeeds\CalendarFeedUrls;
use App\Support\People\PersonReferenceHolders;
use Illuminate\Support\ServiceProvider;

/**
 * The calendar feeds part (docs/design.md EVT-14, API-23): the public feed of the sessions, and each person's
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
        $this->app->singleton(CalendarFeedUrls::class, static fn (): CalendarFeedUrls => new CalendarFeedUrls((string) config('app.url')));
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
        $recordNames = $this->app->make(AuditRecordNames::class);
        $recordNames->addThroughParent(CalendarFeed::class);
        $this->app->make(PersonReferenceHolders::class)->register(fn (): PersonReferenceHolder => $this->app->make(CalendarFeedReferenceHolder::class));
    }
}
