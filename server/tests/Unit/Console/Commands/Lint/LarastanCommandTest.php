<?php

declare(strict_types=1);

namespace Tests\Unit\Console\Commands\Lint;

use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Process;
use Tests\TestCase;

final class LarastanCommandTest extends TestCase
{
    public function test_larastan_runs_with_this_php_in_the_servers_folder_and_passes_its_exit_code_back(): void
    {
        Process::fake(['*' => Process::result(exitCode: 3)]);

        [$exitCode] = $this->runCommand('mh:lint:larastan');

        $this->assertSame(3, $exitCode);
        Process::assertRan(fn (PendingProcess $process): bool => $process->command === [PHP_BINARY, 'vendor/bin/phpstan', 'analyse', '--no-progress', '--memory-limit=1G']
            && $process->path === base_path());
    }
}
