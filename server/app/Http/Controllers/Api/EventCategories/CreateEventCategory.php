<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\EventCategories;

use App\Http\Requests\EventCategories\CreateEventCategoryRequest;
use App\Http\Resources\EventCategories\EventCategory;
use App\Services\EventCategories\EventCategories;

/**
 * Make a category of event (docs/design.md EVT-29, OPS-9): a name the organization enters. The
 * idempotency key is required, so a category sent twice is made once.
 */
final readonly class CreateEventCategory
{
    /**
     * @param  EventCategories  $categories  The categories.
     */
    public function __construct(private EventCategories $categories) {}

    /**
     * Make it.
     *
     * @param  CreateEventCategoryRequest  $request  Its name.
     */
    public function __invoke(CreateEventCategoryRequest $request): EventCategory
    {
        return EventCategory::of($this->categories->create($request->name()));
    }
}
