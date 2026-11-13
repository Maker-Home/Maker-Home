<?php

declare(strict_types=1);

namespace App\Console\Front\E2e;

use App\Console\Front\BrowserTestRunner;
use App\Console\Front\ExitCode;
use App\Console\Front\ProcessRunner;
use App\Console\Front\Terminal;
use App\Console\Front\Workplace;

/**
 * `mh test e2e [project]`: the browser tests, on a stage of their own that is built for the run and
 * taken down after it (docs/codingStandards.md, Browser tests; docs/design.md OPS-27, R41).
 *
 * A run takes a folder of its own under `tests/e2e/runs/` and holds its lock ({@see StageRunFolder}).
 * The server container then starts the stage's holder, `artisan mh:test:stage`, detached: it makes a
 * database of its own with every migration applied, starts the server, the reference frontend and a
 * queue worker on free ports against it, and reports in the folder ({@see StageStatus}). Both servers
 * run in the server container because the browser shares that container's network and reaches them on
 * its loopback by names ending in `.localhost`, which a browser counts as a secure context, as the
 * `__Host-` cookies need; the frontend's server gets its own short environment and nothing of the
 * server's. Playwright runs in a container of its own for each run (`docker compose run --rm
 * mh-playwright`), told the two addresses and the folder.
 *
 * When Playwright ends, passing or failing, or the front is interrupted, the front lets the lock go. The
 * holder sees that, stops what it started, drops its database and reports that it stopped; the front
 * waits for that, moves the run's HTML report to `tests/e2e/report/`, the one thing a run leaves, and
 * removes the folder. A front that dies without a word lets the lock go too, so its stage still comes
 * down, and the next run removes its folder. Two runs at once share nothing: each has its own folder,
 * database, ports and Playwright container.
 *
 * The packages under `tests/e2e/node_modules/` are installed in the Playwright container whenever the
 * lock file is newer than what is installed. Everything runs in the containers, whatever this machine's
 * PHP can do, since the browser must share the server container's network. What the containers write
 * into the checkout belongs to whoever owns the checkout.
 */
