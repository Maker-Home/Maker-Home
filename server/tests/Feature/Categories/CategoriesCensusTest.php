<?php

declare(strict_types=1);

namespace Tests\Feature\Categories;

use App\Models\Categories\Category;
use Tests\Support\Audit\AuditedModelCensus;

/**
 * The categories of session part's record passes the audit census (docs/design.md AUD-9, R51): every column
 * has its audit class, no column has a default the database fills, and no foreign key acts.
 */
final class CategoriesCensusTest extends CategoriesTestCase
{
    public function test_the_category_model_declares_every_column(): void
    {
        $this->assertContains(Category::class, AuditedModelCensus::applicationModels());
        $this->assertSame([], AuditedModelCensus::findings([Category::class]));
    }

    public function test_the_event_categories_table_has_no_default_and_no_foreign_key_that_acts(): void
    {
        $this->assertContains('categories', AuditedModelCensus::recordTables());
        $this->assertSame([], AuditedModelCensus::tableFindings(['categories']));
    }
}
