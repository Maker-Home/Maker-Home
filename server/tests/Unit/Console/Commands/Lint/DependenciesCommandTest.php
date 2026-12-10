<?php

declare(strict_types=1);

namespace Tests\Unit\Console\Commands\Lint;

use App\Console\Commands\Lint\AcceptedAdvisories;
use App\Console\Commands\Lint\FrontendCheckout;
use App\Console\Commands\Lint\KeptReports;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Process\FakeProcessResult;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Process;
use Symfony\Component\Clock\MockClock;
use Tests\TestCase;

/**
 * `mh lint dependencies` (docs/design.md SEC-27): a known vulnerability in the server's, the frontend's
 * or the browser tests' locked packages fails the check unless it is accepted in the one place, for that
 * package; an audit that cannot be read fails; a machine with no npm says what it did not check. `mh lint`
 * reads each kept report the front names as given in place of asking, and one that found an advisory still
 * fails.
 */
final class DependenciesCommandTest extends TestCase
{
    private string $frontend;

    /** A report of npm audit over twelve packages that finds nothing. */
    private const string NPM_CLEAN = '{"auditReportVersion":2,"vulnerabilities":{},"metadata":{"vulnerabilities":{"total":0},"dependencies":{"prod":0,"dev":12,"total":12}}}';

    /** @var array<string, array{package: string, reason: string}> The acceptance the test gives the check, for the advisory below. */
    private const array SAMPLE_ACCEPTED = [
        'GHSA-w3p9-g4p2-h3rr' => [
            'package' => 'phpseclib/phpseclib',
            'reason' => 'A sample acceptance for the test: the advisory is about parsing an encrypted key, and nothing here parses an outside key.',
        ],
    ];

    /** The PHP advisory the test accepts, as Composer reports it. */
    private const string ACCEPTED_REPORT = '{"advisories":{"phpseclib/phpseclib":[{"advisoryId":"PKSA-h7cz-q7zq-mdkt","packageName":"phpseclib/phpseclib","title":"phpseclib unbounded PBKDF iteration count","cve":null,"link":"https://github.com/phpseclib/phpseclib/security/advisories/GHSA-w3p9-g4p2-h3rr"}]},"abandoned":[]}';

    public function test_with_only_the_accepted_advisory_reported_every_lock_file_passes(): void
    {
        Process::fake([...self::clean(), '*composer*audit*' => Process::result(output: self::ACCEPTED_REPORT)]);

        [$exitCode, $printed] = $this->runCommand('mh:lint:dependencies');

        $this->assertSame(0, $exitCode, $printed);
        $this->assertStringContainsString('The server: accepted, see AcceptedAdvisories: phpseclib/phpseclib', $printed);
        $this->assertStringContainsString('The browser tests: no known vulnerability that is not accepted.', $printed);
        $this->assertStringNotContainsString('no longer reported', $printed);
        Process::assertRan(fn (PendingProcess $process): bool => $process->command === ['composer', 'audit', '--locked', '--format=json', '--no-interaction', '--abandoned=ignore'] && $process->path === base_path());
        Process::assertRan(fn (PendingProcess $process): bool => is_array($process->command) && $process->command[0] === 'composer' && $process->path === $this->frontend);
        Process::assertRan(fn (PendingProcess $process): bool => $process->command === ['npm', 'audit', '--json', '--package-lock-only']);
    }

    public function test_an_advisory_not_accepted_fails_and_is_named(): void
    {
        Process::fake([
            ...self::clean(),
            '*composer*audit*' => Process::result(output: '{"advisories":{"sample/package":[{"advisoryId":"PKSA-sample","title":"A sample flaw","cve":"CVE-2000-0001","link":"https://example.org/a"}]},"abandoned":[]}'),
        ]);

        [$exitCode, $printed] = $this->runCommand('mh:lint:dependencies');

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('a known vulnerability: sample/package: A sample flaw (https://example.org/a)', $printed);
    }

    public function test_an_accepted_id_reported_for_another_package_is_not_accepted(): void
    {
        Process::fake([
            ...self::clean(),
            '*npm*audit*' => Process::result(output: '{"auditReportVersion":2,"vulnerabilities":{"sample-module":{"via":["another-module",{"title":"Same id, other package","url":"https://github.com/advisories/GHSA-w3p9-g4p2-h3rr"}]}},"metadata":{"dependencies":{"total":12}}}', exitCode: 1),
        ]);

        [$exitCode, $printed] = $this->runCommand('mh:lint:dependencies');

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('The browser tests: a known vulnerability: sample-module: Same id, other package', $printed);
        $this->assertStringContainsString('Accepted but no longer reported: GHSA-w3p9-g4p2-h3rr', $printed);
    }

