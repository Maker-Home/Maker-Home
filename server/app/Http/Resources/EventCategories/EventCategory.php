<?php

declare(strict_types=1);

namespace App\Http\Resources\EventCategories;

use App\Models\EventCategories\EventCategory as EventCategoryRecord;
use App\Support\PublicId;

/**
 * A category of event, as the API gives it to the admins who manage categories (docs/design.md EVT-29):
 * its name and whether it is retired. A retired category is offered to no new event, and the events that
 * name it go on showing its name.
 */
final readonly class EventCategory
{
    /**
     * @param  PublicId  $id  The category's id.
     * @param  string  $name  Its name, as the organization calls this type of event.
     * @param  ?\DateTimeInterface  $retiredAt  When it was retired; null while it is in use.
     * @param  \DateTimeInterface  $createdAt  When it was made.
     * @param  \DateTimeInterface  $updatedAt  When it last changed.
     */
    public function __construct(
        public PublicId $id,
        public string $name,
        public ?\DateTimeInterface $retiredAt,
        public \DateTimeInterface $createdAt,
        public \DateTimeInterface $updatedAt,
    ) {}

    /**
     * The answer for a category.
     *
     * @param  EventCategoryRecord  $category  The category, saved.
     */
    public static function of(EventCategoryRecord $category): self
    {
        return new self($category->publicId(), $category->name, $category->retired_at, $category->created_at, $category->updated_at);
    }
}
