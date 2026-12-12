<?php

declare(strict_types=1);

namespace Database\Fixtures;

use App\Contracts\RandomSource;
use App\Services\EventCategories\EventCategories;
use App\Support\Events\EventCategoryDetails;

/**
 * Categories of event for tests and samples (docs/codingStandards.md, Tests), made through the
 * categories part's service as an operation would make them, never by writing rows.
 *
 * A category's name is a placeholder with a random tail, so what one test makes never meets what another
 * made, and no name the organization uses is written here. The caller sets who is acting.
 */
final readonly class EventCategoryFixture
{
    /**
     * @param  EventCategories  $categories  The categories.
     * @param  RandomSource  $random  The tail of every name.
     */
    public function __construct(
        private EventCategories $categories,
        private RandomSource $random,
    ) {}

    /**
     * A category in use.
     *
     * @param  string  $stem  The start of its name, before the random tail.
     */
    public function category(string $stem = 'Sample category'): EventCategoryDetails
    {
        return EventCategories::getDetails($this->categories->create($stem.' '.bin2hex($this->random->bytes(4))));
    }

    /**
     * A category made and then retired.
     *
     * @param  string  $stem  The start of its name, before the random tail.
     */
    public function retiredCategory(string $stem = 'Sample category'): EventCategoryDetails
    {
        return $this->retire($this->category($stem));
    }

    /**
     * Retire a category this fixture made.
     *
     * @param  EventCategoryDetails  $category  The category.
     *
     * @throws \LogicException When the category is not on record.
     */
    public function retire(EventCategoryDetails $category): EventCategoryDetails
    {
        $record = $this->categories->record($category->id) ?? throw new \LogicException('The sample category is not on record.');

        return EventCategories::getDetails($this->categories->retire($record));
    }
}