    public function test_an_audit_that_gives_no_report_fails(): void
    {
        Process::fake([...self::clean(), '*composer*audit*' => Process::result(output: '', errorOutput: 'The advisory database could not be reached.', exitCode: 100)]);

        [$exitCode, $printed] = $this->runCommand('mh:lint:dependencies');

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('The server: the dependencies could not be checked: composer audit gave no report (exit code 100): The advisory database could not be reached.', $printed);
    }

    public function test_a_kept_report_the_front_names_is_read_as_given_in_place_of_asking_and_one_that_found_an_advisory_still_fails(): void
    {
        $audit = ['composer', 'audit', '--locked', '--format=json', '--no-interaction', '--abandoned=ignore'];
        Process::fake([...self::clean(), '*composer*audit*' => Process::result(output: '{"advisories":{"sample/package":[{"advisoryId":"PKSA-sample","title":"A sample flaw","cve":null,"link":"https://example.org/a"}]},"abandoned":[]}')]);
        $this->runCommand('mh:lint:dependencies');
        // The databases would answer clean now; what was kept within the day is read in their place.
        Process::fake(self::clean());

        [$keptExit, $kept] = $this->runCommand('mh:lint:dependencies', ['--kept' => ['server', 'frontend', 'browserTests']]);
        Process::assertRanTimes($audit, 2);
        [$askedExit, $asked] = $this->runCommand('mh:lint:dependencies');

        $this->assertSame(1, $keptExit, $kept);
        $this->assertStringContainsString('The server: a known vulnerability: sample/package: A sample flaw', $kept);
        $this->assertSame(0, $askedExit, 'Alone, the check always asks: '.$asked);
        Process::assertRanTimes($audit, 4);
    }

    public function test_with_no_npm_the_browser_tests_are_said_not_to_be_checked_and_the_check_fails(): void
    {
        Process::fake(['*npm*--version*' => Process::result(exitCode: 127), ...self::clean(), '*composer*audit*' => Process::result(output: self::ACCEPTED_REPORT)]);

        [$exitCode, $printed] = $this->runCommand('mh:lint:dependencies');

        $this->assertSame(1, $exitCode, $printed);
        $this->assertStringContainsString('The browser tests: the dependencies could not be checked: npm is not on this machine and no report of npm audit was given', $printed);
        $this->assertSame(1, substr_count($printed, 'npm is not on this machine'), 'It is said in one line.');
        $this->assertStringNotContainsString('The browser tests: no known vulnerability', $printed);
        Process::assertDidntRun(fn (PendingProcess $process): bool => $process->command === ['npm', 'audit', '--json', '--package-lock-only']);
    }

    public function test_a_report_npm_made_elsewhere_is_judged_and_npm_is_not_run_here(): void
    {
        Process::fake(['*npm*' => Process::result(exitCode: 127), ...self::clean()]);
        $report = $this->frontend.'/npmAudit.json';
        file_put_contents($report, '{"auditReportVersion":2,"vulnerabilities":{"sample-module":{"via":[{"title":"A reported flaw","url":"https://github.com/advisories/GHSA-2222-3333-4444"}]}},"metadata":{"dependencies":{"total":12}}}');

        [$exitCode, $printed] = $this->runCommand('mh:lint:dependencies', ['--npm-report' => $report]);
        file_put_contents($report, self::NPM_CLEAN);
        [$cleanExit, $clean] = $this->runCommand('mh:lint:dependencies', ['--npm-report' => $report]);
        [$missingExit, $missing] = $this->runCommand('mh:lint:dependencies', ['--npm-report' => $this->frontend.'/none.json']);
        unlink($report);

        $this->assertSame(1, $exitCode, $printed);
        $this->assertStringContainsString('The browser tests: a known vulnerability: sample-module: A reported flaw', $printed);
        $this->assertSame(0, $cleanExit, $clean);
        $this->assertStringContainsString('The browser tests: no known vulnerability that is not accepted.', $clean);
        $this->assertSame(1, $missingExit);
        $this->assertStringContainsString('could not be read', $missing);
        Process::assertDidntRun(fn (PendingProcess $process): bool => is_array($process->command) && $process->command[0] === 'npm');
    }