final readonly class BrowserStage implements BrowserTestRunner
{
    /** The browser tests' folder, from the checkout's root. */
    public const string FOLDER = 'tests/e2e';

    /** The runs' folders, inside it. */
    public const string RUNS = 'runs';

    /** Where the last run's report is kept, inside it. */
    public const string REPORT = 'report';

    /** The Playwright service, as the compose files name it. */
    public const string SERVICE = 'mh-playwright';

    /** Each project word of `mh test e2e`, to the Playwright projects it runs. */
    public const array PROJECTS = [
        'public' => ['public', 'publicPhone'],
        'portal' => ['portal'],
        'admin' => ['admin'],
        'tablet' => ['tablet'],
        'stage' => ['stage'],
    ];

    /** What every run in the Playwright container is given: a home it can write, and no word from npm about itself. */
    private const array NODE_ENVIRONMENT = ['-e', 'HOME=/tmp', '-e', 'NPM_CONFIG_UPDATE_NOTIFIER=false'];

    /** How often the front looks at the stage's status, in microseconds. */
    private const int LOOK_EVERY = 100_000;

    /** The signals that interrupt a run. */
    private const array INTERRUPTS = [SIGINT, SIGTERM, SIGHUP];

    /**
     * @param  Workplace  $workplace  The checkout's root, and the server container's name and mount.
     * @param  ProcessRunner  $processes  How docker compose is run.
     * @param  Terminal  $terminal  Where the front writes.
     * @param  float  $startSeconds  How long the stage may take to come up.
     * @param  float  $stopSeconds  How long the stage may take to come down once the run has ended.
     */
    public function __construct(
        private Workplace $workplace,
        private ProcessRunner $processes,
        private Terminal $terminal,
        private float $startSeconds = 300.0,
        private float $stopSeconds = 60.0,
    ) {}

    /**
     * Build the stage, run Playwright on it and take the stage down, whatever Playwright does.
     *
     * @param  ?string  $project  A project word of {@see PROJECTS}; every project when null.
     * @param  list<string>  $passThrough  Further arguments for Playwright.
     * @return int Playwright's exit code, or Error when the stage could not be built.
     */
    #[\Override]
    public function run(?string $project, array $passThrough): int
    {
        $projects = $project === null ? [] : (self::PROJECTS[$project] ?? null);
        if ($projects === null) {
            $this->terminal->error("mh test e2e: there is no browser project '{$project}'. The projects are ".implode(', ', array_keys(self::PROJECTS)).'.');

            return ExitCode::Error->value;
        }
        $folder = $this->workplace->root.'/'.self::FOLDER;
        if (! is_file($folder.'/playwright.config.js')) {
            $this->terminal->error('mh test e2e: '.self::FOLDER.'/playwright.config.js is missing.');

            return ExitCode::Error->value;
        }
        if (! $this->packagesInstalled($folder)) {
            return ExitCode::Error->value;
        }

        $run = StageRunFolder::open($folder.'/'.self::RUNS);
        $previous = $this->catchInterrupts($run);
        try {
            $stage = $this->startStage($run);
            if ($stage === null) {
                return ExitCode::Error->value;
            }
            $exit = $this->processes->run($this->playwrightCommand($run, $stage, $projects, $passThrough), $this->workplace->root);
            if ($exit !== 0) {
                $this->terminal->error("The browser tests failed (Playwright exited {$exit}).");
            }

            return $exit;
        } finally {
            $this->takeDown($run);
            $this->restoreInterrupts($previous);
        }
    }

    /**
     * Install the packages when the lock file is newer than what is installed.
     *
     * @param  string  $folder  The browser tests' folder.
     * @return bool Whether the packages are in place.
     */
    private function packagesInstalled(string $folder): bool
    {
        $installed = $folder.'/node_modules/.package-lock.json';
        if (is_file($installed) && filemtime($installed) >= filemtime($folder.'/package-lock.json')) {
            return true;
        }
        $this->terminal->line('Installing the browser tests\' packages in the Playwright container.');
        $exit = $this->processes->run(
            ['docker', 'compose', 'run', '--rm', '--no-deps', '-T', ...$this->account(), ...self::NODE_ENVIRONMENT, self::SERVICE, 'npm', 'ci', '--no-audit', '--no-fund'],
            $this->workplace->root,
        );
        if ($exit !== 0) {
            $this->terminal->error("npm ci failed in the Playwright container (exit {$exit}); the browser tests were not run.");

            return false;
        }

        return true;
    }

    /**
     * Have the server container start the stage's holder, and wait for it to say the stage is up.
     *
     * @param  StageRunFolder  $run  The run.
     * @return ?StageStatus The ready stage; null when it could not be built, which has been said.
     */
    private function startStage(StageRunFolder $run): ?StageStatus
    {
        $this->terminal->line('Building the browser stage: a database of its own, the server, the frontend and a worker.');
        $exit = $this->processes->run([
            'docker', 'compose', 'exec', '-d', '-T', ...$this->account(),
            '-e', 'HOME=/tmp', '-e', 'MH_IN_CONTAINER=1', '-w', Workplace::CONTAINER_ROOT.'/server', Workplace::SERVICE,
            'php', 'artisan', 'mh:test:stage', $this->inContainer($run),
        ], $this->workplace->root);
        if ($exit !== 0) {
            $this->terminal->error("The server container could not start the stage (exit {$exit}); is it running? docker compose up -d");

            return null;
        }
        $status = $this->awaitStatus($run, [StageState::Ready, StageState::Failed, StageState::Stopped], $this->startSeconds);
        if ($status === null) {
            $this->terminal->error("The stage did not come up within {$this->startSeconds} seconds.");

            return null;
        }
        if ($status->state !== StageState::Ready || $status->serverUrl === null || $status->frontendUrl === null) {
            $this->terminal->error('The stage could not be built: '.($status->reason ?? 'the holder gave no reason').'.');

            return null;
        }
        $this->terminal->line("The stage is up: the frontend at {$status->frontendUrl}, the server at {$status->serverUrl}.");

        return $status;
    }

    /**
     * Playwright's run in a container of its own, removed when it ends.
     *
     * @param  StageRunFolder  $run  The run.
     * @param  StageStatus  $stage  The ready stage.
     * @param  list<string>  $projects  The Playwright projects; every one when empty.
     * @param  list<string>  $passThrough  Further arguments for Playwright.
     * @return list<string>
     */
    private function playwrightCommand(StageRunFolder $run, StageStatus $stage, array $projects, array $passThrough): array
    {
        $chosen = [];
        foreach ($projects as $projectName) {
            array_push($chosen, '--project', $projectName);
        }

        return [
            'docker', 'compose', 'run', '--rm', '--no-deps', '-T', '--name', $this->playwrightContainer($run), ...$this->account(),
            ...self::NODE_ENVIRONMENT,
            '-e', 'MH_E2E_RUN_FOLDER='.$this->inContainer($run),
            '-e', 'MH_E2E_FRONTEND_URL='.$stage->frontendUrl,
            '-e', 'MH_E2E_SERVER_URL='.$stage->serverUrl,
            self::SERVICE, 'npx', 'playwright', 'test', ...$chosen, ...$passThrough,
        ];
    }

    /**
     * End the run: let the lock go, wait for the stage to say it has stopped, keep the report and remove
     * the run's folder. A stage that never reported is not waited for.
     *
     * @param  StageRunFolder  $run  The run.
     */
    private function takeDown(StageRunFolder $run): void
    {
        $reported = $this->statusOf($run) !== null;
        $run->release();
        if ($reported && $this->awaitStatus($run, [StageState::Stopped], $this->stopSeconds) === null) {
            $this->terminal->error("The stage did not say it had stopped within {$this->stopSeconds} seconds; it stops by itself once it sees the run has ended.");
        }
        $report = $run->path.'/'.self::REPORT;
        if (is_dir($report)) {
            $kept = $this->workplace->root.'/'.self::FOLDER.'/'.self::REPORT;
            StageRunFolder::removeTree($kept);
            if (@rename($report, $kept)) {
                $this->terminal->line('The report: '.self::FOLDER.'/'.self::REPORT.'/index.html');
            }
        }
        $run->remove();
        // The runs' folder goes too once no run is left in it; another run's folder keeps it.
        @rmdir(dirname($run->path));
    }

    /**
     * Wait for the stage to reach one of some states.
     *
     * @param  StageRunFolder  $run  The run.
     * @param  list<StageState>  $states  The states waited for.
     * @param  float  $seconds  How long to wait at most.
     * @return ?StageStatus The status in one of them; null when none came in time.
     */
    private function awaitStatus(StageRunFolder $run, array $states, float $seconds): ?StageStatus
    {
        $deadline = microtime(true) + $seconds;
        while (true) {
            $status = $this->statusOf($run);
            if ($status !== null && in_array($status->state, $states, true)) {
                return $status;
            }
            if (microtime(true) >= $deadline) {
                return null;
            }
            usleep(self::LOOK_EVERY);
        }
    }

    /**
     * What the holder last said; a file that is not a status counts as nothing said.
     *
     * @param  StageRunFolder  $run  The run.
     */
    private function statusOf(StageRunFolder $run): ?StageStatus
    {
        try {
            return StageStatus::read($run->path);
        } catch (\UnexpectedValueException) {
            return null;
        }
    }

    /**
     * Take the stage down when the front is interrupted, before it exits, where the platform has signals.
     *
     * @param  StageRunFolder  $run  The run.
     * @return array<int, mixed> Each signal's handler before, to put back.
     */
    private function catchInterrupts(StageRunFolder $run): array
    {
        if (! function_exists('pcntl_signal')) {
            return [];
        }
        pcntl_async_signals(true);
        $previous = [];
        foreach (self::INTERRUPTS as $signal) {
            $previous[$signal] = pcntl_signal_get_handler($signal);
            pcntl_signal($signal, function (int $received) use ($run): never {
                $this->terminal->error('Interrupted: taking the browser stage down.');
                $container = $this->playwrightContainer($run);
                $found = $this->processes->capture(['docker', 'ps', '--all', '--quiet', '--filter', 'name=^'.$container.'$'], $this->workplace->root);
                if (trim($found->output) !== '') {
                    $this->processes->capture(['docker', 'rm', '--force', $container], $this->workplace->root);
                }
                $this->takeDown($run);
                exit(128 + $received);
            });
        }

        return $previous;
    }

    /**
     * Put back the handlers the front had before the run.
     *
     * @param  array<int, mixed>  $previous  Each signal's handler before.
     */
    private function restoreInterrupts(array $previous): void
    {
        foreach ($previous as $signal => $handler) {
            pcntl_signal($signal, is_callable($handler) || is_int($handler) ? $handler : SIG_DFL);
        }
    }

    /**
     * The run's folder as the containers see it.
     *
     * @param  StageRunFolder  $run  The run.
     */
    private function inContainer(StageRunFolder $run): string
    {
        return Workplace::CONTAINER_ROOT.'/'.self::FOLDER.'/'.self::RUNS.'/'.$run->name;
    }

    /**
     * The name of the run's Playwright container.
     *
     * @param  StageRunFolder  $run  The run.
     */
    private function playwrightContainer(StageRunFolder $run): string
    {
        return 'makerhome-e2e-'.$run->name;
    }

    /**
     * The account the containers run as: the checkout's owner, so what they write stays theirs.
     *
     * @return list<string>
     */
    private function account(): array
    {
        $owner = @fileowner($this->workplace->root);
        $group = @filegroup($this->workplace->root);

        return $owner === false || $group === false ? [] : ['--user', $owner.':'.$group];
    }
}
