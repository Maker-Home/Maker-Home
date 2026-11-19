<?php

declare(strict_types=1);

namespace Tests\Feature\InstructorPay;

use App\Services\Audit\MigrationWindow;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The migrations that keep the integration key that approved or made a line of what an instructor earned
 * (docs/design.md INS-5, API-22) are safe to run again: run a second time on a database that has them, they
 * leave the columns, the checks and the indexes of the two tables as one run left them. The second run is
 * taken back after.
 */
final class InstructorEarningKeyMigrationsTest extends TestCase
{
    /** The migrations, by their files. */
    private const array MIGRATIONS = [
        'database/migrations/2026_11_19_669101_record_the_integration_key_that_approved_an_instructor_earning.php',
        'database/migrations/2026_11_19_670101_record_the_integration_key_that_made_an_instructor_earning.php',
        'database/migrations/2026_11_19_671101_forget_the_kept_answers_without_the_key_of_an_instructor_earning.php',
    ];

    /** The tables they change. */
    private const array TABLES = ['instructor_earning_approvals', 'instructor_earnings'];

    public function test_the_migrations_run_again_leave_the_tables_as_one_run_left_them(): void
    {
        $once = $this->shape();
        DB::beginTransaction();
        try {
            $this->app->make(MigrationWindow::class)->during(static function (): void {
                foreach (self::MIGRATIONS as $file) {
                    $migration = require base_path($file);
                    $migration->up();
                }
            });

            $this->assertSame($once, $this->shape());
        } finally {
            DB::rollBack();
        }
    }

    /**
     * The columns with whether each takes null, the checks with their conditions and the indexes with their
     * definitions of the two tables, in a fixed order.
     *
     * @return array{columns: list<string>, checks: list<string>, indexes: list<string>}
     */
    private function shape(): array
    {
        $tables = "'".implode("', '", self::TABLES)."'";
        $columns = DB::select("SELECT table_name || '.' || column_name || ' ' || is_nullable AS line FROM information_schema.columns WHERE table_schema = current_schema() AND table_name IN ({$tables}) ORDER BY 1");
        $checks = DB::select("SELECT conrelid::regclass::text || '.' || conname || ' ' || pg_get_constraintdef(oid) AS line FROM pg_constraint WHERE conrelid::regclass::text IN ({$tables}) ORDER BY 1");
        $indexes = DB::select("SELECT indexdef AS line FROM pg_indexes WHERE schemaname = current_schema() AND tablename IN ({$tables}) ORDER BY 1");
        $lines = static fn (array $rows): array => array_values(array_map(static fn (object $row): string => (string) (get_object_vars($row)['line'] ?? ''), $rows));

        return ['columns' => $lines($columns), 'checks' => $lines($checks), 'indexes' => $lines($indexes)];
    }
}
