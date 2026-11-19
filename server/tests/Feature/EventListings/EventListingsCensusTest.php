<?php

declare(strict_types=1);

namespace Tests\Feature\EventListings;

use App\Models\EventListings\EventListing;
use Illuminate\Support\Facades\DB;
use Tests\Support\Audit\AuditedModelCensus;

/**
 * The event listings part's record passes the audit census (docs/design.md AUD-9, R51, P6): every column
 * has its audit class and every reference is declared, no column has a default, no reference acts by
 * itself, and a listing keeps no status and nothing due, which are worked out.
 */
final class EventListingsCensusTest extends EventListingsTestCase
{
    public function test_a_listing_declares_every_column_and_reference_and_keeps_no_default_and_no_status(): void
    {
        $this->assertContains(EventListing::class, AuditedModelCensus::applicationModels());
        $this->assertSame([], AuditedModelCensus::findings([EventListing::class]));
        $this->assertContains('event_listings', AuditedModelCensus::recordTables());
        $this->assertSame([], AuditedModelCensus::tableFindings(['event_listings']));
        foreach (DB::getSchemaBuilder()->getColumnListing('event_listings') as $column) {
            $this->assertDoesNotMatchRegularExpression('/status|state|due|waiting/', $column);
        }
    }
}
