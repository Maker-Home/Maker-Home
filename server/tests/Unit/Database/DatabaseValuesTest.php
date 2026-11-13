<?php

declare(strict_types=1);

namespace Tests\Unit\Database;

use App\Enums\DeferredRunOutcome;
use App\Enums\EnvironmentName;
use App\Services\Database\RecordedSteps;
use App\Support\Database\DatabaseHostDiskProbe;
use App\Support\Database\DeferredStep;
use App\Support\Database\DiskMeasurement;
use App\Support\Database\RuntimeEnvironment;
use Illuminate\Database\ConnectionInterface;
use PHPUnit\Framework\TestCase;

/**
 * The small classes of the database part: a deferred step, the record of what a process recorded, the
 * environment, the outcome of a run, a measurement and the probe's statements.
 */
final class DatabaseValuesTest extends TestCase
{
    public function test_a_step_keeps_what_its_migration_declared(): void
    {
        $sql = DeferredStep::sql('Fill', 'UPDATE things SET x = 1', '3GB');
        $chunked = DeferredStep::chunkedSql('Fill in chunks', 'UPDATE things SET x = 1 WHERE id IN (SELECT id FROM things LIMIT 10)');
        $closure = DeferredStep::closure('Work', static function (ConnectionInterface $connection): void {}, 1024);

        $this->assertSame(['Fill', 'UPDATE things SET x = 1', false, '3GB'], [$sql->description, $sql->statement, $sql->chunked, $sql->needsFreeBytes]);
        $this->assertTrue($chunked->chunked);
        $this->assertNull($chunked->needsFreeBytes);
        $this->assertNull($closure->statement);
        $this->assertSame(1024, $closure->needsFreeBytes);
    }

    public function test_a_step_says_what_it_does(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        DeferredStep::sql('  ', 'SELECT 1');
    }

    public function test_recorded_migrations_are_taken_once_each_in_order(): void
    {
        $recorded = new RecordedSteps;
        $recorded->add('b');
        $recorded->add('a');
        $recorded->add('b');

        $this->assertSame(['b', 'a'], $recorded->take());
        $this->assertSame([], $recorded->take());
    }

    public function test_only_local_and_testing_are_development(): void
    {
        $this->assertTrue((new RuntimeEnvironment(EnvironmentName::fromVariable('local')))->isDevelopment());
        $this->assertTrue((new RuntimeEnvironment(EnvironmentName::fromVariable('testing')))->isDevelopment());
        $this->assertTrue((new RuntimeEnvironment(EnvironmentName::fromVariable('production')))->isProduction());
        $this->assertTrue((new RuntimeEnvironment(EnvironmentName::fromVariable('staging')))->isProduction(), 'An unknown environment is treated as production.');
        $this->assertTrue((new RuntimeEnvironment(EnvironmentName::fromVariable(null)))->isProduction(), 'An unset environment is treated as production.');
        $this->assertTrue((new RuntimeEnvironment(EnvironmentName::fromVariable('')))->isProduction(), 'An empty environment is treated as production.');
    }

    public function test_only_a_finished_run_or_one_with_nothing_to_do_is_a_success(): void
    {
        $successes = array_values(array_filter(DeferredRunOutcome::cases(), static fn (DeferredRunOutcome $outcome): bool => $outcome->isSuccess()));

        $this->assertSame([DeferredRunOutcome::Finished, DeferredRunOutcome::NothingToRun], $successes);
    }

    public function test_a_measurement_is_a_figure_or_a_reason(): void
    {
        $this->assertSame(0, DiskMeasurement::measured(-5, 'here')->freeBytes);
        $this->assertNull(DiskMeasurement::unknown('no probe')->freeBytes);
        $this->assertSame('no probe', DiskMeasurement::unknown('no probe')->detail);
    }

    public function test_the_probe_runs_one_fixed_command_as_its_owner_and_is_closed_to_everyone_else(): void
    {
        [$create, $revoke] = DatabaseHostDiskProbe::installStatements();

        $this->assertStringContainsString('FUNCTION '.DatabaseHostDiskProbe::FUNCTION_NAME.'() RETURNS bigint', $create);
        $this->assertStringContainsString('SECURITY DEFINER', $create);
        $this->assertStringContainsString('SET search_path = pg_catalog, pg_temp', $create);
        $this->assertStringContainsString("'df -B1 --output=avail '", $create);
        $this->assertStringContainsString('DROP TABLE IF EXISTS pg_temp.mh_disk_probe_output;', $create);
        $this->assertStringContainsString('CREATE TEMPORARY TABLE mh_disk_probe_output (line text) ON COMMIT DROP;', $create);
        $this->assertStringNotContainsString('IF NOT EXISTS', $create);
        $this->assertStringNotContainsString('TRUNCATE', $create);
        $this->assertSame('REVOKE ALL ON FUNCTION '.DatabaseHostDiskProbe::FUNCTION_NAME.'() FROM PUBLIC', $revoke);
        $this->assertSame('DROP FUNCTION IF EXISTS '.DatabaseHostDiskProbe::FUNCTION_NAME.'()', DatabaseHostDiskProbe::removeStatement());
    }
}
