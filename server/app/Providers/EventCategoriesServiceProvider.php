<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\EventGround\EventCategoryBook;
use App\Contracts\PathRecordResolver;
use App\Services\EventCategories\EventCategories;
use App\Services\EventCategories\EventCategoryPathResolver;
use App\Support\Api\PathRecords;
use Illuminate\Support\ServiceProvider;

/**
 * The categories of event part (docs/design.md EVT-29): the organization's own categories, each a name it
 * enters, which the calendar is filtered by.
 *
 * It fulfils the parts of events' book of categories, {@see EventCategoryBook}, with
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
        $this->app->singleton(EventCategoryBook::class, EventCategories::class);
    }

    /**
     * Register the part's path parameter.
     */
    public function boot(): void
    {
        $this->app->make(PathRecords::class)->register('eventCategoryId', fn (): PathRecordResolver => $this->app->make(EventCategoryPathResolver::class));
    }
}
