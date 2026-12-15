<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Categories;

use App\Http\Requests\Categories\CreateCategoryRequest;
use App\Http\Resources\Categories\Category;
use App\Services\Categories\Categories;

/**
 * Make a category of program (docs/design.md EVT-29, OPS-9): a name the organization enters. The
 * idempotency key is required, so a category sent twice is made once.
 */
final readonly class CreateCategory
{
    /**
     * @param  Categories  $categories  The categories.
     */
    public function __construct(private Categories $categories) {}

    /**
     * Make it.
     *
     * @param  CreateCategoryRequest  $request  Its name.
     */
    public function __invoke(CreateCategoryRequest $request): Category
    {
        return Category::of($this->categories->create($request->name()));
    }
}