    public function test_a_report_of_npm_audit_that_covers_no_packages_fails_and_says_they_were_not_checked(): void
    {
        $empty = [
            'no packages' => '{"auditReportVersion":2,"vulnerabilities":{},"metadata":{"vulnerabilities":{"total":0},"dependencies":{"prod":0,"dev":0,"total":0}}}',
            'no version' => '{"vulnerabilities":{},"metadata":{"dependencies":{"total":12}}}',
            'no metadata' => '{"vulnerabilities":{}}',
        ];
        $report = $this->frontend.'/npmAudit.json';
        Process::fake(['*npm*' => Process::result(exitCode: 127), ...self::clean()]);

        foreach ($empty as $case => $text) {
            file_put_contents($report, $text);
            [$exitCode, $printed] = $this->runCommand('mh:lint:dependencies', ['--npm-report' => $report]);

            $this->assertSame(1, $exitCode, $case);
            $this->assertStringContainsString("The browser tests: the dependencies could not be checked: npm audit gave a report that covers no packages (a report handed over): it names no audit report version or no packages it checked, so the browser tests' packages were not checked.", $printed, $case);
        }
        unlink($report);
    }

    public function test_a_frontend_with_no_composer_json_fails_and_is_never_skipped_in_silence(): void
    {
        Process::fake(self::clean());
        unlink($this->frontend.'/composer.json');

        [$exitCode, $printed] = $this->runCommand('mh:lint:dependencies');
        file_put_contents($this->frontend.'/composer.json', '{}');

        $this->assertSame(1, $exitCode, $printed);
        $this->assertStringContainsString('The frontend: the dependencies could not be checked: there is no composer.json', $printed);
    }

    public function test_an_advisory_composer_set_aside_itself_or_a_source_it_could_not_reach_fails(): void
    {
        foreach ([
            'ignored-advisories' => '{"advisories":[],"ignored-advisories":{"sample/package":[{"advisoryId":"PKSA-sample","title":"Set aside","cve":null,"link":"https://example.org/b"}]},"abandoned":[]}',
            'unreachable-repositories' => '{"advisories":[],"unreachable-repositories":["https://packages.example.org"],"abandoned":[]}',
        ] as $part => $report) {
            Process::fake([...self::clean(), '*composer*audit*' => Process::result(output: $report)]);

            [$exitCode, $printed] = $this->runCommand('mh:lint:dependencies');

            $this->assertSame(1, $exitCode, $part);
            $this->assertStringContainsString('The server: the dependencies could not be checked: composer audit reports', $printed);
            $this->assertStringContainsString($part, $printed);
            $this->assertStringNotContainsString('The server: no known vulnerability', $printed);
        }
    }

    public function test_no_composer_json_sets_an_advisory_aside_where_it_has_no_reason(): void
    {
        foreach ([base_path('composer.json'), base_path('../referenceFrontend/composer.json')] as $file) {
            $manifest = json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
            $this->assertIsArray($manifest);
            $config = is_array($manifest['config'] ?? null) ? $manifest['config'] : [];
            $this->assertArrayNotHasKey('audit', $config, "{$file} has an audit block: an advisory is accepted in AcceptedAdvisories alone, with its reason.");
        }
    }

    public function test_every_acceptance_names_its_package_and_its_reason(): void
    {
        foreach ([...AcceptedAdvisories::ACCEPTED, ...self::SAMPLE_ACCEPTED] as $id => $acceptance) {
            $this->assertMatchesRegularExpression('/^(GHSA(-[23456789cfghjmpqrvwx]{4}){3}|CVE-\d{4}-\d{4,})$/', $id);
            $this->assertNotSame('', $acceptance['package']);
            $this->assertGreaterThan(80, strlen($acceptance['reason']), $id);
        }
    }

    /**
     * The audits find nothing, and every other tool runs.
     *
     * @return array<string, FakeProcessResult>
     */
    private static function clean(): array
    {
        return [
            '*composer*audit*' => Process::result(output: '{"advisories":[],"abandoned":[]}'),
            '*npm*audit*' => Process::result(output: self::NPM_CLEAN),
            '*' => Process::result(),
        ];
    }

    /**
     * A frontend folder of the test's own, with a lock file to audit.
     */
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->frontend = sys_get_temp_dir().'/dependenciesFrontend'.bin2hex(random_bytes(4));
        mkdir($this->frontend);
        file_put_contents($this->frontend.'/composer.json', '{}');
        $this->swap(FrontendCheckout::class, new FrontendCheckout($this->app, $this->frontend));
        // The reports are kept in the test's own folder, never beside the checkout's.
        $this->swap(KeptReports::class, new KeptReports($this->app, new MockClock, $this->frontend));
        $this->swap(AcceptedAdvisories::class, new AcceptedAdvisories(self::SAMPLE_ACCEPTED));
    }

    #[\Override]
    protected function tearDown(): void
    {
        (new Filesystem)->deleteDirectory($this->frontend);
        parent::tearDown();
    }
}
