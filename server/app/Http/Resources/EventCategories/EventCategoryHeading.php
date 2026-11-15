<?php

declare(strict_types=1);

namespace App\Http\Resources\EventCategories;

use App\Models\EventCategories\EventCategory as EventCategoryRecord;
use App\Support\PublicId;

/**
 * A category of event in the list anyone reads (docs/design.md EVT-29, EVT-2): its id, which the calendar
 * is filtered by, and its name, and nothing else.
 */
final readonly class EventCategoryHeading
{
    /**
     * @param  PublicId  $id  The category's id.
     * @param  string  $name  Its name.
     */
    public function __construct(
        public PublicId $id,
        public string $name,
    ) {}

    /**
     * The heading of a category.
     *
     * @param  EventCategoryRecord  $category  The category, saved.
     */
    public static function of(EventCategoryRecord $category): self
    {
        return new self($category->publicId(), $category->name);
    }
}
