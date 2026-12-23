<?php

declare(strict_types=1);

namespace Tests\Feature\SessionRequests;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The session requests part's record passes the audit census, the database holding a request to a program or a
 * suggestion whole and one open request for a person and a program (AUD-9, AUD-1).
 */
final class SessionRequestsCensusTest extends TestCase
{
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
