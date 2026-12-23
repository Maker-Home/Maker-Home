<?php

declare(strict_types=1);

namespace App\Console\Front;

/**
 * `mh test`: the test suites, run through the front because the front chooses where they run and the
 * bootstrap sets each run up and takes it down (docs/codingStandards.md, How tests are run).
 *
 * `phpunit` runs the server's two suites, then the frontend's when it has a `phpunit.xml`, each stopping
 * the command at its failure: the server's where the database driver is, the frontend's here or in its
 * own container ({@see Workplace}). `server` or `frontend` first runs that project's suites alone. `unit`
 * and `integration` name the suites `Unit` and `Feature`. A run makes the coverage reports, HTML and
 * Cobertura XML, only with `--coverage`, where a coverage driver is there, since coverage triples the time of each test and the
 * report takes minutes more. Arguments after the suite go to PHPUnit unchanged. Without a coverage report
 * the frontend's suites, and the server's unit suite named alone, run their test classes beside each other, as the rule tests do, and end with the counts added up. The
 * server's integration suite runs as several runs beside each other, each with its own database, wherever a
 * run reaches it with no more than choosing options or folders under it ({@see FeatureRuns}): half the
 * machine's processors, at most sixteen, or as many as `--runs N` says, `--runs 1` being one run. `--shard N/K`
 * runs the Nth of K slices of it, for machines that each run one, and leaves its coverage to be merged with
 * the other slices' ({@see TestDealer::shard()}). It brings
 * `vendor/` up to the lock file first. `sandbox` runs the group of tests that call the outside systems' own test systems,
 * which no other run includes, and `stage` the group that brings the browser stage's holder up for real,
 * which no other run includes either. The server's suites handed to its container are told the host and
 * the account at the terminal as an artisan command is, since a test runs commands that record them
 * (OPS-31). `go` runs `go vet` and then `go test` over each Go program's folder, on this machine and
 * never in a container, stopping at the first failure. `e2e` hands over to the browser stage, and `all`
 * runs PHPUnit, then the Go tests, then the browser tests, stopping at the first failure. `rules` runs the
 * rule tests, the group `rules` of both projects, each test class as a run of its own, or each test of a
 * slow class where none depends on another, the runs beside each other, says one line of each as it ends, its result and time, with a failed one's lines whole
 * before it, and ends with one line: that all hold, or which failed.
 */
