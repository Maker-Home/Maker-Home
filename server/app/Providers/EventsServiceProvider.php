<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\EventGround\AreaBook;
use App\Contracts\PathRecordResolver;
use App\Contracts\Search\SearchSource;
use App\Enums\Catalogue\SearchGroup;
use App\Services\EventGround\EventAreas;
use App\Services\Events\EventPathResolver;
use App\Services\Events\EventsSearchSource;
use App\Support\Api\PathRecords;
use App\Support\Events\EventsSettings;
use App\Support\Events\SeatsTaken;
use App\Support\Search\SearchSources;
use App\Support\SettingDeclarations;
use App\Support\Settings\SettingChecks;
use Illuminate\Support\ServiceProvider;

/**
 * The events part and the calendar (docs/design.md section 11.1, EVT-25, EVT-26): events, their meetings,
 * age lines and categories, and the public calendar of them.
 *
 * It keeps the one registry of what takes an event's seats ({@see SeatsTaken}), to which the later slices
 * add their counters; reads the areas events are held in through {@see EventAreas}; declares the setting
 * at which seats stand as few; and resolves the path parameter `eventId`. No event names a person, so it
 * registers no holder of references to people.
 */
final class EventsServiceProvider extends ServiceProvider
{
    /**
     * Keep one registry of what takes a seat, and read the areas events are held in.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->singleton(SeatsTaken::class);
        $this->app->singleton(AreaBook::class, EventAreas::class);
    }

    /**
     * Declare the setting and the path parameter, and offer the events to search.
     */
    public function boot(): void
    {
        $settings = $this->app->make(SettingDeclarations::class);
        foreach (EventsSettings::declarations() as $declaration) {
            $settings->declare($declaration);
        }
        $this->app->make(SettingChecks::class)->add(EventsSettings::FEW_SEATS, SettingChecks::atLeast(1));

        $this->app->make(PathRecords::class)->register('eventId', fn (): PathRecordResolver => $this->app->make(EventPathResolver::class));
        $this->app->make(SearchSources::class)->add(SearchGroup::Events, fn (): SearchSource => $this->app->make(EventsSearchSource::class));
    }
}
