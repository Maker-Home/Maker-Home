<?php

declare(strict_types=1);

namespace Tests\Unit\Console\Commands\Lint;

use App\Console\Commands\Lint\FrontendCheckout;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Process;
use Tests\TestCase;

/**
 * `mh lint pint` checks the code and then the entry points with no suffix, in four processes, and rewrites
 * when told to fix.
 */
final class PintCommandTest extends TestCase
{
    public function test_pint_checks_the_code_and_then_the_entry_points_with_no_suffix_in_the_servers_folder_in_four_processes(): void
    {
        Process::fake();

        [$exitCode] = $this->runCommand('mh:lint:pint');

        $this->assertSame(0, $exitCode);
        Process::assertRanTimes(fn (PendingProcess $process): bool => $process->command === [PHP_BINARY, 'vendor/bin/pint', '--test', '--parallel', '--max-processes', '4'] && $process->path === base_path(), 1);
        Process::assertRanTimes(fn (PendingProcess $process): bool => $process->command === [PHP_BINARY, 'vendor/bin/pint', '--test', '--parallel', '--max-processes', '4', 'artisan', '../mh'] && $process->path === base_path(), 1);
    }

    public function test_told_to_fix_pint_rewrites_in_four_processes_and_does_not_only_report(): void
    {
        Process::fake();

        $this->runCommand('mh:lint:pint', ['--fix' => true]);

        Process::assertRan(fn (PendingProcess $process): bool => $process->command === [PHP_BINARY, 'vendor/bin/pint', '--parallel', '--max-processes', '4']);
        Process::assertRan(fn (PendingProcess $process): bool => $process->command === [PHP_BINARY, 'vendor/bin/pint', '--parallel', '--max-processes', '4', 'artisan', '../mh']);
        Process::assertDidntRun(fn (PendingProcess $process): bool => is_array($process->command) && in_array('--test', $process->command, true));
    }

    public function test_a_finding_in_either_pass_is_the_commands_exit_code(): void
    {
        Process::fake(['*artisan*' => Process::result(exitCode: 8), '*' => Process::result()]);

        [$exitCode] = $this->runCommand('mh:lint:pint');

        $this->assertSame(8, $exitCode);
    }

    /**
     * The checks of the server alone: the frontend is a folder that does not exist (FrontendLintTest
     * has the frontend's).
     */
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->swap(FrontendCheckout::class, new FrontendCheckout($this->app, sys_get_temp_dir().'/noFrontend'.bin2hex(random_bytes(4))));
    }
}
