<?php

declare(strict_types=1);

namespace Database\Fixtures;

use App\Contracts\RandomSource;
use App\Services\Categories\Categories;
use App\Support\Sessions\CategoryDetails;

/**
 * Categories of session for tests and samples (docs/codingStandards.md, Tests), made through the
 * categories part's service as an operation would make them, never by writing rows.
 *
 * A category's name is a placeholder with a random tail, so what one test makes never meets what another
 * made, and no name the organization uses is written here. The caller sets who is acting.
 */
final readonly class CategoryFixture
{
    /**
     * @param  Categories  $categories  The categories.
     * @param  RandomSource  $random  The tail of every name.
     */
    public function __construct(
        private Categories $categories,
        private RandomSource $random,
    ) {}

    /**
     * A category in use.
     *
     * @param  string  $stem  The start of its name, before the random tail.
     */
    public function category(string $stem = 'Sample category'): CategoryDetails
    {
        return Categories::getDetails($this->categories->create($stem.' '.bin2hex($this->random->bytes(4))));
    }

    /**
     * A category made and then retired.
     *
     * @param  string  $stem  The start of its name, before the random tail.
     */
    public function retiredCategory(string $stem = 'Sample category'): CategoryDetails
    {
        return $this->retire($this->category($stem));
    }

    /**
     * Retire a category this fixture made.
     *
     * @param  CategoryDetails  $category  The category.
     *
     * @throws \LogicException When the category is not on record.
     */
    public function retire(CategoryDetails $category): CategoryDetails
    {
        $record = $this->categories->record($category->id) ?? throw new \LogicException('The sample category is not on record.');

        return Categories::getDetails($this->categories->retire($record));
    }
}
