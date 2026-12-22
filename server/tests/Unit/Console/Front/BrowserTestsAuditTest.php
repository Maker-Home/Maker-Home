<?php

declare(strict_types=1);

namespace Tests\Unit\Console\Front;

use App\Console\Front\BrowserTestsAudit;
use App\Console\Front\ChangelogCommand;
use App\Console\Front\CommandCatalogue;
use App\Console\Front\Front;
use App\Console\Front\KeptAudits;
use App\Console\Front\Menu;
use App\Console\Front\ProcessOutput;
use App\Console\Front\TestCommand;
use App\Console\Front\UpdateCommand;
use App\Console\Front\Workplace;
use Illuminate\Filesystem\Filesystem;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Tests\Support\FixedHostDetails;
use Tests\Support\MemoryTerminal;
use Tests\Support\RecordingProcessRunner;
use Tests\Support\ScriptedPrompter;

/**
 * The npm half of mh lint's check of the dependencies (docs/design.md SEC-27): where artisan runs in the
 * server's container, or here with no npm, the front runs npm audit where npm is, on this machine or in
 * the Playwright container, hands artisan its report as a file and removes the file afterwards; where
 * artisan has npm itself nothing is run; where npm runs nowhere no report is handed, and artisan says so.
 */
final class BrowserTestsAuditTest extends TestCase
{
    private const string REPORT = '{"auditReportVersion":2,"vulnerabilities":{},"metadata":{"dependencies":{"total":12}}}';

    private string $checkout;

    private MemoryTerminal $terminal;

    public function test_with_artisan_in_the_container_and_no_npm_here_the_audit_runs_in_the_playwright_container_and_its_report_is_handed_over(): void
    {
        $processes = new RecordingProcessRunner([], [
            new ProcessOutput(0, CommandCatalogueTest::listing()),
            new ProcessOutput(127, ''),
            new ProcessOutput(1, self::REPORT),
        ]);

        $this->assertSame(0, $this->front($processes, new FixedHostDetails([], '1000:1000'))->run(['lint']));

        $lines = $processes->commandLines();
        $this->assertSame('npm --version', $lines[1]);
        $this->assertSame('docker compose run --rm --no-deps -T --user 1000:1000 -e HOME=/tmp -e NPM_CONFIG_UPDATE_NOTIFIER=false -w /opt/makerhome/tests/e2e mh-playwright npm audit --json --package-lock-only', $lines[2]);
        $this->assertSame($this->checkout, $processes->runs()[2]['workingDirectory']);
        $this->assertMatchesRegularExpression('#^docker compose exec -T --user 1000:1000 .* mh-server php -d memory_limit=1G artisan mh:lint --npm-report=\.\./tests/e2e/runs/npmAudit[0-9a-f]{16}\.json$#', $lines[3]);
        $this->assertSame([], glob($this->checkout.'/tests/e2e/runs/npmAudit*.json'), 'The report is removed once artisan has ended.');
    }

    public function test_with_npm_here_and_artisan_in_the_container_the_audit_runs_here(): void
    {
        $processes = new RecordingProcessRunner([], [
            new ProcessOutput(0, CommandCatalogueTest::listing()),
            new ProcessOutput(0, '10.9.0'),
            new ProcessOutput(0, self::REPORT),
        ]);

        $this->front($processes, new FixedHostDetails([], '1000:1000'))->run(['lint']);

        $runs = $processes->runs();
        $this->assertSame('npm audit --json --package-lock-only', implode(' ', $runs[2]['command']));
        $this->assertSame($this->checkout.'/tests/e2e', $runs[2]['workingDirectory']);
        $this->assertStringContainsString('php -d memory_limit=1G artisan mh:lint --npm-report=../tests/e2e/runs/npmAudit', $processes->commandLines()[3]);
    }

