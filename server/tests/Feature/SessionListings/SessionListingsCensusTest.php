<?php

declare(strict_types=1);

namespace Tests\Feature\SessionListings;

use App\Models\SessionListings\SessionListing;
use Illuminate\Support\Facades\DB;
use Tests\Support\Audit\AuditedModelCensus;

/**
 * The session listings part's record passes the audit census (docs/design.md AUD-9, R51, P6): every column
 * has its audit class and every reference is declared, no column has a default, no reference acts by
 * itself, and a listing keeps no status and nothing due, which are worked out.
 */
final class SessionListingsCensusTest extends SessionListingsTestCase
{
    public function test_a_listing_declares_every_column_and_reference_and_keeps_no_default_and_no_status(): void
    {
        $this->assertContains(SessionListing::class, AuditedModelCensus::applicationModels());
        $this->assertSame([], AuditedModelCensus::findings([SessionListing::class]));
        $this->assertContains('session_listings', AuditedModelCensus::recordTables());
        $this->assertSame([], AuditedModelCensus::tableFindings(['session_listings']));
        foreach (DB::getSchemaBuilder()->getColumnListing('session_listings') as $column) {
            $this->assertDoesNotMatchRegularExpression('/status|state|due|waiting/', $column);
        }
    }
}
