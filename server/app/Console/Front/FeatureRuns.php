<?php

declare(strict_types=1);

namespace App\Console\Front;

/**
 * The server's integration suite, `tests/Feature`, as several PHPUnit runs beside each other
 * (docs/codingStandards.md, How tests are run).
 *
 * The classes the arguments choose are dealt out across the runs by the time each took in the last run
 * ({@see TestDealer}), from the timing record kept at {@see TIMING_RECORD}, and each test of a slow class whose
 * tests run apart is dealt as a unit of its own; a run that holds such a test runs its classes' files with a
 * filter that names each class it runs whole and each test dealt apart ({@see filterOf()}). Each run is a PHPUnit process
 * with a configuration written for it in {@see FOLDER} and removed after ({@see RunConfiguration}), and a
 * world of its own, its database among them, as `tests/bootstrap.php` gives every run. Each run's whole
 * output is kept in the folder of the run's shape under {@see RUNS_FOLDER} ({@see runsFolder()}), `<n>.log`,
 * and its result line said as it ends; then one total, and every failing test named with its run's log. A run
 * of one shape clears its own folder alone, so a slow run leaves the default run's logs to be read. The JUnit
 * log each run writes is laid over the timing record. Where coverage is asked for, each run writes its
 * coverage to that folder, and `tests/mergeCoverage.php` makes the one report of them all. A run given a
 * slice runs only the slice's part of the chosen classes ({@see TestDealer::shard()}), and its coverage is
 * left in that folder for one merge of every slice's.
 */
