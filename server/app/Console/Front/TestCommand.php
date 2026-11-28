<?php

declare(strict_types=1);

namespace App\Console\Front;

/**
 * `mh test`: the test suites, run through the front because the front chooses where they run and the
 * bootstrap sets each run up and takes it down (docs/codingStandards.md, How tests are run).
 *
 * `phpunit` runs the server's two suites, then the frontend's when it has a `phpunit.xml`, each stopping
 * the command at its failure: the server's where the database driver is, the frontend's here or in its
 * own container ({@see Workplace}). `unit` and `integration` name the suites `Unit` and `Feature`. The whole run asks for a coverage report when a coverage driver
 * is there; a named suite runs without one. Arguments after the suite go to PHPUnit unchanged. It brings
 * `vendor/` up to the lock file first. `sandbox` runs the group of tests that call the outside systems' own test systems,
 * which no other run includes, and `stage` the group that brings the browser stage's holder up for real,
 * which no other run includes either. The server's suites handed to its container are told the host and
 * the account at the terminal as an artisan command is, since a test runs commands that record them
 * (OPS-31). `go` runs `go vet` and then `go test` over each Go program's folder, on this machine and
 * never in a container, stopping at the first failure. `e2e` hands over to the browser stage, and `all`
 * runs PHPUnit, then the Go tests, then the browser tests, stopping at the first failure. `rules` runs the
 * rule tests, the group `rules` of both projects, each test class as a run of its own, the runs beside
 * each other, says each one's lines whole and its time as it ends, and ends with one line: that all hold,
 * or which failed.
 */
