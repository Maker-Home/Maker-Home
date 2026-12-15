<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Categories;

use App\Http\Resources\Categories\Category;
use App\Models\Categories\Category as CategoryRecord;
use App\Services\Categories\Categories;

/**
 * Retire a category of program (docs/design.md EVT-29): from now on it is listed nowhere and offered to no
 * new session. It is kept, and the sessions that name it go on showing its name, so retiring is never refused
 * for them. A category retired already is answered as it is, as the first call answered it.
 */
final readonly class RetireCategory
{
    /**
     * @param  Categories  $categories  The categories.
     */
    public function __construct(private Categories $categories) {}

    /**
     * Retire it.
     *
     * @param  CategoryRecord  $categoryId  The category the path names, retired or not.
     */
    public function __invoke(CategoryRecord $categoryId): Category
    {
        return Category::of($this->categories->retire($categoryId));
    }
}
