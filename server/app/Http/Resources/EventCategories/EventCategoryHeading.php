<?php

declare(strict_types=1);

namespace App\Http\Resources\EventCategories;

use App\Models\EventCategories\EventCategory as EventCategoryRecord;
use App\Support\Contract\Derived;
use App\Support\PublicId;

/**
 * A category of event in the list anyone reads (docs/design.md EVT-29, EVT-2): its id, which the calendar
 * is filtered by, its name, and how many coming events name it, by which a calendar puts the most used
 * first.
 */
final readonly class EventCategoryHeading
{
    /**
     * @param  PublicId  $id  The category's id.
     * @param  string  $name  Its name.
     * @param  int  $comingEventCount  How many coming events name it, as every caller sees them whole on the calendar: published, not canceled, for everyone, with a meeting not yet over, a class by its course's categories.
     */
    public function __construct(
        public PublicId $id,
        public string $name,
        #[Derived] public int $comingEventCount,
    ) {}

    /**
     * The heading of a category.
     *
     * @param  EventCategoryRecord  $category  The category, saved.
     * @param  int  $comingEventCount  How many coming events name it.
     */
    public static function of(EventCategoryRecord $category, int $comingEventCount): self
    {
        return new self($category->publicId(), $category->name, $comingEventCount);
    }
}
