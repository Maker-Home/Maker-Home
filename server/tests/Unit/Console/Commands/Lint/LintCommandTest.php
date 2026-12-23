<?php

declare(strict_types=1);

namespace Tests\Unit\Console\Commands\Lint;

use App\Console\Commands\Lint\FrontendCheckout;
use App\Console\Commands\Lint\KeptReports;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Process\FakeProcessResult;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Process;
use Symfony\Component\Clock\MockClock;
use Tests\TestCase;

/**
 * `mh lint` runs every check, names the one that fails and passes `--fix` to pint alone.
 */
final class LintCommandTest extends TestCase
{
    private string $frontend;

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

    public function test_a_report_of_npms_is_handed_to_the_check_of_the_dependencies_and_npm_is_not_run(): void
    {
        Process::fake(['*npm*' => Process::result(exitCode: 127), ...self::cleanAudits()]);
        $report = $this->frontend.'/npmAudit.json';
        file_put_contents($report, '{"auditReportVersion":2,"vulnerabilities":{},"metadata":{"dependencies":{"total":12}}}');

        [$exitCode, $printed] = $this->runCommand('mh:lint', ['--npm-report' => $report]);
        unlink($report);

        $this->assertSame(0, $exitCode, $printed);
        $this->assertStringContainsString('The browser tests: no known vulnerability that is not accepted.', $printed);
        Process::assertDidntRun(fn (PendingProcess $process): bool => is_array($process->command) && $process->command[0] === 'npm');
    }

    public function test_fix_is_passed_to_pint_alone(): void
    {
        Process::fake();

        $this->runCommand('mh:lint', ['--fix' => true]);

        Process::assertDidntRun(fn (PendingProcess $process): bool => is_array($process->command) && in_array('--test', $process->command, true));
        Process::assertRan(fn (PendingProcess $process): bool => $process->command === [PHP_BINARY, 'vendor/bin/phpstan', 'analyse', '--no-progress', '--memory-limit=2G']);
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
            '*npm*audit*' => Process::result(output: '{"auditReportVersion":2,"vulnerabilities":{},"metadata":{"dependencies":{"total":12}}}'),
            '*' => Process::result(),
        ];
    }

    /**
     * A frontend folder of the test's own, with a manifest and the two tools, whose runs are faked
     * (FrontendLintTest has the frontend's own checks).
     */
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->frontend = sys_get_temp_dir().'/lintFrontend'.bin2hex(random_bytes(4));
        mkdir($this->frontend.'/vendor/bin', 0700, true);
        foreach (['composer.json', 'vendor/bin/pint', 'vendor/bin/phpstan'] as $file) {
            file_put_contents($this->frontend.'/'.$file, '{}');
        }
        $this->swap(FrontendCheckout::class, new FrontendCheckout($this->app, $this->frontend));
        // The reports are kept in the test's own folder, never beside the checkout's.
        $this->swap(KeptReports::class, new KeptReports($this->app, new MockClock, $this->frontend));
    }

    #[\Override]
    protected function tearDown(): void
    {
        (new Filesystem)->deleteDirectory($this->frontend);
        parent::tearDown();
    }
}