final readonly class FeatureRuns
{
    /** The folder, from the server's, that holds what the runs write and what the command keeps of them. */
    public const string FOLDER = 'storage/testing';

    /** The folder, from the server's, that holds a folder for each shape of run: its runs' logs, JUnit logs and coverage. */
    public const string RUNS_FOLDER = self::FOLDER.'/runs';

    /** The shape of a run that names no group. */
    public const string DEFAULT_SHAPE = 'default';

    /** The timing record, from the server's folder. */
    public const string TIMING_RECORD = self::FOLDER.'/featureTiming.xml';

    /** The way back to the server's folder from {@see FOLDER}. */
    private const string BACK = '../../';

    /** The most runs the default takes, whatever the machine has. */
    public const int MOST_RUNS = 16;

    /** The suite's folder, from the server's. */
    private const string SUITE_FOLDER = 'tests/Feature';

    /** The groups whose tests run as one run whatever is asked: each is a world of its own already, or long. */
    private const array SINGLE_GROUPS = ['races', 'longRun', 'sandbox', 'stage'];

    /** The run reaches both suites: the unit suite first, as before, then the integration suite in runs. */
    public const string BOTH = 'both';

    /** The run reaches the integration suite alone. */
    public const string FEATURE = 'feature';

    /**
     * @param  Workplace  $workplace  Where PHPUnit runs.
     * @param  Terminal  $terminal  Where the front writes.
     */
    public function __construct(
        private Workplace $workplace,
        private Terminal $terminal,
    ) {}

    /**
     * The default number of runs: half the machine's processors, at most {@see MOST_RUNS}, at least one.
     *
     * @param  int  $processors  How many processors the machine has.
     */
    public static function defaultRuns(int $processors): int
    {
        return max(1, min(self::MOST_RUNS, intdiv($processors, 2)));
    }

    /**
     * Which suites the server's arguments reach in runs: {@see BOTH} for no argument, {@see FEATURE} for the
     * integration suite with its choosing options or folders under it; null to run as one PHPUnit run as
     * before: a file named, another option, the unit suite, or a group that stays one run.
     *
     * @param  list<string>  $arguments  Arguments for PHPUnit, the suite's own among them.
     */
    public static function shape(array $arguments): ?string
    {
        $suite = null;
        $folders = [];
        $other = false;
        for ($index = 0; $index < count($arguments); $index++) {
            $argument = $arguments[$index];
            $option = explode('=', $argument, 2)[0];
            if (in_array($option, ['--testsuite', '--filter', '--exclude-filter', '--group', '--exclude-group'], true)) {
                $value = $option === $argument ? ($arguments[++$index] ?? '') : explode('=', $argument, 2)[1];
                if ($option === '--testsuite') {
                    $suite = $value;
                } elseif ($option === '--group' && array_intersect(explode(',', $value), self::SINGLE_GROUPS) !== []) {
                    return null;
                } else {
                    $other = true;
                }

                continue;
            }
            if (str_starts_with($argument, '-') || str_ends_with($argument, '.php')) {
                return null;
            }
            $folders[] = rtrim($argument, '/');
        }
        $underSuite = $folders !== [] && array_filter($folders, static fn (string $folder): bool => $folder !== self::SUITE_FOLDER && ! str_starts_with($folder, self::SUITE_FOLDER.'/')) === [];
        if ($suite === TestCommand::SUITES['integration']) {
            return $folders === [] || $underSuite ? self::FEATURE : null;
        }
        if ($suite !== null) {
            return null;
        }
        if ($underSuite) {
            return self::FEATURE;
        }

        return $folders === [] && ! $other ? self::BOTH : null;
    }

    /**
     * The arguments without the suite option, for the runs, which name their own suite.
     *
     * @param  list<string>  $arguments  Arguments for PHPUnit.
     * @return list<string>
     */
    public static function withoutSuite(array $arguments): array
    {
        $kept = [];
        for ($index = 0; $index < count($arguments); $index++) {
            if ($arguments[$index] === '--testsuite') {
                $index++;
            } elseif (! str_starts_with($arguments[$index], '--testsuite=')) {
                $kept[] = $arguments[$index];
            }
        }

        return $kept;
    }

    /**
     * The folder, from the server's, of the runs of the shape the arguments ask: `runs/default` for a run that
     * names no group, else `runs/<group>`, the groups named joined by a dash, as `runs/slow`. A run clears its
     * own shape's folder alone, so what a run of another shape left stays to be read.
     *
     * @param  list<string>  $arguments  Arguments for PHPUnit.
     */
    public static function runsFolder(array $arguments): string
    {
        $groups = [];
        for ($index = 0; $index < count($arguments); $index++) {
            $option = explode('=', $arguments[$index], 2)[0];
            if ($option !== '--group') {
                continue;
            }
            $value = $option === $arguments[$index] ? ($arguments[++$index] ?? '') : explode('=', $arguments[$index], 2)[1];
            foreach (explode(',', $value) as $group) {
                $group = (string) preg_replace('/[^A-Za-z0-9_-]/', '', $group);
                if ($group !== '') {
                    $groups[] = $group;
                }
            }
        }

        return self::RUNS_FOLDER.'/'.($groups === [] ? self::DEFAULT_SHAPE : implode('-', $groups));
    }

    /**
     * Make the folders and clear what the last run of this shape left in its folder, before any run of this
     * one writes there.
     *
     * @param  string  $runsFolder  The shape's folder, from the server's ({@see runsFolder()}).
     */
    public function prepare(string $runsFolder): void
    {
        $folder = $this->workplace->root.'/server/'.$runsFolder;
        if (! is_dir($folder)) {
            mkdir($folder, 0775, true);
        }
        foreach (glob($folder.'/*.{log,xml,cov}', GLOB_BRACE) ?: [] as $file) {
            @unlink($file);
        }
    }

    /**
     * Run the chosen classes of the integration suite in runs beside each other. {@see prepare()} first.
     *
     * @param  list<string>  $arguments  Arguments for PHPUnit without the suite option: choosing options and
     *                                   folders under the suite's.
     * @param  int  $runs  How many runs at most.
     * @param  array<string, string>  $environment  Variables to set for each run.
     * @param  bool  $coverage  Whether each run writes its coverage, for one report of them all.
     * @param  string  $runsFolder  The shape's folder, from the server's ({@see runsFolder()}).
     * @param  ?array{0: int, 1: int}  $shard  The slice to run, its number and how many slices there are;
     *                                         null for every chosen class.
     * @return int Success when every run passed, else the highest exit code of a run, or Error.
     */
    public function run(array $arguments, int $runs, array $environment, bool $coverage, string $runsFolder, ?array $shard = null): int
    {
        $passedOn = [];
        $folders = [];
        for ($index = 0; $index < count($arguments); $index++) {
            if (str_starts_with($arguments[$index], '-')) {
                $passedOn[] = $arguments[$index];
                if (! str_contains($arguments[$index], '=')) {
                    $passedOn[] = $arguments[++$index] ?? '';
                }
            } else {
                $folders[] = $arguments[$index];
            }
        }
        $tests = $this->chosenTests([...($folders === [] ? ['--testsuite', TestCommand::SUITES['integration']] : $folders), ...$passedOn]);
        if ($tests === null) {
            return ExitCode::Error->value;
        }
        if ($tests === []) {
            $this->terminal->line('No test of the integration suite matches.');

            return ExitCode::Success->value;
        }
        $server = $this->workplace->root.'/server';
        $record = is_file($server.'/'.self::TIMING_RECORD) ? TestTimings::fromJunit((string) file_get_contents($server.'/'.self::TIMING_RECORD)) : TestTimings::none();
        $apart = self::chooses($passedOn) ? [] : $this->testsApart($tests);
        if ($shard !== null) {
            $tests = TestDealer::shard($tests, $shard[0], $shard[1], $apart);
            if ($tests === []) {
                $this->terminal->line("No test of the integration suite is in slice {$shard[0]} of {$shard[1]}.");

                return ExitCode::Success->value;
            }
        }
        $dealt = TestDealer::deal($tests, $record, $runs, $apart);
        $base = (string) file_get_contents($server.'/phpunit.xml');
        $stamp = getmypid().'-'.bin2hex(random_bytes(3));
        $programs = [];
        $configurations = [];
        foreach ($dealt as $place => $units) {
            $number = $place + 1;
            $configuration = self::FOLDER."/phpunit.{$stamp}.{$number}.xml";
            $files = array_values(array_unique(array_map(static fn (string $unit): string => explode('::', $unit, 2)[0], $units)));
            file_put_contents($server.'/'.$configuration, RunConfiguration::write($base, $files, self::BACK));
            $configurations[] = $server.'/'.$configuration;
            $command = ['php', 'vendor/bin/phpunit', '--configuration', $configuration, '--no-progress', ...self::filterOf($units), '--log-junit', "{$runsFolder}/{$number}.xml"];
            if ($coverage) {
                array_push($command, '--coverage-php', "{$runsFolder}/{$number}.cov");
            }
            $programs[] = ['command' => [...$command, ...$passedOn], 'folder' => 'server', 'environment' => $environment];
        }
        $this->terminal->line(sprintf('%d test classes of the integration suite in %d runs beside each other, %sdealt out by %s.', count($tests), count($programs), $shard === null ? '' : "slice {$shard[0]} of {$shard[1]}, ", $record->isEmpty() ? 'their number of tests' : 'the time each took in the last run'));
        $began = hrtime(true);
        $totals = ['Tests' => 0, 'Assertions' => 0, 'Failures' => 0, 'Errors' => 0];
        $failing = [];
        $exit = ExitCode::Success->value;
        try {
            $this->workplace->captureEach($programs, count($programs), function (int $place, ProcessOutput $result, float $seconds) use ($server, $runsFolder, &$totals, &$failing, &$exit): void {
                $number = $place + 1;
                $log = "{$runsFolder}/{$number}.log";
                file_put_contents($server.'/'.$log, $result->output);
                $plain = (string) preg_replace('/\e\[[0-9;]*m/', '', $result->output);
                $counts = self::counts($plain);
                foreach ($counts as $count => $value) {
                    $totals[$count] = ($totals[$count] ?? 0) + $value;
                }
                $line = self::resultLine($plain);
                $this->terminal->line(sprintf('Run %d: %s in %.1fs', $number, $line ?? 'ended without its counts', $seconds));
                if ($result->exitCode === 0 && $counts !== []) {
                    return;
                }
                $exit = max($exit, $result->exitCode, ExitCode::Error->value);
                $named = self::failingTests($plain);
                foreach ($named === [] ? ["run {$number}, which named no failing test"] : $named as $test) {
                    $failing[] = "{$test} (server/{$log})";
                }
            });
        } finally {
            foreach ($configurations as $configuration) {
                @unlink($configuration);
            }
        }
        $this->keepTimings($record, count($programs), $runsFolder);
        $this->terminal->line(sprintf('The integration suite ran in %d runs in %.1fs.', count($programs), (hrtime(true) - $began) / 1e9));
        $this->terminal->line(implode(', ', array_map(static fn (string $count, int $value): string => "{$count}: {$value}", array_keys($totals), $totals)).'.');
        if ($failing === []) {
            $this->terminal->line('OK');
        } else {
            $this->terminal->line('FAILURES!');
            foreach ($failing as $test) {
                $this->terminal->line('  '.$test);
            }
        }

        return $exit;
    }

    /**
     * The coverage reports of every run's coverage, HTML and `cobertura.xml`, in the server's `tests/coverage`.
     *
     * @param  array<string, string>  $environment  Variables to set for the merge.
     * @param  string  $runsFolder  The shape's folder, from the server's ({@see runsFolder()}).
     * @return int The merge's exit code.
     */
    public function mergeCoverage(array $environment, string $runsFolder): int
    {
        return $this->workplace->run(['php', 'tests/mergeCoverage.php', $runsFolder, 'tests/coverage'], 'server', $environment);
    }

    /**
     * Each chosen class's file, from the server's folder, to its chosen tests as `Class::method`, as PHPUnit
     * lists them; null where PHPUnit could not list them, whose words are then said.
     *
     * @param  list<string>  $selection  Arguments for PHPUnit that choose the tests.
     * @return ?array<string, list<string>>
     */
    private function chosenTests(array $selection): ?array
    {
        $listing = $this->workplace->capture(['php', 'vendor/bin/phpunit', '--list-tests', ...$selection]);
        if ($listing->exitCode !== 0) {
            $this->terminal->error(trim($listing->output));

            return null;
        }
        preg_match_all('/^ - Tests\\\\(Feature\\\\[\w\\\\]+)::(\w+)/m', $listing->output, $matches, PREG_SET_ORDER);
        $tests = [];
        foreach ($matches as $match) {
            $file = 'tests/'.str_replace('\\', '/', $match[1]).'.php';
            $method = 'Tests\\'.$match[1].'::'.$match[2];
            if (! in_array($method, $tests[$file] ?? [], true)) {
                $tests[$file][] = $method;
            }
        }

        return $tests;
    }

    /**
     * Whether the options passed on to every run already choose tests by name, which a run's own filter
     * would replace.
     *
     * @param  list<string>  $passedOn  The options passed on to every run.
     */
    private static function chooses(array $passedOn): bool
    {
        foreach ($passedOn as $option) {
            if (in_array(explode('=', $option, 2)[0], ['--filter', '--exclude-filter'], true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Each chosen slow class whose tests are dealt one by one, to those tests' methods
     * ({@see TestDealer::testsRunAlone()}).
     *
     * @param  array<string, list<string>>  $tests  Each chosen class's file, from the server's folder, to its tests.
     * @return array<string, list<string>>
     */
    private function testsApart(array $tests): array
    {
        $apart = [];
        foreach (array_keys($tests) as $file) {
            $alone = TestDealer::testsRunAlone((string) @file_get_contents($this->workplace->root.'/server/'.$file));
            if ($alone !== []) {
                $apart[$file] = $alone;
            }
        }

        return $apart;
    }

    /**
     * The PHPUnit filter of a run that holds a test dealt apart: each class it runs whole by its name, and each
     * test dealt apart by its class and method, so that one configuration of the run's files runs each whole
     * class and only its own tests of a class dealt apart. None where the run holds whole classes alone.
     *
     * @param  list<string>  $units  The run's units: a file, or `file::method`.
     * @return list<string>
     */
    public static function filterOf(array $units): array
    {
        if (array_filter($units, static fn (string $unit): bool => str_contains($unit, '::')) === []) {
            return [];
        }
        $names = array_map(static function (string $unit): string {
            [$file, $method] = [...explode('::', $unit, 2), null];
            $class = 'Tests\\'.str_replace('/', '\\', substr((string) $file, strlen('tests/'), -strlen('.php')));

            return preg_quote($class.'::', '/').($method === null ? '' : $method.'\\b');
        }, $units);

        return ['--filter', '/^(?:'.implode('|', $names).')/'];
    }

    /**
     * Lay each run's JUnit log over the timing record and keep it.
     *
     * @param  TestTimings  $record  The record as the run found it.
     * @param  int  $runs  How many runs there were.
     * @param  string  $runsFolder  The shape's folder, from the server's.
     */
    private function keepTimings(TestTimings $record, int $runs, string $runsFolder): void
    {
        $server = $this->workplace->root.'/server';
        for ($number = 1; $number <= $runs; $number++) {
            $junit = "{$server}/{$runsFolder}/{$number}.xml";
            if (is_file($junit)) {
                $record = $record->merge(TestTimings::fromJunit((string) file_get_contents($junit)));
            }
        }
        if (! $record->isEmpty()) {
            file_put_contents($server.'/'.self::TIMING_RECORD.'.new', $record->toJunit());
            rename($server.'/'.self::TIMING_RECORD.'.new', $server.'/'.self::TIMING_RECORD);
        }
    }

    /**
     * The counts a run ends with, by PHPUnit's own words: `OK (3 tests, 5 assertions)`, or
     * `Tests: 3, Assertions: 5, Failures: 1.`; none where the run ended before it could say them.
     *
     * @param  string  $output  The run's lines, without colors.
     * @return array<string, int>
     */
    private static function counts(string $output): array
    {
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
     * The run's result line as PHPUnit wrote it: `OK (…)` or `Tests: …`; null where it wrote none.
     *
     * @param  string  $output  The run's lines, without colors.
     */
    private static function resultLine(string $output): ?string
    {
        preg_match_all('/^(OK \(.*\)|Tests: \d+, Assertions: \d+.*\.)$/m', $output, $matches);

        return $matches[1] === [] ? null : $matches[1][count($matches[1]) - 1];
    }

    /**
     * The tests a run names in its numbered lines (`1) Tests\Feature\PagesTest::test_…`), each once.
     *
     * @param  string  $output  The run's lines, without colors.
     * @return list<string>
     */
    private static function failingTests(string $output): array
    {
        preg_match_all('/^\d+\) (Tests\\\\\S+::.+)$/m', $output, $matches);

        return array_values(array_unique(array_map(trim(...), $matches[1])));
    }
}
