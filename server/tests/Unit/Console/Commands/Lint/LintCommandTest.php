<?php

declare(strict_types=1);

namespace Tests\Unit\Console\Commands\Lint;

use App\Console\Commands\Lint\FrontendCheckout;
use Illuminate\Process\FakeProcessResult;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Process;
use Tests\TestCase;

final class LintCommandTest extends TestCase
{
    public function test_when_every_check_is_clean_lint_passes(): void
    {
        Process::fake(self::cleanAudits());

        [$exitCode, $printed] = $this->runCommand('mh:lint');

        $this->assertSame(0, $exitCode, $printed);
        $this->assertStringContainsString('mh lint: clean.', $printed);
    }

    public function test_one_check_failing_fails_lint_names_it_and_the_others_still_run(): void
    {
        Process::fake(['*phpstan*' => Process::result(exitCode: 1), ...self::cleanAudits()]);

        [$exitCode, $printed] = $this->runCommand('mh:lint');

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('mh lint: larastan found problems.', $printed);
        Process::assertRan(fn (PendingProcess $process): bool => is_array($process->command) && in_array('vendor/bin/pint', $process->command, true));
        Process::assertRan(fn (PendingProcess $process): bool => is_array($process->command) && in_array('tests/Unit/StandardsTest.php', $process->command, true));
        Process::assertRan(fn (PendingProcess $process): bool => is_array($process->command) && array_slice($process->command, 0, 2) === ['composer', 'audit']);
    }

    public function test_a_known_vulnerability_fails_lint_and_names_the_check(): void
    {
        Process::fake([...self::cleanAudits(), '*composer*audit*' => Process::result(output: '{"advisories":{"sample/package":[{"advisoryId":"PKSA-sample","title":"A sample flaw","link":"https://example.org/advisory","cve":null}]}}')]);

        [$exitCode, $printed] = $this->runCommand('mh:lint');

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('mh lint: dependencies found problems.', $printed);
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
     * Every other tool answers as a clean run does, the audits with a report that finds nothing.
     *
     * @return array<string, FakeProcessResult>
     */
    private static function cleanAudits(): array
    {
        return [
            '*composer*audit*' => Process::result(output: '{"advisories":[],"abandoned":[]}'),
            '*npm*audit*' => Process::result(output: '{"auditReportVersion":2,"vulnerabilities":{}}'),
            '*' => Process::result(),
        ];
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
