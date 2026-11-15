<?php

declare(strict_types=1);

namespace Tests\Feature\EventCategories;

use App\Models\EventCategories\EventCategory;
use Tests\Support\Audit\AuditedModelCensus;

/**
 * The categories of event part's record passes the audit census (docs/design.md AUD-9, R51): every column
 * has its audit class, no column has a default the database fills, and no foreign key acts.
 */
final class EventCategoriesCensusTest extends EventCategoriesTestCase
{
    public function test_the_category_model_declares_every_column(): void
    {
        $this->assertContains(EventCategory::class, AuditedModelCensus::applicationModels());
        $this->assertSame([], AuditedModelCensus::findings([EventCategory::class]));
    }

    public function test_the_event_categories_table_has_no_default_and_no_foreign_key_that_acts(): void
    {
        $this->assertContains('event_categories', AuditedModelCensus::recordTables());
        $this->assertSame([], AuditedModelCensus::tableFindings(['event_categories']));
    }
}
