<?php

declare(strict_types=1);

namespace Tests\Feature\Audit;

use App\Contracts\HasDeferredSteps;
use App\Services\Audit\MigrationWindow;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The deferred steps that build the audit trail's two indexes (docs/design.md AUD-7, OPS-11): the one on
 * what each entry changed and the one on the entry of each kept-apart value. The run's database is
 * migrated without deferred steps, so each is run here, twice, as `mh db redefer` may run it, and leaves
 * one valid index.
 */
final class AuditIndexStepsTest extends TestCase
{
    /**
     * The migrations and the index each builds.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    public static function indexes(): array
    {
        return [
            'what each entry changed' => ['2026_11_13_011200_index_the_changes_of_audit_entries.php', 'audit_entries_changes_index'],
            'the entry of each kept-apart value' => ['2026_11_14_000200_index_the_entry_of_each_kept_apart_value.php', 'audit_sensitive_values_audit_entry_id_index'],
        ];
    }

    #[DataProvider('indexes')]
    public function test_the_step_run_twice_leaves_one_valid_index(string $migration, string $index): void
    {
        $steps = (require database_path('migrations/'.$migration));
        $this->assertInstanceOf(HasDeferredSteps::class, $steps);

        // As the runner of deferred steps runs a step: inside its migration's window.
        for ($run = 1; $run <= 2; $run++) {
            foreach ($steps->deferredSteps() as $step) {
                $this->app->make(MigrationWindow::class)->during(static fn (): int => $step->perform(DB::connection()));
            }
        }

        $found = DB::select(
            'SELECT pg_index.indisvalid AS valid FROM pg_index JOIN pg_class ON pg_class.oid = pg_index.indexrelid
            WHERE pg_class.relname = ? AND pg_class.relnamespace = current_schema()::regnamespace',
            [$index],
        );
        $this->assertCount(1, $found);
        $this->assertTrue((bool) $found[0]->valid);
    }
}
