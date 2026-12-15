<?php

declare(strict_types=1);

namespace Tests\Feature\TeachingOffers;

use App\Enums\WorkingTable;
use App\Models\TeachingOffers\TeachingOffer;
use Illuminate\Support\Facades\DB;
use Tests\Support\Audit\AuditedModelCensus;
use Tests\TestCase;

/**
 * The teaching offers part's record passes the audit census (docs/design.md AUD-9, R51): every column and
 * every reference declared, no column the database fills, no foreign key that acts; the database holds an
 * offer for a program or a class, an end that is whole, and one open offer for an instructor and a program
 * or a class; and the claims of what was announced are a working table, each of a program or a class.
 */
final class TeachingOffersCensusTest extends TestCase
{
    public function test_the_model_declares_every_column_and_reference_and_the_table_has_no_default_or_acting_key(): void
    {
        $this->assertContains(TeachingOffer::class, AuditedModelCensus::applicationModels());
        $this->assertSame([], AuditedModelCensus::findings([TeachingOffer::class]));
        $this->assertContains('teaching_offers', AuditedModelCensus::recordTables());
        $this->assertSame([], AuditedModelCensus::tableFindings(['teaching_offers']));
        $this->assertNotContains('teacher_needed_announcements', AuditedModelCensus::recordTables());
        $this->assertSame('teacher_needed_announcements', WorkingTable::TeacherNeededAnnouncements->value);
    }

    public function test_the_database_holds_the_shape_of_an_offer_and_of_a_claim(): void
    {
        $definition = static fn (string $name): string => (string) DB::scalar('select pg_get_constraintdef(oid) from pg_constraint where conname = ?', [$name]);
        $index = static fn (string $name): string => (string) DB::scalar('select indexdef from pg_indexes where indexname = ?', [$name]);

        $this->assertStringContainsString('session_id IS NOT NULL', $definition('teaching_offers_program_or_class'));
        $this->assertStringContainsString("'withdrawn'", $definition('teaching_offers_ended_as_known'));
        $this->assertStringContainsString('WHERE ((ended_at IS NULL) AND (session_id IS NULL))', $index('teaching_offers_one_open_per_program'));
        $this->assertStringContainsString('WHERE ((ended_at IS NULL) AND (session_id IS NOT NULL))', $index('teaching_offers_one_open_per_class'));
        $this->assertStringContainsString('<>', $definition('teacher_needed_announcements_program_or_class'));
    }
}
