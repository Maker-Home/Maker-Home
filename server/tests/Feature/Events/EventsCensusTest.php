<?php

declare(strict_types=1);

namespace Tests\Feature\Events;

use App\Models\Events\Event;
use App\Models\Events\EventAccessArea;
use App\Models\Events\EventAccessTool;
use App\Models\Events\EventAgeLine;
use App\Models\Events\EventCategoryLink;
use App\Models\Events\EventInstructor;
use App\Models\Events\EventLink;
use App\Models\Events\EventMeeting;
use App\Models\Events\EventPicture;
use App\Models\Events\PricingLevel;
use App\Models\Registrations\EventPurchaseSeat;
use Illuminate\Support\Facades\DB;
use Tests\Support\Audit\AuditedModelCensus;

/**
 * The events part's records pass the audit census (docs/design.md AUD-9, R51): every column has its audit
 * class and every reference is declared, no column has a default, and no reference acts by itself. An
 * event keeps no status, no count of seats and no day (P6), and a pricing level no count of what it sold
 * (EVT-43): its seats taken are counted when asked.
 */
final class EventsCensusTest extends EventsTestCase
{
    /** The part's records. */
    private const array MODELS = [Event::class, EventMeeting::class, EventAgeLine::class, EventCategoryLink::class, EventAccessArea::class, EventAccessTool::class, EventInstructor::class, EventPicture::class, EventLink::class, PricingLevel::class, EventPurchaseSeat::class];

    /** The part's record tables. */
    private const array TABLES = ['events', 'event_meetings', 'event_age_lines', 'event_category_links', 'event_access_areas', 'event_access_tools', 'event_instructors', 'event_pictures', 'event_links', 'pricing_levels', 'event_purchase_seats'];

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
