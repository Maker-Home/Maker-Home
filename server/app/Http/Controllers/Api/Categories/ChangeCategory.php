<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Categories;

use App\Contracts\Sessions\ComingSessionCounts;
use App\Http\Requests\Categories\ChangeCategoryRequest;
use App\Http\Resources\Categories\CategoryHeading;
use App\Models\Categories\Category as CategoryRecord;
use App\Services\Categories\Categories;

/**
 * Rename a category of program (docs/design.md EVT-29). A retired category is renamed too, since the sessions
 * that name it go on showing its name. A name that is the one it has changes nothing. The answer is its row in
 * the list of categories, with its new tag.
 */
final readonly class ChangeCategory
{
    /**
     * @param  Categories  $categories  The categories.
     * @param  ComingSessionCounts  $counts  How many coming sessions name it.
     */
    public function __construct(private Categories $categories, private ComingSessionCounts $counts) {}

    /**
     * Rename it.
     *
     * @param  ChangeCategoryRequest  $request  Its new name.
     * @param  CategoryRecord  $categoryId  The category the path names, retired or not.
     */
    public function __invoke(ChangeCategoryRequest $request, CategoryRecord $categoryId): CategoryHeading
    {
        $category = $this->categories->rename($categoryId, $request->name());

        return CategoryHeading::of($category, $this->counts->countByCategory([$category->id])[$category->id] ?? 0);
    }
}
