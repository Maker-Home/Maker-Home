<?php

declare(strict_types=1);

namespace App\Http\Resources\Categories;

use App\Models\Categories\Category as CategoryRecord;
use App\Support\Contract\Derived;
use App\Support\Contract\Example;
use App\Support\PublicId;

/**
 * A category of program in the list anyone reads (EVT-29, EVT-2): its id, which the calendar
 * is filtered by, its name, and how many coming sessions name it, by which a calendar puts the most used
 * first.
 */
#[Example(['id' => 'Bs5kD8tL', 'name' => 'Woodworking', 'comingSessionCount' => 7])]
final readonly class CategoryHeading
{
    /**
     * @param  PublicId  $id  The category's id.
     * @param  string  $name  Its name.
     * @param  int  $comingSessionCount  How many coming sessions name it, as every caller sees them whole on the calendar: published, not canceled, for everyone, not over, a session by its program's categories.
     */
    public function __construct(
        public PublicId $id,
        public string $name,
        #[Derived] public int $comingSessionCount,
    ) {}

    /**
     * The heading of a category.
     *
     * @param  CategoryRecord  $category  The category, saved.
     * @param  int  $comingSessionCount  How many coming sessions name it.
     */
    public static function of(CategoryRecord $category, int $comingSessionCount): self
    {
        return new self($category->publicId(), $category->name, $comingSessionCount);
    }
}
