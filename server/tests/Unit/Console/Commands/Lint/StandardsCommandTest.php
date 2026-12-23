<?php

declare(strict_types=1);

namespace Tests\Unit\Console\Commands\Lint;

use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Process;
use Tests\TestCase;

/**
 * `mh lint standards` runs the standards test alone in the server's folder and passes its exit code back.
 */
final class StandardsCommandTest extends TestCase
{
    public function test_the_standards_test_runs_alone_in_the_servers_folder_and_passes_its_exit_code_back(): void
    {
        Process::fake(['*' => Process::result(exitCode: 2)]);

        [$exitCode] = $this->runCommand('mh:lint:standards');

        $this->assertSame(2, $exitCode);
        Process::assertRan(fn (PendingProcess $process): bool => $process->command === [PHP_BINARY, 'vendor/bin/phpunit', '--no-coverage', 'tests/Unit/StandardsTest.php']
            && $process->path === base_path());
    }
}