final readonly class TestCommand
{
    /** The words for the suites, to PHPUnit's suite names. */
    public const array SUITES = ['unit' => 'Unit', 'integration' => 'Feature'];

    /** The folders with PHPUnit suites, in the order they run. */
    private const array PROJECTS = ['server', 'referenceFrontend'];

    /** The folders of the Go programs, in the order their tests run. */
    public const array GO_PROGRAMS = ['referenceReader', 'referenceWallDisplay'];

    /** The Go commands run in each Go program's folder, in order. */
    private const array GO_COMMANDS = [['go', 'vet', './...'], ['go', 'test', './...']];

    /**
     * What chooses the rule tests: the group `rules`, whatever other group a test is in. Naming a group to
     * leave out replaces the groups a project's configuration leaves out, `slow` among them, so only the two
     * whose tests need what a rule test never has are named: the outside systems' test systems and a
     * browser stage.
     */
    private const array RULES = ['--group', 'rules', '--exclude-group', 'sandbox', '--exclude-group', 'stage'];

    /**
     * @param  Workplace  $workplace  Where PHPUnit runs.
     * @param  HostFacts  $host  Whether this PHP has a coverage driver.
     * @param  Terminal  $terminal  Where the front writes.
     * @param  ?BrowserTestRunner  $browserTests  The browser stage, or null where there is none.
     */
    public function __construct(
        private Workplace $workplace,
        private HostFacts $host,
        private Terminal $terminal,
        private ?BrowserTestRunner $browserTests,
    ) {}

    /**
     * Run one of the test commands.
     *
     * @param  list<string>  $arguments  Everything after `mh test`.
     * @return int The runner's exit code.
     */
    public function run(array $arguments): int
    {
        $command = $arguments[0] ?? null;
        $rest = array_slice($arguments, 1);

        return match ($command) {
            'phpunit' => $this->phpunit($rest),
            'sandbox' => $this->runSuites(['--group', 'sandbox', ...$rest], false),
            'stage' => $this->runSuites(['--group', 'stage', ...$rest], false),
            'go' => $this->go(),
            'rules' => $this->rules(),
            'e2e' => $this->browser($rest),
            'all' => $this->all(),
            default => $this->usage($command),
        };
    }

    /**
     * The PHPUnit suites.
     *
     * @param  list<string>  $arguments  An optional suite word, then arguments for PHPUnit.
     */
    private function phpunit(array $arguments): int
    {
        $suite = self::SUITES[$arguments[0] ?? ''] ?? null;
        if ($suite !== null) {
            return $this->runSuites(['--testsuite', $suite, ...array_slice($arguments, 1)], false);
        }

        return $this->runSuites($arguments, ! in_array('--no-coverage', $arguments, true));
    }

    /**
     * Each project's PHPUnit run, stopping at the first that fails.
     *
     * @param  list<string>  $arguments  Arguments for PHPUnit.
     * @param  bool  $coverage  Whether to ask for a coverage report.
     * @return int The first failing exit code, or 0.
     */
    private function runSuites(array $arguments, bool $coverage): int
    {
        $projects = array_values(array_filter(self::PROJECTS, fn (string $project): bool => is_file($this->workplace->root.'/'.$project.'/phpunit.xml')));
        $narrowed = count($projects) > 1 && $this->narrows($arguments);
        $matched = false;
        foreach ($projects as $project) {
            $this->bringPackagesUpToDate($project);
            if ($narrowed && ! $this->holdsAMatch($project, $arguments)) {
                continue;
            }
            $matched = true;
            $environment = $project === 'server' ? $this->workplace->operator() : [];
            $report = [];
            if ($coverage && ($this->workplace->usesContainerFor($project) || $this->host->hasExtension('xdebug') || $this->host->hasExtension('pcov'))) {
                $environment['XDEBUG_MODE'] = 'coverage';
                $report = ['--coverage-html', 'tests/coverage', '--coverage-text'];
            } elseif ($coverage) {
                $this->terminal->line('This PHP has no coverage driver, so the run has no coverage report.');
            }
            $this->terminal->line("Running the {$project} suites.");
            $exit = $this->workplace->run(['php', 'vendor/bin/phpunit', ...$report, ...$arguments], $project, $environment);
            if ($exit !== 0) {
                return $exit;
            }
            if ($report !== []) {
                $this->terminal->line("Coverage report: {$project}/tests/coverage/index.html");
            }
        }
        if (! $matched) {
            $this->terminal->error('mh test: no project has a test these arguments match.');

            return ExitCode::Error->value;
        }

        return ExitCode::Success->value;
    }

    /**
     * Whether the arguments choose tests beyond a suite: anything but `--testsuite <name>` and
     * `--no-coverage`.
     *
     * @param  list<string>  $arguments  Arguments for PHPUnit.
     */
    private function narrows(array $arguments): bool
    {
        $rest = [];
        for ($index = 0; $index < count($arguments); $index++) {
            if ($arguments[$index] === '--testsuite') {
                $index++;

                continue;
            }
            if ($arguments[$index] !== '--no-coverage') {
                $rest[] = $arguments[$index];
            }
        }

        return $rest !== [];
    }

    /**
     * Whether a project holds a test the arguments match, by asking PHPUnit for the list. A project
     * PHPUnit cannot list for these arguments (a path it does not have) holds none. A skipped project is
     * said on the terminal.
     *
     * @param  string  $project  The project's folder.
     * @param  list<string>  $arguments  Arguments for PHPUnit.
     */
    private function holdsAMatch(string $project, array $arguments): bool
    {
        $listing = $this->workplace->capture(['php', 'vendor/bin/phpunit', '--list-tests', ...$arguments], $project);
        if ($listing->exitCode === 0 && preg_match('/^ - /m', $listing->output) === 1) {
            return true;
        }
        $lines = array_values(array_filter(array_map(trim(...), explode("\n", $listing->output)), static fn (string $line): bool => $line !== ''));
        $why = $listing->exitCode === 0 || $lines === [] ? '' : ' ('.$lines[count($lines) - 1].')';
        $this->terminal->line("No test in {$project} matches; its suites were skipped{$why}.");

        return false;
    }

    /**
     * Install a project's packages when its lock file is newer than what is installed.
     *
     * @param  string  $project  The project's folder.
     */
    private function bringPackagesUpToDate(string $project): void
    {
        $folder = $this->workplace->root.'/'.$project;
        $lock = $folder.'/composer.lock';
        $installed = $folder.'/vendor/composer/installed.json';
        if (! is_file($lock) || (is_file($installed) && filemtime($installed) >= filemtime($lock))) {
            return;
        }
        $this->terminal->line("{$project}/composer.lock is newer than {$project}/vendor; installing.");
        $exit = $this->workplace->run(['composer', 'install', '--no-interaction'], $project);
        if ($exit !== 0) {
            $this->terminal->error("composer install failed in {$project}/ (exit {$exit}); the run may use old packages.");

            return;
        }
        // An install that changes nothing leaves installed.json as it was, so mark the packages as
        // matching the lock file, or every later run would install again.
        if (is_file($installed)) {
            touch($installed);
        }
    }

    /**
     * The rule tests of each project, each test class a run of its own, the runs beside each other, as many
     * at once as the machine has processors. Each run is a PHPUnit run with its own world, its database
     * among them (`tests/bootstrap.php`), so no two share anything. The server's tests that use a database
     * start first, since they are the long ones. As each run ends its lines are written whole, then its
     * result and time, so one run's lines never mix with another's; every one is run whatever an earlier
     * one did, and one line at the end says whether all hold.
     *
     * @return int Success when every rule test holds, Error otherwise.
     */
    private function rules(): int
    {
        $failed = [];
        $programs = [];
        $names = [];
        foreach (self::PROJECTS as $project) {
            if (! is_file($this->workplace->root.'/'.$project.'/phpunit.xml')) {
                continue;
            }
            $this->bringPackagesUpToDate($project);
            $files = $this->ruleTestFiles($project);
            if ($files === null) {
                $failed[] = "{$project} (its rule tests could not be listed)";

                continue;
            }
            $environment = $project === 'server' ? $this->workplace->operator() : [];
            foreach ($files as $file) {
                $first = $project === self::PROJECTS[0] && str_starts_with($file, 'tests/Feature/');
                $programs[$first ? 0 : 1][] = ['command' => ['php', 'vendor/bin/phpunit', '--no-progress', ...self::RULES, $file], 'folder' => $project, 'environment' => $environment];
                $names[$first ? 0 : 1][] = "{$project}/{$file}";
            }
        }
        $programs = [...$programs[0] ?? [], ...$programs[1] ?? []];
        $names = [...$names[0] ?? [], ...$names[1] ?? []];
        if ($programs === [] && $failed === []) {
            $this->terminal->line('mh test rules: no project has a rule test.');

            return ExitCode::Error->value;
        }
        if ($programs !== []) {
            $this->runRuleTests($programs, $names, $failed);
        }
        if ($failed !== []) {
            $this->terminal->line('mh test rules: failed: '.implode(', ', $failed).'.');

            return ExitCode::Error->value;
        }
        $this->terminal->line('mh test rules: all hold.');

        return ExitCode::Success->value;
    }

    /**
     * Run the rule test classes beside each other, as many at once as the machine has processors, and
     * write each one's lines whole, then its result and time, as it ends.
     *
     * @param  list<array{command: list<string>, folder: string, environment: array<string, string>}>  $programs  Each class's PHPUnit run.
     * @param  list<string>  $names  Each class's file, from the checkout's root, in the same order.
     * @param  list<string>  $failed  What failed so far, to which each class that fails is added.
     *
     * @param-out list<string> $failed
     */
    private function runRuleTests(array $programs, array $names, array &$failed): void
    {
        $atOnce = min(count($programs), $this->host->processorCount());
        $this->terminal->line(sprintf('Running %d rule test classes, %d at once.', count($programs), $atOnce));
        $began = hrtime(true);
        $this->workplace->captureEach($programs, $atOnce, function (int $place, ProcessOutput $result, float $seconds) use ($names, &$failed): void {
            $this->terminal->line("Rule test {$names[$place]}");
            $output = rtrim($result->output);
            if ($output !== '') {
                $this->terminal->line($output);
            }
            $this->terminal->line(sprintf('%s: %s in %.1fs', $names[$place], $result->exitCode === 0 ? 'holds' : 'failed', $seconds));
            if ($result->exitCode !== 0) {
                $failed[] = $names[$place];
            }
        });
        $this->terminal->line(sprintf('%d rule test classes ran in %.1fs.', count($programs), (hrtime(true) - $began) / 1e9));
    }

    /**
     * The files of a project's rule tests, from its own folder, as PHPUnit lists them; null where PHPUnit
     * could not list them, whose words are then said.
     *
     * @param  string  $project  The project's folder.
     * @return ?list<string>
     */
    private function ruleTestFiles(string $project): ?array
    {
        $listing = $this->workplace->capture(['php', 'vendor/bin/phpunit', '--list-test-files', ...self::RULES], $project);
        if ($listing->exitCode !== 0) {
            $this->terminal->error(trim($listing->output));

            return null;
        }
        preg_match_all('#^ - .*?/(tests/\S+\.php)$#m', $listing->output, $matches);

        return $matches[1];
    }

    /**
     * PHPUnit without coverage, then the Go tests, then the browser tests.
     */
    private function all(): int
    {
        $exit = $this->runSuites([], false);
        if ($exit !== 0) {
            $this->terminal->error('PHPUnit failed; the browser tests were not run.');

            return $exit;
        }
        $exit = $this->go();
        if ($exit !== 0) {
            $this->terminal->error('The Go tests failed; the browser tests were not run.');

            return $exit;
        }

        return $this->browser([]);
    }

    /**
     * `go vet` and then `go test` in each Go program's folder, on this machine, stopping at the first
     * failure. A folder without a `go.mod` is skipped, and said to be.
     *
     * @return int The first failing exit code, or 0.
     */
    private function go(): int
    {
        if (! $this->goIsInstalled()) {
            $this->terminal->error('Go is not installed on this machine. Install Go 1.26 or later to run the Go programs\' tests.');

            return ExitCode::Error->value;
        }
        foreach (self::GO_PROGRAMS as $program) {
            if (! is_file($this->workplace->root.'/'.$program.'/go.mod')) {
                $this->terminal->line("Go: {$program} has no go.mod; skipped.");

                continue;
            }
            $this->terminal->line("Go: {$program}");
            foreach (self::GO_COMMANDS as $command) {
                $exit = $this->workplace->runHere($command, $program);
                if ($exit !== 0) {
                    return $exit;
                }
            }
        }

        return ExitCode::Success->value;
    }

    /**
     * Whether a `go` program is on this machine's path: an executable file named `go` in one of the
     * folders `PATH` lists.
     */
    private function goIsInstalled(): bool
    {
        foreach (explode(PATH_SEPARATOR, $this->host->variable('PATH') ?? '') as $folder) {
            $program = $folder.'/go';
            if ($folder !== '' && is_file($program) && is_executable($program)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The browser tests, through the browser stage.
     *
     * @param  list<string>  $arguments  An optional project, then arguments for Playwright.
     */
    private function browser(array $arguments): int
    {
        if ($this->browserTests === null) {
            $this->terminal->error('mh test e2e: this checkout has no browser stage.');

            return ExitCode::Error->value;
        }
        $project = null;
        if (isset($arguments[0]) && ! str_starts_with($arguments[0], '-')) {
            $project = $arguments[0];
            $arguments = array_slice($arguments, 1);
        }

        return $this->browserTests->run($project, $arguments);
    }

    /**
     * Say how the command is used.
     *
     * @param  ?string  $given  What was given instead of a test command; null for nothing.
     * @return int Success when nothing was given, Error for a word that is not a test command.
     */
    private function usage(?string $given): int
    {
        if ($given !== null) {
            $this->terminal->error("mh test: there is no test command '{$given}'.");
        }
        $this->terminal->line('mh test phpunit [unit|integration] [PHPUnit arguments]');
        $this->terminal->line('mh test go | mh test rules | mh test sandbox | mh test stage | mh test e2e [project] | mh test all');

        return $given === null ? ExitCode::Success->value : ExitCode::Error->value;
    }
}
