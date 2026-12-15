<?php

declare(strict_types=1);

namespace Tests\Feature\SessionRequests;

use App\Models\SessionRequests\SessionRequest;
use Illuminate\Support\Facades\DB;
use Tests\Support\Audit\AuditedModelCensus;
use Tests\TestCase;

/**
 * The session requests part's record passes the audit census (docs/design.md AUD-9, R51): every column and
 * every reference declared, no column the database fills, no foreign key that acts; and the database
 * holds a request to a program or a suggestion whole, days and times of the fixed words, an end that is
 * whole, and one open request for a person and a program.
 */
final class SessionRequestsCensusTest extends TestCase
{
    public function test_the_model_declares_every_column_and_reference_and_the_table_has_no_default_or_acting_key(): void
    {
        $this->assertContains(SessionRequest::class, AuditedModelCensus::applicationModels());
        $this->assertSame([], AuditedModelCensus::findings([SessionRequest::class]));
        $this->assertContains('session_requests', AuditedModelCensus::recordTables());
        $this->assertSame([], AuditedModelCensus::tableFindings(['session_requests']));
    }

    public function test_the_database_holds_the_shape_of_a_request(): void
    {
        $definition = static fn (string $name): string => (string) DB::scalar('select pg_get_constraintdef(oid) from pg_constraint where conname = ?', [$name]);

        $this->assertSame('CHECK (((program_id IS NOT NULL) OR (suggested_name IS NOT NULL)))', $definition('session_requests_program_or_suggestion'));
        $this->assertSame('CHECK (((suggested_name IS NULL) = (suggested_description IS NULL)))', $definition('session_requests_suggestion_whole'));
        $this->assertStringContainsString('monday|tuesday', $definition('session_requests_weekdays_known'));
        $this->assertStringContainsString('morning|afternoon|evening', $definition('session_requests_times_known'));
        $this->assertStringContainsString("'scheduled'", $definition('session_requests_ended_as_known'));
        $this->assertStringContainsString('WHERE ((ended_at IS NULL) AND (program_id IS NOT NULL))', (string) DB::scalar("select indexdef from pg_indexes where indexname = 'session_requests_one_open_per_program'"));
    }
}