    public function test_where_artisan_runs_here_with_npm_nothing_is_run_for_it(): void
    {
        $processes = new RecordingProcessRunner([], [new ProcessOutput(0, CommandCatalogueTest::listing()), new ProcessOutput(0, '10.9.0')]);

        $this->front($processes, new FixedHostDetails(['pdo_pgsql']))->run(['lint']);

        $this->assertSame(['php artisan list --format=json', 'npm --version', 'php -d memory_limit=1G artisan mh:lint'], $processes->commandLines());
    }

    public function test_lint_names_the_fresh_kept_reports_to_artisan_and_runs_no_npm_audit_for_one_kept(): void
    {
        foreach (array_keys(KeptAudits::LOCK_FILES) as $audit) {
            (new KeptAudits($this->checkout, new MockClock))->keep($audit, self::REPORT);
        }
        $processes = new RecordingProcessRunner([], [new ProcessOutput(0, CommandCatalogueTest::listing())]);

        $this->front($processes, new FixedHostDetails([], '1000:1000'))->run(['lint']);

        $lines = $processes->commandLines();
        $this->assertCount(2, $lines, 'No npm is asked for: '.implode("\n", $lines));
        $this->assertStringEndsWith('artisan mh:lint --kept=server --kept=frontend --kept=browserTests', $lines[1]);
    }

    public function test_where_npm_runs_nowhere_artisan_is_handed_no_report(): void
    {
        $processes = new RecordingProcessRunner([], [
            new ProcessOutput(0, CommandCatalogueTest::listing()),
            new ProcessOutput(127, ''),
            new ProcessOutput(1, ''),
        ]);

        $this->front($processes, new FixedHostDetails([], '1000:1000'))->run(['lint']);

        $last = $processes->commandLines()[3];
        $this->assertStringEndsWith('php -d memory_limit=1G artisan mh:lint', $last);
        $this->assertStringNotContainsString('--npm-report', $last);
    }

    public function test_a_command_that_checks_no_dependencies_asks_for_no_npm(): void
    {
        $processes = new RecordingProcessRunner([], [new ProcessOutput(0, CommandCatalogueTest::listing())]);

        $this->front($processes, new FixedHostDetails([], '1000:1000'))->run(['lint', 'pint']);

        $this->assertNotContains('npm --version', $processes->commandLines());
    }

    #[\Override]
    protected function setUp(): void
    {
        $this->checkout = sys_get_temp_dir().'/auditCheckout'.bin2hex(random_bytes(4));
        mkdir($this->checkout);
        $this->terminal = new MemoryTerminal;
    }

    #[\Override]
    protected function tearDown(): void
    {
        (new Filesystem)->deleteDirectory($this->checkout.'/server');
        foreach (glob($this->checkout.'/tests/e2e/runs/*') ?: [] as $file) {
            unlink($file);
        }
        foreach (['/tests/e2e/runs', '/tests/e2e', '/tests', ''] as $folder) {
            if (is_dir($this->checkout.$folder)) {
                rmdir($this->checkout.$folder);
            }
        }
    }

    /**
     * The front over a pretend host and a checkout of the test's own.
     *
     * @param  RecordingProcessRunner  $processes  The programs it would run.
     * @param  FixedHostDetails  $host  The host.
     */
    private function front(RecordingProcessRunner $processes, FixedHostDetails $host): Front
    {
        $workplace = new Workplace($host, $processes, $this->checkout);
        $terminal = $this->terminal->terminal;

        return new Front(
            new CommandCatalogue($workplace),
            $workplace,
            new Menu(new ScriptedPrompter([])),
            new UpdateCommand($workplace, $processes, $terminal, new MockClock),
            new TestCommand($workplace, $host, $terminal, null),
            new ChangelogCommand($workplace, $processes, $terminal, new MockClock),
            $host,
            $terminal,
            new BrowserTestsAudit($workplace, $processes, $host, new KeptAudits($this->checkout, new MockClock)),
        );
    }
}
