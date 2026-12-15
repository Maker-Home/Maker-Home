<?php

declare(strict_types=1);

namespace App\Http\Resources\Categories;

use App\Models\Categories\Category as CategoryRecord;
use App\Support\PublicId;

/**
 * A category of program, as the API gives it to the admins who manage categories (docs/design.md EVT-29):
 * its name and whether it is retired. A retired category is offered to no new session, and the sessions that
 * name it go on showing its name.
 */
final readonly class Category
{
    /**
     * @param  PublicId  $id  The category's id.
     * @param  string  $name  Its name, as the organization calls this type of program.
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
     * @param  CategoryRecord  $category  The category, saved.
     */
    public static function of(CategoryRecord $category): self
    {
        return new self($category->publicId(), $category->name, $category->retired_at, $category->created_at, $category->updated_at);
    }
}
