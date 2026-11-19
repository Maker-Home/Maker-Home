<?php

declare(strict_types=1);

namespace Tests\Feature\Database;

use App\Contracts\DeferredStepScheduler;
use App\Enums\DeferredRunOutcome;
use App\Services\Audit\MigrationWindow;
use App\Services\Database\DeferredStepRunner;
use App\Services\Database\DiskProbeInstaller;
use App\Support\Database\DatabaseHostDiskProbe;
use Illuminate\Support\Facades\DB;
use Tests\Support\RecordingStepScheduler;
use Tests\TestCase;

/**
 * A run of deferred steps refused because the disk probe itself failed (docs/design.md OPS-11, ADM-17):
 * the error stored on each step, which the list of migrations answers, says that the probe failed and its
 * SQLSTATE, and holds no word of the driver's: no path of the data directory and no statement. The probe
 * is made to fail by having `df` asked for a field it does not have, and is put back afterwards.
 */
final class ProbeFailureStepErrorTest extends TestCase
{
    public function test_a_run_refused_because_the_probe_failed_stores_an_error_with_no_path_and_no_statement(): void
    {
        $migration = '0002_01_01_000030_deferred_probe_fails';
        $this->app->instance(DeferredStepScheduler::class, new RecordingStepScheduler);
        $this->runCommand('mh:db:upgrade', ['--path' => [__DIR__.'/migrations/probeFails']]);
        $installer = $this->app->make(DiskProbeInstaller::class);
        $failing = str_replace('--output=avail', '--output=nosuchfield', DatabaseHostDiskProbe::installStatements()[0]);
        $this->app->make(MigrationWindow::class)->during(static fn (): bool => DB::statement($failing));
        try {
            $run = $this->app->make(DeferredStepRunner::class)->run($migration, false);
        } finally {
            $installer->install();
        }

        $this->assertSame(DeferredRunOutcome::Refused, $run->outcome);
        $error = (string) DB::table('migration_steps')->where(['migration' => $migration, 'position' => 1])->value('error');
        $dataDirectory = (string) DB::scalar("SELECT current_setting('data_directory')");
        $this->assertStringContainsString('failed', $error);
        $this->assertMatchesRegularExpression('/SQLSTATE\[[0-9A-Z]{5}\]/', $error);
        $this->assertStringNotContainsString($dataDirectory, $error);
        $this->assertStringNotContainsStringIgnoringCase('COPY', $error);
        $this->assertStringNotContainsString('df ', $error);
        $this->assertFalse($installer->installedProbeIsStale(), 'The probe was put back.');
    }
}
