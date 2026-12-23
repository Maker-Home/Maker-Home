<?php

declare(strict_types=1);

namespace Tests\Feature\Sessions;

use App\Models\Registrations\SessionPurchaseSeat;
use App\Models\Sessions\PricingLevel;
use App\Models\Sessions\Session;
use App\Models\Sessions\SessionAccessArea;
use App\Models\Sessions\SessionAccessTool;
use App\Models\Sessions\SessionArea;
use App\Models\Sessions\SessionInstructor;
use App\Models\Sessions\SessionLink;
use Illuminate\Support\Facades\DB;
use Tests\Support\Audit\AuditedModelCensus;

/**
 * The events part's records pass the audit census, a session keeping no status, no count of seats and no day, and a
 * pricing level no count of what it sold (AUD-9, AUD-1, P6, EVT-43).
 */
final class SessionsCensusTest extends SessionsTestCase
{
    /** The part's records. */
    private const array MODELS = [Session::class, SessionArea::class, SessionAccessArea::class, SessionAccessTool::class, SessionInstructor::class, SessionLink::class, PricingLevel::class, SessionPurchaseSeat::class];

    /** The part's record tables. */
    private const array TABLES = ['sessions', 'session_areas', 'session_access_areas', 'session_access_tools', 'session_instructors', 'session_links', 'pricing_levels', 'session_purchase_seats'];

    public function test_every_events_model_declares_every_column_and_reference(): void
    {
        foreach (self::MODELS as $model) {
            $this->assertContains($model, AuditedModelCensus::applicationModels());
        }
        $this->assertSame([], AuditedModelCensus::findings(self::MODELS));
    }

    public function test_no_events_table_has_a_default_or_a_foreign_key_that_acts(): void
    {
        foreach (self::TABLES as $table) {
            $this->assertContains($table, AuditedModelCensus::recordTables());
        }
        $this->assertSame([], AuditedModelCensus::tableFindings(self::TABLES));
    }

    public function test_an_event_keeps_no_status_no_count_of_seats_and_no_day(): void
    {
        foreach (self::TABLES as $table) {
            foreach (DB::getSchemaBuilder()->getColumnListing($table) as $column) {
                $this->assertDoesNotMatchRegularExpression('/status|state|taken|left|_day$|_on$/', $column, "{$table}.{$column}");
            }
        }
    }
}
