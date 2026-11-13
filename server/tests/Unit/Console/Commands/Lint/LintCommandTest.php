<?php

declare(strict_types=1);

namespace Tests\Unit\Console\Commands\Lint;

use App\Console\Commands\Lint\FrontendCheckout;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Process;
use Tests\TestCase;

final class LintCommandTest extends TestCase
{
    public function test_when_every_check_is_clean_lint_passes(): void
    {
        Process::fake();

        [$exitCode, $printed] = $this->runCommand('mh:lint');

        $this->assertSame(0, $exitCode, $printed);
        $this->assertStringContainsString('mh lint: clean.', $printed);
    }

    public function test_one_check_failing_fails_lint_names_it_and_the_others_still_run(): void
    {
        Process::fake(['*phpstan*' => Process::result(exitCode: 1), '*' => Process::result()]);

        [$exitCode, $printed] = $this->runCommand('mh:lint');

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('mh lint: larastan found problems.', $printed);
        Process::assertRan(fn (PendingProcess $process): bool => is_array($process->command) && in_array('vendor/bin/pint', $process->command, true));
        Process::assertRan(fn (PendingProcess $process): bool => is_array($process->command) && in_array('tests/Unit/StandardsTest.php', $process->command, true));
    }

    public function test_fix_is_passed_to_pint_alone(): void
    {
        Process::fake();

        $this->runCommand('mh:lint', ['--fix' => true]);

        Process::assertDidntRun(fn (PendingProcess $process): bool => is_array($process->command) && in_array('--test', $process->command, true));
        Process::assertRan(fn (PendingProcess $process): bool => $process->command === [PHP_BINARY, 'vendor/bin/phpstan', 'analyse', '--no-progress', '--memory-limit=1G']);
        Process::assertRan(fn (PendingProcess $process): bool => $process->command === [PHP_BINARY, 'vendor/bin/phpunit', '--no-coverage', 'tests/Unit/StandardsTest.php']);
    }

    /**
     * The checks of the server alone: the frontend is a folder that does not exist (FrontendLintTest
     * has the frontend's).
     */
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(FrontendCheckout::class, new FrontendCheckout($this->app, sys_get_temp_dir().'/noFrontend'.bin2hex(random_bytes(4))));
    }
}
