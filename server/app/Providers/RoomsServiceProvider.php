<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\EventGround\RoomBook;
use App\Contracts\PathRecordResolver;
use App\Contracts\Search\SearchSource;
use App\Enums\Catalogue\SearchGroup;
use App\Services\Rooms\RoomPathResolver;
use App\Services\Rooms\Rooms;
use App\Services\Rooms\RoomsSearchSource;
use App\Support\Api\PathRecords;
use App\Support\Search\SearchSources;
use Illuminate\Support\ServiceProvider;

/**
 * The rooms part (docs/design.md EVT-25): the rooms events are held in, each a name an admin enters.
 *
 * It fulfils the parts of events' book of rooms, {@see RoomBook}, with {@see Rooms}, and resolves the path
 * parameter `roomId`. No column of its table refers to a person, so it holds nothing a merge moves.
 */
final class RoomsServiceProvider extends ServiceProvider
{
    /**
     * Fulfil the book of rooms.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->singleton(RoomBook::class, Rooms::class);
    }

    /**
     * Register the part's path parameter, and offer the rooms to search.
     */
    public function boot(): void
    {
        $this->app->make(PathRecords::class)->register('roomId', fn (): PathRecordResolver => $this->app->make(RoomPathResolver::class));
        $this->app->make(SearchSources::class)->add(SearchGroup::Rooms, fn (): SearchSource => $this->app->make(RoomsSearchSource::class));
    }
}
