<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\Events\ComingEventCounts;
use App\Contracts\Events\EventCategoryRepository;
use App\Contracts\PathRecordResolver;
use App\Contracts\PathRecordResource;
use App\Http\Controllers\Api\EventCategories\ListEventCategories;
use App\Http\Resources\EventCategories\EventCategoryHeading;
use App\Models\EventCategories\EventCategory;
use App\Services\Audit\AuditRecordNames;
use App\Services\EventCategories\EventCategories;
use App\Services\EventCategories\EventCategoryPathResolver;
use App\Support\Api\LockedRowResource;
use App\Support\Api\PathRecords;
use App\Support\Api\ReadPermission;
use Illuminate\Support\ServiceProvider;

/**
 * The categories of event part (docs/design.md EVT-29): the organization's own categories, each a name it
 * enters, which the calendar is filtered by.
 *
 * It fulfils the parts of events' book of categories, {@see EventCategoryRepository}, with
 * {@see EventCategories}, and resolves the path parameter `eventCategoryId`. No column of its table refers
 * to a person, so it holds nothing a merge moves.
 */
final class EventCategoriesServiceProvider extends ServiceProvider
{
    /**
     * Fulfil the book of categories.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->singleton(EventCategoryRepository::class, EventCategories::class);
        $this->app->singleton(EventCategories::class);
        $this->app->singleton(EventCategoryPathResolver::class);
    }

    /**
     * Register the part's path parameter.
     */
    public function boot(): void
    {
        $this->app->make(AuditRecordNames::class)->add(EventCategory::class);
        $this->app->make(PathRecords::class)->register('eventCategoryId', fn (): PathRecordResolver => $this->app->make(EventCategoryPathResolver::class));
        // A category has no read of one: its tag is its row's in the list of the categories in use, which a
        // retired one has left.
        $this->app->make(PathRecords::class)->registerResource('eventCategoryId', fn (): PathRecordResource => new LockedRowResource($this->app->make(ReadPermission::class), 'eventCategoryId', EventCategory::class, ListEventCategories::class, fn (EventCategory $category): ?EventCategoryHeading => $category->retired_at === null ? EventCategoryHeading::of($category, $this->app->make(ComingEventCounts::class)->countByCategory([$category->id])[$category->id] ?? 0) : null));
    }
}
