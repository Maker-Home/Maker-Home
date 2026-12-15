<?php

declare(strict_types=1);

namespace Tests\Unit\Audit;

use App\Enums\WorkingTable;
use App\Enums\WorkingTableWriter;
use App\Services\Audit\WriteGuard;
use PHPUnit\Framework\TestCase;

/**
 * The working-table list is the one the design reviews: each table with its reason, and the trail's own
 * tables never on it.
 */
final class WorkingTableTest extends TestCase
{
    public function test_every_working_table_says_why_it_holds_working_state(): void
    {
        foreach (WorkingTable::cases() as $table) {
            $this->assertMatchesRegularExpression('/^[a-z_]+$/', $table->value);
            $this->assertStringEndsWith('.', $table->reason(), $table->value);
        }
    }

    public function test_laravels_and_passports_tables_are_left_to_them_and_the_rest_go_through_the_store(): void
    {
        $framework = array_values(array_map(
            static fn (WorkingTable $table): string => $table->value,
            array_filter(WorkingTable::cases(), static fn (WorkingTable $table): bool => $table->writer() === WorkingTableWriter::Framework),
        ));

        $this->assertSame(['migrations', 'jobs', 'failed_jobs', 'cache', 'cache_locks', 'laravel_sessions', 'oauth_access_tokens', 'oauth_refresh_tokens', 'oauth_auth_codes'], $framework);
        $this->assertSame(WorkingTableWriter::Store, WorkingTable::MigrationSteps->writer());
    }

    public function test_the_trails_own_tables_are_not_working_tables(): void
    {
        $names = array_map(static fn (WorkingTable $table): string => $table->value, WorkingTable::cases());

        $this->assertNotContains(WriteGuard::AUDIT_ENTRIES, $names);
        $this->assertNotContains(WriteGuard::AUDIT_SENSITIVE_VALUES, $names);
    }
}