final readonly class TestCommand
{
    /** The words for the suites, to PHPUnit's suite names. */
    public const array SUITES = ['unit' => 'Unit', 'integration' => 'Feature'];

    /** The folders with PHPUnit suites, in the order they run. */
    private const array PROJECTS = ['server', 'referenceFrontend'];

    /** The words that run one project's suites alone, to its folder. */
    private const array PROJECT_WORDS = ['server' => 'server', 'frontend' => 'referenceFrontend'];

    /** The folders of the Go programs, in the order their tests run. */
    public const array GO_PROGRAMS = ['referenceReader', 'referenceWallDisplay', 'referenceRTSPBarcodeReader'];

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
     * The PHPUnit options, each with a value, that choose tests and that the frontend's suites run beside
     * each other take: the suite chooses only the files, and the rest are passed on to every run.
     */
    private const array CHOOSING = ['--testsuite', '--filter', '--exclude-filter', '--group', '--exclude-group'];

    /** The server's integration suite in runs beside each other. */
    private FeatureRuns $featureRuns;

    /**
     * @param  Workplace  $workplace  Where PHPUnit runs.
     * @param  HostDetails  $host  Whether this PHP has a coverage driver.
     * @param  Terminal  $terminal  Where the front writes.
     * @param  ?BrowserTestRunner  $browserTests  The browser stage, or null where there is none.
     */
    public function __construct(
        private Workplace $workplace,
        private HostDetails $host,
        private Terminal $terminal,
        private ?BrowserTestRunner $browserTests,
    ) {
        $this->featureRuns = new FeatureRuns($workplace, $terminal);
    }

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
     * @param  list<string>  $arguments  An optional project word, an optional suite word, then arguments for PHPUnit,
     *                                   `--coverage` among them asking for the coverage report and going no further.
     */
    private function phpunit(array $arguments): int
    {
        $runs = $this->takeRuns($arguments);
        $shard = $this->takeShard($arguments);
        if ($runs === null || $shard === false) {
            return ExitCode::Error->value;
        }
        $coverage = in_array('--coverage', $arguments, true);
        $arguments = array_values(array_filter($arguments, static fn (string $argument): bool => $argument !== '--coverage'));
        $only = self::PROJECT_WORDS[$arguments[0] ?? ''] ?? null;
        if ($only !== null) {
            $arguments = array_slice($arguments, 1);
        }
        $suite = self::SUITES[$arguments[0] ?? ''] ?? null;
        if ($suite !== null) {
            return $this->runSuites(['--testsuite', $suite, ...array_slice($arguments, 1)], $coverage, $only, $runs, $shard);
        }

        return $this->runSuites($arguments, $coverage, $only, $runs, $shard);
    }

    /**
     * Take `--runs N` out of the arguments: how many runs beside each other the integration suite goes in.
     * The default where it is not given is half the machine's processors ({@see FeatureRuns::defaultRuns()}).
     *
     * @param  list<string>  $arguments  The arguments, without `--runs` once taken.
     * @return ?int The number of runs; null for a value that is not a whole number above nought, which is said.
     */
    private function takeRuns(array &$arguments): ?int
    {
        $runs = FeatureRuns::defaultRuns($this->host->processorCount());
        $kept = [];
        for ($index = 0; $index < count($arguments); $index++) {
            $argument = $arguments[$index];
            if ($argument !== '--runs' && ! str_starts_with($argument, '--runs=')) {
                $kept[] = $argument;

                continue;
            }
            $value = $argument === '--runs' ? ($arguments[++$index] ?? '') : substr($argument, strlen('--runs='));
            if (preg_match('/^[1-9]\d*$/', $value) !== 1) {
                $this->terminal->error("mh test: --runs takes a whole number above nought, not '{$value}'.");

                return null;
            }
            $runs = (int) $value;
        }
        $arguments = $kept;

        return $runs;
    }

    /**
     * Take `--shard N/K` out of the arguments: the slice of the server's integration suite to run.
     *
     * @param  list<string>  $arguments  The arguments, without `--shard` once taken.
     * @return array{0: int, 1: int}|false|null The slice's number and how many slices there are; null where
     *                                          none is given; false for a value that is not a slice, which is said.
     */
    private function takeShard(array &$arguments): array|false|null
    {
        $shard = null;
        $kept = [];
        for ($index = 0; $index < count($arguments); $index++) {
            $argument = $arguments[$index];
            if ($argument !== '--shard' && ! str_starts_with($argument, '--shard=')) {
                $kept[] = $argument;

                continue;
            }
            $value = $argument === '--shard' ? ($arguments[++$index] ?? '') : substr($argument, strlen('--shard='));
            if (preg_match('#^([1-9]\d*)/([1-9]\d*)$#', $value, $match) !== 1 || (int) $match[1] > (int) $match[2]) {
                $this->terminal->error("mh test: --shard takes a slice as N/K with 1 <= N <= K, not '{$value}'.");

                return false;
            }
            $shard = [(int) $match[1], (int) $match[2]];
        }
        $arguments = $kept;

        return $shard;
    }

    /**
     * Each project's PHPUnit run, stopping at the first that fails.
     *
     * @param  list<string>  $arguments  Arguments for PHPUnit.
     * @param  bool  $coverage  Whether to ask for a coverage report.
     * @param  ?string  $only  The one project's folder to run, or null for every project.
     * @param  ?int  $runs  How many runs beside each other the server's integration suite goes in; null for
     *                      the default.
     * @param  ?array{0: int, 1: int}  $shard  The slice of the server's integration suite to run; null for all
     *                                         of it. Refused where the arguments run no part of it in runs.
     * @return int The first failing exit code, or 0.
     */
    private function runSuites(array $arguments, bool $coverage, ?string $only = null, ?int $runs = null, ?array $shard = null): int
    {
        $runs ??= FeatureRuns::defaultRuns($this->host->processorCount());
        if ($shard !== null && ($only === self::PROJECTS[1] || FeatureRuns::shape($arguments) === null)) {
            $this->terminal->error("mh test: --shard slices the server's integration suite, which these arguments do not run.");

            return ExitCode::Error->value;
        }
        $projects = array_values(array_filter(self::PROJECTS, fn (string $project): bool => ($only === null || $project === $only) && is_file($this->workplace->root.'/'.$project.'/phpunit.xml')));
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
                // Cobertura, since it is the one format GitHub's code coverage reads.
                $report = ['--coverage-html', 'tests/coverage', '--coverage-cobertura', 'tests/coverage/cobertura.xml'];
            } elseif ($coverage) {
                $this->terminal->line('This PHP has no coverage driver, so the run has no coverage report.');
            }
            $this->terminal->line("Running the {$project} suites.");
            $sliced = $project === self::PROJECTS[0] && $shard !== null;
            $shape = $project === self::PROJECTS[0] && ($runs > 1 || $sliced) ? FeatureRuns::shape($arguments) : null;
            $exit = $shape !== null ? $this->runServerInRuns($shape, $arguments, $environment, $report !== [], $runs, $sliced ? $shard : null) : null;
            $exit ??= $report === [] && $this->runsBesideEachOther($project, $arguments) ? $this->runBesideEachOther($project, $arguments, $environment) : null;
            $exit ??= $this->workplace->run(['php', 'vendor/bin/phpunit', ...$report, ...$arguments], $project, $environment);
            if ($exit !== 0) {
                return $exit;
            }
            if ($report !== [] && ! $sliced) {
                $this->terminal->line("Coverage reports: {$project}/tests/coverage/index.html and {$project}/tests/coverage/cobertura.xml");
            }
        }
        if (! $matched) {
            $this->terminal->error('mh test: no project has a test these arguments match.');

            return ExitCode::Error->value;
        }

        return ExitCode::Success->value;
    }

    /**
     * The server's suites with its integration suite in runs beside each other ({@see FeatureRuns}): for a
     * whole run the unit suite first, as it runs alone, stopping there if it fails. With coverage each writes
     * its coverage, and the one report is made of them all, unless the run is a slice, whose coverage is left
     * in the runs' folder for one merge of every slice's.
     *
     * @param  string  $shape  {@see FeatureRuns::BOTH} or {@see FeatureRuns::FEATURE}.
     * @param  list<string>  $arguments  Arguments for PHPUnit.
     * @param  array<string, string>  $environment  Variables to set for each run.
     * @param  bool  $coverage  Whether to make a coverage report.
     * @param  int  $runs  How many runs at most.
     * @param  ?array{0: int, 1: int}  $shard  The slice of the integration suite to run; null for all of it.
     * @return int The first failing exit code, or 0.
     */
    private function runServerInRuns(string $shape, array $arguments, array $environment, bool $coverage, int $runs, ?array $shard): int
    {
        $project = self::PROJECTS[0];
        $chosen = FeatureRuns::withoutSuite($arguments);
        $runsFolder = FeatureRuns::runsFolder($chosen);
        $this->featureRuns->prepare($runsFolder);
        if ($shape === FeatureRuns::BOTH) {
            $unit = ['--testsuite', self::SUITES['unit'], ...$chosen];
            $exit = $coverage
                ? $this->workplace->run(['php', 'vendor/bin/phpunit', '--coverage-php', $runsFolder.'/unit.cov', ...$unit], $project, $environment)
                : ($this->runBesideEachOther($project, $unit, $environment) ?? $this->workplace->run(['php', 'vendor/bin/phpunit', ...$unit], $project, $environment));
            if ($exit !== 0) {
                return $exit;
            }
        }
        $exit = $this->featureRuns->run($chosen, $runs, $environment, $coverage, $runsFolder, $shard);
        if ($exit !== 0 || ! $coverage) {
            return $exit;
        }
        if ($shard !== null) {
            $this->terminal->line("Coverage of this slice: server/{$runsFolder}/*.cov, merged with the other slices by tests/mergeCoverage.php.");

            return $exit;
        }

        return $this->featureRuns->mergeCoverage($environment, $runsFolder);
    }

    /**
     * Whether the arguments choose tests beyond a suite: anything but `--testsuite <name>`.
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
            $rest[] = $arguments[$index];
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
     * Whether a project's tests are run beside each other: the frontend's always, and the server's when
     * only its unit suite is asked for, since its integration suite takes a database for each run.
     *
     * @param  string  $project  The project's folder.
     * @param  list<string>  $arguments  Arguments for PHPUnit.
     */
    private function runsBesideEachOther(string $project, array $arguments): bool
    {
        if ($project !== self::PROJECTS[0]) {
            return true;
        }
        $suite = array_search('--testsuite', $arguments, true);

        return $suite !== false && ($arguments[$suite + 1] ?? null) === self::SUITES['unit'];
    }

    /**
     * A project's tests run beside each other: the test files the arguments choose, shared out into runs of
     * about equal size, as many runs as the machine has processors, each a PHPUnit run with its own world
     * (`tests/bootstrap.php`), all at once. A run that fails has its lines written whole as it ends, so one
     * run's lines never mix with another's; every run is run whatever an earlier one did. The last lines
     * add up every run's counts as PHPUnit writes them, `Tests: …, Assertions: ….`, then say `OK`, or
     * `FAILURES!` and the files of the classes that failed.
     *
     * Null where the tests are better run as one PHPUnit run: an argument other than a suite, a filter, a
     * group or a folder, which a run beside the others might not pass on rightly, a file named, or a choice
     * that holds one file.
     *
     * @param  string  $project  The project's folder.
     * @param  list<string>  $arguments  Arguments for PHPUnit.
     * @param  array<string, string>  $environment  Variables to set for each run.
     * @return ?int Success when every run passes, else the highest exit code of a run, or Error for a run
     *              that ended without its counts; null to run as one.
     */
    private function runBesideEachOther(string $project, array $arguments, array $environment): ?int
    {
        $passedOn = [];
        for ($index = 0; $index < count($arguments); $index++) {
            $argument = $arguments[$index];
            $option = explode('=', $argument, 2)[0];
            if (in_array($option, self::CHOOSING, true)) {
                $pair = $option === $argument ? [$argument, $arguments[++$index] ?? ''] : [$argument];
                if ($option !== '--testsuite') {
                    array_push($passedOn, ...$pair);
                }
            } elseif (str_starts_with($argument, '-') || str_ends_with($argument, '.php')) {
                return null;
            }
        }
        $files = $this->testFiles($project, $arguments);
        if ($files === null) {
            return ExitCode::Error->value;
        }
        if (count($files) < 2) {
            return null;
        }
        $runs = $this->shareOut($project, $files, min(count($files), $this->host->processorCount()));
        $programs = array_map(static fn (array $run): array => ['command' => ['php', 'vendor/bin/phpunit', '--no-progress', ...$passedOn, ...$run], 'folder' => $project, 'environment' => $environment], $runs);
        $atOnce = count($programs);
        $this->terminal->line(sprintf('%d test classes in %d runs, %d at once.', count($files), count($programs), $atOnce));
        $began = hrtime(true);
        $counts = ['Tests' => 0, 'Assertions' => 0];
        $failed = [];
        $exit = ExitCode::Success->value;
        $this->workplace->captureEach($programs, $atOnce, function (int $place, ProcessOutput $result, float $seconds) use ($runs, &$counts, &$failed, &$exit): void {
            $found = $this->counts($result->output);
            foreach ($found as $count => $number) {
                $counts[$count] = ($counts[$count] ?? 0) + $number;
            }
            if ($result->exitCode === 0 && $found !== []) {
                return;
            }
            // A run that ends well without saying what it ran has not shown that its tests ran.
            $exit = max($exit, $result->exitCode, ExitCode::Error->value);
            $classes = $this->failedClasses($result->output, $runs[$place]);
            array_push($failed, ...$classes);
            $this->terminal->line(sprintf('A run failed in %.1fs: %s', $seconds, implode(', ', $classes)));
            $this->terminal->line(rtrim($result->output));
        });
        $this->terminal->line(sprintf('%d test classes ran in %.1fs.', count($files), (hrtime(true) - $began) / 1e9));
        $this->terminal->line(implode(', ', array_map(static fn (string $count, int $number): string => "{$count}: {$number}", array_keys($counts), $counts)).'.');
        sort($failed);
        $this->terminal->line($failed === [] ? 'OK' : 'FAILURES! Failed: '.implode(', ', $failed).'.');

        return $exit;
    }

    /**
     * Test files shared out into runs of about equal size: largest first, each to the run that holds the
     * fewest bytes so far, a file counting one byte more than it holds so that files of no size are shared
     * out too. A file's size stands for its time well enough for the runs to end near together. A run is
     * never left without a file, which PHPUnit would take as the whole suite.
     *
     * @param  string  $project  The project's folder.
     * @param  list<string>  $files  The test files, from the project's folder.
     * @param  int  $count  How many runs; at least one.
     * @return list<list<string>> Each run's files, in the order they are listed.
     */
    private function shareOut(string $project, array $files, int $count): array
    {
        $sizes = [];
        foreach ($files as $file) {
            $sizes[$file] = (int) @filesize($this->workplace->root.'/'.$project.'/'.$file);
        }
        arsort($sizes);
        $runs = array_fill(0, max(1, $count), []);
        $held = array_fill(0, max(1, $count), 0);
        foreach ($sizes as $file => $size) {
            $lightest = (int) array_keys($held, min($held), true)[0];
            $runs[$lightest][] = (string) $file;
            $held[$lightest] += $size + 1;
        }
        $order = array_flip($files);

        return array_values(array_map(static function (array $run) use ($order): array {
            usort($run, static fn (string $one, string $other): int => $order[$one] <=> $order[$other]);

            return $run;
        }, array_filter($runs, static fn (array $run): bool => $run !== [])));
    }

    /**
     * The counts a PHPUnit run ends with, by PHPUnit's own words: `OK (3 tests, 5 assertions)`, or
     * `Tests: 3, Assertions: 5, Failures: 1.`; none where the run ended before it could say them.
     *
     * @param  string  $output  The run's lines.
     * @return array<string, int>
     */
    private function counts(string $output): array
    {
        $output = (string) preg_replace('/\e\[[0-9;]*m/', '', $output);
        if (preg_match('/^OK \((\d+) tests?, (\d+) assertions?\)/m', $output, $match) === 1) {
            return ['Tests' => (int) $match[1], 'Assertions' => (int) $match[2]];
        }
        if (preg_match('/^Tests: \d+, Assertions: \d+.*\.$/m', $output, $match) !== 1) {
            return [];
        }
        preg_match_all('/([A-Z][a-zA-Z ]*): (\d+)/', $match[0], $pairs, PREG_SET_ORDER);
        $counts = [];
        foreach ($pairs as $pair) {
            $counts[$pair[1]] = (int) $pair[2];
        }

        return $counts;
    }

    /**
     * The files of the classes a failed run names in its numbered lines (`1) Tests\Feature\PagesTest::…`),
     * as files from the project's folder where the run holds that file; every file of the run where it
     * names none, as when it stopped before it could.
     *
     * @param  string  $output  The run's lines.
     * @param  list<string>  $files  The run's files.
     * @return list<string>
     */
    private function failedClasses(string $output, array $files): array
    {
        preg_match_all('/^\d+\) Tests\\\\([\w\\\\]+?)::/m', (string) preg_replace('/\e\[[0-9;]*m/', '', $output), $matches);
        $named = [];
        foreach (array_unique($matches[1]) as $class) {
            $file = 'tests/'.str_replace('\\', '/', $class).'.php';
            $named[] = in_array($file, $files, true) ? $file : 'Tests\\'.$class;
        }

        return $named === [] ? $files : $named;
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
     * The rule tests of each project, each test class a run of its own, and each test of a slow class a run
     * of its own where no test of the class depends on another ({@see TestDealer::testsRunAlone()}), the runs beside each
     * other, as many at once as the machine has processors. Each run is a PHPUnit run with its own world, its
     * database among them (`tests/bootstrap.php`), so no two share anything. The server's slow tests that use
     * a database start first, then its other tests that use one, since they are the long ones. As each run ends its result and time are
     * written on one line, after its lines whole where it failed, so one run's lines never mix with another's; every one is run whatever an earlier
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
            $files = $this->testFiles($project, self::RULES);
            if ($files === null) {
                $failed[] = "{$project} (its rule tests could not be listed)";

                continue;
            }
            $environment = $project === 'server' ? $this->workplace->operator() : [];
            foreach ($files as $file) {
                $source = (string) @file_get_contents($this->workplace->root.'/'.$project.'/'.$file);
                $slow = TestDealer::isSlow($source);
                $place = $project !== self::PROJECTS[0] || ! str_starts_with($file, 'tests/Feature/') ? 2 : ($slow ? 0 : 1);
                $tests = TestDealer::testsRunAlone($source);
                foreach ($tests === [] ? [null] : $tests as $test) {
                    $only = $test === null ? [] : ['--filter', '/::'.$test.'\b/'];
                    $programs[$place][] = ['command' => ['php', 'vendor/bin/phpunit', '--no-progress', ...self::RULES, ...$only, $file], 'folder' => $project, 'environment' => $environment];
                    $names[$place][] = "{$project}/{$file}".($test === null ? '' : "::{$test}");
                }
            }
        }
        $programs = [...$programs[0] ?? [], ...$programs[1] ?? [], ...$programs[2] ?? []];
        $names = [...$names[0] ?? [], ...$names[1] ?? [], ...$names[2] ?? []];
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
     * Run the rule tests' runs beside each other, as many at once as the machine has processors, and write
     * one line for each as it ends, its result and time; a run that fails has its lines written whole before
     * that line, and one that holds has nothing more.
     *
     * @param  list<array{command: list<string>, folder: string, environment: array<string, string>}>  $programs  Each run's PHPUnit command.
     * @param  list<string>  $names  Each run's class file, from the checkout's root, with `::` and its test where it runs one test, in the same order.
     * @param  list<string>  $failed  What failed so far, to which each run that fails is added.
     *
     * @param-out list<string> $failed
     */
    private function runRuleTests(array $programs, array $names, array &$failed): void
    {
        $atOnce = min(count($programs), $this->host->processorCount());
        $this->terminal->line(sprintf('Running %d rule test runs, %d at once.', count($programs), $atOnce));
        $began = hrtime(true);
        $this->workplace->captureEach($programs, $atOnce, function (int $place, ProcessOutput $result, float $seconds) use ($names, &$failed): void {
            $output = rtrim($result->output);
            if ($result->exitCode !== 0 && $output !== '') {
                $this->terminal->line($output);
            }
            $this->terminal->line(sprintf('%s: %s in %.1fs', $names[$place], $result->exitCode === 0 ? 'holds' : 'failed', $seconds));
            if ($result->exitCode !== 0) {
                $failed[] = $names[$place];
            }
        });
        $this->terminal->line(sprintf('%d rule test runs ran in %.1fs.', count($programs), (hrtime(true) - $began) / 1e9));
    }

    /**
     * The files of a project's tests that the arguments choose, from its own folder, as PHPUnit lists them
     * from this checkout or from the container's; null where PHPUnit could not list them, whose words are
     * then said.
     *
     * @param  string  $project  The project's folder.
     * @param  list<string>  $selection  Arguments for PHPUnit that choose the tests.
     * @return ?list<string>
     */
    private function testFiles(string $project, array $selection): ?array
    {
        $listing = $this->workplace->capture(['php', 'vendor/bin/phpunit', '--list-test-files', ...$selection], $project);
        if ($listing->exitCode !== 0) {
            $this->terminal->error(trim($listing->output));

            return null;
        }
        $folders = array_map(static fn (string $root): string => preg_quote($root.'/'.$project.'/', '#'), [$this->workplace->root, Workplace::CONTAINER_ROOT]);
        preg_match_all('#^ - (?:'.implode('|', $folders).')(\S+\.php)$#m', $listing->output, $matches);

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
        $this->terminal->line('mh test phpunit [server|frontend] [unit|integration] [--runs N] [--shard N/K] [PHPUnit arguments]');
        $this->terminal->line('mh test go | mh test rules | mh test sandbox | mh test stage | mh test e2e [project] | mh test all');

        return $given === null ? ExitCode::Success->value : ExitCode::Error->value;
    }
}
