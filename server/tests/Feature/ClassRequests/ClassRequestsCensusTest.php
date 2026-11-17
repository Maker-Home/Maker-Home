<?php

declare(strict_types=1);

namespace Tests\Feature\ClassRequests;

use App\Models\ClassRequests\ClassRequest;
use Illuminate\Support\Facades\DB;
use Tests\Support\Audit\AuditedModelCensus;
use Tests\TestCase;

/**
 * The class requests part's record passes the audit census (docs/design.md AUD-9, R51): every column and
 * every reference declared, no column the database fills, no foreign key that acts; and the database
 * holds a request to a course or a suggestion whole, days and times of the fixed words, an end that is
 * whole, and one open request for a person and a course.
 */
final class ClassRequestsCensusTest extends TestCase
{
    public function test_the_model_declares_every_column_and_reference_and_the_table_has_no_default_or_acting_key(): void
    {
        $this->assertContains(ClassRequest::class, AuditedModelCensus::applicationModels());
        $this->assertSame([], AuditedModelCensus::findings([ClassRequest::class]));
        $this->assertContains('class_requests', AuditedModelCensus::recordTables());
        $this->assertSame([], AuditedModelCensus::tableFindings(['class_requests']));
    }

    public function test_the_database_holds_the_shape_of_a_request(): void
    {
        $definition = static fn (string $name): string => (string) DB::scalar('select pg_get_constraintdef(oid) from pg_constraint where conname = ?', [$name]);

        $this->assertSame('CHECK (((course_id IS NOT NULL) OR (suggested_name IS NOT NULL)))', $definition('class_requests_course_or_suggestion'));
        $this->assertSame('CHECK (((suggested_name IS NULL) = (suggested_description IS NULL)))', $definition('class_requests_suggestion_whole'));
        $this->assertStringContainsString('monday|tuesday', $definition('class_requests_weekdays_known'));
        $this->assertStringContainsString('morning|afternoon|evening', $definition('class_requests_times_known'));
        $this->assertStringContainsString("'scheduled'", $definition('class_requests_ended_as_known'));
        $this->assertStringContainsString('WHERE ((ended_at IS NULL) AND (course_id IS NOT NULL))', (string) DB::scalar("select indexdef from pg_indexes where indexname = 'class_requests_one_open_per_course'"));
    }
}
