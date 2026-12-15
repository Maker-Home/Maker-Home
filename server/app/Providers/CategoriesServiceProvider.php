<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\PathRecordResolver;
use App\Contracts\PathRecordResource;
use App\Contracts\Sessions\CategoryRepository;
use App\Contracts\Sessions\ComingSessionCounts;
use App\Http\Controllers\Api\Categories\ListCategories;
use App\Http\Resources\Categories\CategoryHeading;
use App\Models\Categories\Category;
use App\Services\Audit\AuditRecordNames;
use App\Services\Categories\Categories;
use App\Services\Categories\CategoryPathResolver;
use App\Support\Api\LockedRowResource;
use App\Support\Api\PathRecords;
use App\Support\Api\ReadPermission;
use Illuminate\Support\ServiceProvider;

/**
 * The categories of session part (docs/design.md EVT-29): the organization's own categories, each a name it
 * enters, which the calendar is filtered by.
 *
 * It fulfils the parts of sessions' book of categories, {@see CategoryRepository}, with
 * {@see Categories}, and resolves the path parameter `categoryId`. No column of its table refers
 * to a person, so it holds nothing a merge moves.
 */
final class CategoriesServiceProvider extends ServiceProvider
{
    /**
     * Fulfil the book of categories.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->singleton(CategoryRepository::class, Categories::class);
        $this->app->singleton(Categories::class);
        $this->app->singleton(CategoryPathResolver::class);
    }

    /**
     * Register the part's path parameter.
     */
    public function boot(): void
    {
        $this->app->make(AuditRecordNames::class)->add(Category::class);
        $this->app->make(PathRecords::class)->register('categoryId', fn (): PathRecordResolver => $this->app->make(CategoryPathResolver::class));
        // A category has no read of one: its tag is its row's in the list of the categories in use, which a
        // retired one has left.
        $this->app->make(PathRecords::class)->registerResource('categoryId', fn (): PathRecordResource => new LockedRowResource($this->app->make(ReadPermission::class), 'categoryId', Category::class, ListCategories::class, fn (Category $category): ?CategoryHeading => $category->retired_at === null ? CategoryHeading::of($category, $this->app->make(ComingSessionCounts::class)->countByCategory([$category->id])[$category->id] ?? 0) : null));
    }
}
