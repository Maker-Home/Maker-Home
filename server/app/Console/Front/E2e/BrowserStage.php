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
 * A run takes a folder of its own under `tests/e2e/runs/` and holds its two locks ({@see StageRunFolder}).
 * The server container then starts the stage's holder, `artisan mh:test:stage`, detached, under a
 * one-line shell that keeps what it writes in the folder (`holder.out`) and writes its exit code there
 * when it ends (`holder.exit`), so a holder that ends before it has said anything is noticed at once and
 * its own words are shown. The holder makes a database of its own with every migration applied, starts
 * the server, the reference frontend and a queue worker on free ports against it, and reports in the
 * folder ({@see StageStatus}). Both servers run in the server container because the browser shares that
 * container's network and reaches them on its loopback by names ending in `.localhost`, which a browser
 * counts as a secure context, as the `__Host-` cookies need; the frontend's server gets its own short
 * environment and nothing of the server's. Once the stage is up, the front lists the frontend's GET
 * routes in the server container into the folder's `routes.json`, which the phone project's guard reads
 * (tests/e2e/phone/views.spec.js). Playwright runs in a container of its own for each run
 * (`docker compose run --rm mh-playwright`), told the two addresses and the folder. The front does not
 * block on it but looks at it every tenth of a second, so a signal sent to the front alone, as a
 * harness's timeout sends one, is handled at once.
 *
 * When Playwright ends, passing or failing, or the front is interrupted, the front lets the run lock go.
 * The holder sees that, stops what it started, drops its database and reports that it stopped; the front
 * waits for that, says why when the stage had stopped by itself during the run, moves the run's HTML
 * report to `tests/e2e/report/`, removes the folder and only then lets the folder lock go. Beside the
 * report a run leaves only the stage's two logs, and it removes an earlier run's before it starts, so the
 * logs there are always the last run's. It writes nothing in either app's storage folder in the
 * checkout: the front looks at both before the stage is built and again after it is down, and a run
 * that changed them fails, naming what changed ({@see CheckoutStorage}). A front that dies without a word lets both go, so its stage still comes down, and the
 * next run removes its folder. Two runs at once share nothing: each has its own folder, database, ports
 * and Playwright container.
 *
 * The packages under `tests/e2e/node_modules/` are installed in the Playwright container whenever the
 * lock file is newer than what is installed. Every run holds a shared lock on `node_modules.lock` beside
 * them for its whole life, and an install takes it exclusively, so packages are never replaced under a
 * run that is using them, and two runs never install at once. Everything runs in the containers, whatever
 * this machine's PHP can do, since the browser must share the server container's network. What the
 * containers write into the checkout belongs to whoever owns the checkout.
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

    /** What the holder writes, kept in the run's folder. */
    public const string HOLDER_OUTPUT = 'holder.out';

    /** The holder's exit code, written in the run's folder once it has ended. */
    public const string HOLDER_EXIT = 'holder.exit';

    /** The server's log the stage publishes in the browser tests' folder, for a person to read. */
    public const string SERVER_LOG = 'serverLog';

    /** The frontend's log the stage publishes there. */
    public const string FRONTEND_LOG = 'frontendLog';

    /** The lock every run shares and an install of the packages takes alone, inside the browser tests' folder. */
    public const string PACKAGES_LOCK = 'node_modules.lock';

    /** The frontend's GET routes, as `route:list` gives them, written in the run's folder for the phone project's guard. */
    public const string ROUTES = 'routes.json';

    /**
     * Each project word of `mh test e2e`, to the Playwright projects it runs. Playwright runs the `setup`
     * project, which signs the admin and the member in once, before any project that depends on it.
     */
    public const array PROJECTS = [
        'public' => ['public'],
        'phone' => ['phone'],
        'portal' => ['portal'],
        'admin' => ['admin'],
        'tablet' => ['tablet'],
        'stage' => ['stage'],
        'signIn' => ['signIn'],
    ];

    /**
     * The shell line the holder runs under in the server container: `$1` is the run's folder. Its output
     * goes to a file there, and its exit code to another once it ends, written whole by a rename.
     */
    private const string HOLDER_SHELL = 'php artisan mh:test:stage "$1" >"$1/'.self::HOLDER_OUTPUT.'" 2>&1; '
        .'echo $? >"$1/.'.self::HOLDER_EXIT.'"; mv "$1/.'.self::HOLDER_EXIT.'" "$1/'.self::HOLDER_EXIT.'"';

    /**
     * The shell line that lists the frontend's GET routes in the server container: `$1` is the run's folder.
     * The frontend boots with an environment of its own and a storage folder inside the run's folder, so
     * nothing is written in the checkout's storage, and its routes are written whole by a rename.
     */
    private const string ROUTES_SHELL = 'S="$1/routesStorage"; mkdir -p "$S/framework/cache/data" "$S/framework/views" "$S/bootstrapCache" "$S/logs" '
        .'&& env -i PATH=/usr/local/bin:/usr/bin:/bin HOME=/tmp TMPDIR="$S" MH_ENVIRONMENT=testing LARAVEL_STORAGE_PATH="$S" '
        .'APP_SERVICES_CACHE="$S/bootstrapCache/services.php" APP_PACKAGES_CACHE="$S/bootstrapCache/packages.php" '
        .'APP_CONFIG_CACHE="$S/bootstrapCache/config.php" APP_ROUTES_CACHE="$S/bootstrapCache/routes.php" '
        .'APP_EVENTS_CACHE="$S/bootstrapCache/events.php" MH_LOG_WRITE=file MH_LOG_FILE="$S/log" '
        .'php artisan route:list --json --method=GET >"$1/.'.self::ROUTES.'" && mv "$1/.'.self::ROUTES.'" "$1/'.self::ROUTES.'"';

    /** What every run in the Playwright container is given: a home it can write, and no word from npm about itself. */
    private const array NODE_ENVIRONMENT = ['-e', 'HOME=/tmp', '-e', 'NPM_CONFIG_UPDATE_NOTIFIER=false'];

    /** How often the front looks at the stage's status and at Playwright, in microseconds. */
    private const int LOOK_EVERY = 100_000;

    /** How many of the holder's last lines are shown when it ended before its time. */
    private const int HOLDER_LINES = 20;

    /** The signals that interrupt a run. */
    private const array INTERRUPTS = [SIGINT, SIGTERM, SIGHUP];

    /**
     * @param  Workplace  $workplace  The checkout's root, and the server container's name and mount.
     * @param  ProcessRunner  $processes  How docker compose is run to its end.
     * @param  Terminal  $terminal  Where the front writes.
     * @param  float  $startSeconds  How long the stage may take to come up.
     * @param  float  $stopSeconds  How long the stage may take to come down once the run has ended.
     * @param  ProcessStarter  $starter  How Playwright's container is started without waiting for it.
     */
    public function __construct(
        private Workplace $workplace,
        private ProcessRunner $processes,
        private Terminal $terminal,
        private float $startSeconds = 300.0,
        private float $stopSeconds = 60.0,
        private ProcessStarter $starter = new SystemProcessStarter,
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
        // Held, shared, for the whole run, so no other run replaces the packages under this one.
        $packages = $this->packagesInstalled($folder);
        if ($packages === null) {
            return ExitCode::Error->value;
        }

        $this->removeLastLogs($folder);
        $storage = CheckoutStorage::look($this->workplace->root);
        $run = StageRunFolder::open($folder.'/'.self::RUNS);
        $previous = $this->catchInterrupts($run);
        $stage = null;
        $exit = ExitCode::Error->value;
        try {
            $stage = $this->startStage($run);
            if ($stage !== null) {
                $this->writeRoutes($run);
                $playwright = $this->starter->start($this->playwrightCommand($run, $stage, $projects, $passThrough), $this->workplace->root);
                while (($exit = $playwright()) === null) {
                    usleep(self::LOOK_EVERY);
                }
                if ($exit !== 0) {
                    $this->terminal->error("The browser tests failed (Playwright exited {$exit}).");
                }
            }
        } finally {
            $this->takeDown($run, $stage !== null);
            $this->restoreInterrupts($previous);
            $packages->flock(LOCK_UN);
        }
        if (! $this->checkoutUntouched($storage)) {
            return $exit === 0 ? ExitCode::Error->value : $exit;
        }

        return $exit;
    }

    /**
     * Remove the logs an earlier run published, so the ones there after this run are this run's: the
     * stage publishes the frontend's only when it wrote something.
     *
     * @param  string  $folder  The browser tests' folder.
     */
    private function removeLastLogs(string $folder): void
    {
        foreach ([self::SERVER_LOG, self::FRONTEND_LOG] as $log) {
            if (is_file($folder.'/'.$log)) {
                @unlink($folder.'/'.$log);
            }
        }
    }

    /**
     * Whether the run left the checkout's storage folders as it found them, said when it did not.
     *
     * @param  CheckoutStorage  $before  How they stood before the stage was built.
     */
    private function checkoutUntouched(CheckoutStorage $before): bool
    {
        $changes = CheckoutStorage::look($this->workplace->root)->changesSince($before);
        if ($changes === []) {
            return true;
        }
        $this->terminal->error("The browser stage wrote into the checkout's storage, which a stage never does:\n".implode("\n", $changes));

        return false;
    }

    /**
     * Take the stage down when the front is interrupted: remove the run's Playwright container if it has
     * one, and end the run as {@see run()} does. What the signal handler does before the front exits.
     *
     * @param  StageRunFolder  $run  The run.
     * @param  int  $signal  The signal received.
     * @return int The exit code the front ends with: 128 plus the signal.
     */
    public function interrupt(StageRunFolder $run, int $signal): int
    {
        $this->terminal->error('Interrupted: taking the browser stage down.');
        $container = $this->playwrightContainer($run);
        $found = $this->processes->capture(['docker', 'ps', '--all', '--quiet', '--filter', 'name=^'.$container.'$'], $this->workplace->root);
        if (trim($found->output) !== '') {
            $this->processes->capture(['docker', 'rm', '--force', $container], $this->workplace->root);
        }
        $this->takeDown($run, true);

        return 128 + $signal;
    }

    /**
     * Make sure the packages are installed, and hold the packages' lock, shared, for the run.
     *
     * A run takes the lock shared, waiting only while another installs. When the packages are older than
     * the lock file it takes the lock alone to install them: at once when no other run is going, and not
     * at all while one is, since an install deletes the packages that run is using.
     *
     * @param  string  $folder  The browser tests' folder.
     * @return ?\SplFileObject The lock, held shared; null when the packages are not in place, which has been said.
     */
    private function packagesInstalled(string $folder): ?\SplFileObject
    {
        $lock = new \SplFileObject($folder.'/'.self::PACKAGES_LOCK, 'c');
        $lock->flock(LOCK_SH);
        if ($this->packagesAreCurrent($folder)) {
            return $lock;
        }
        $lock->flock(LOCK_UN);
        if (! $lock->flock(LOCK_EX | LOCK_NB)) {
            if ($this->anotherRunIsGoing($folder.'/'.self::RUNS)) {
                $this->terminal->error('mh test e2e: the browser tests\' packages have changed and another run is using the ones installed; they are installed when no run is going. Run again once it has ended.');

                return null;
            }
            $lock->flock(LOCK_EX);
        }
        // Another run may have installed them while this one waited.
        if (! $this->packagesAreCurrent($folder)) {
            $this->terminal->line('Installing the browser tests\' packages in the Playwright container.');
            $exit = $this->processes->run(
                ['docker', 'compose', 'run', '--rm', '--no-deps', '-T', ...$this->account(), ...self::NODE_ENVIRONMENT, self::SERVICE, 'npm', 'ci', '--no-audit', '--no-fund'],
                $this->workplace->root,
            );
            if ($exit !== 0) {
                $lock->flock(LOCK_UN);
                $this->terminal->error("npm ci failed in the Playwright container (exit {$exit}); the browser tests were not run.");

                return null;
            }
        }
        $lock->flock(LOCK_SH);

        return $lock;
    }

    /**
     * Whether what is installed is as new as the lock file: asked of the disk each time.
     *
     * @param  string  $folder  The browser tests' folder.
     *
     * @phpstan-impure
     */
    private function packagesAreCurrent(string $folder): bool
    {
        $installed = $folder.'/node_modules/.package-lock.json';
        clearstatcache();

        return is_file($installed) && filemtime($installed) >= filemtime($folder.'/package-lock.json');
    }

    /**
     * Whether a run's front still holds its folder.
     *
     * @param  string  $runs  The runs' folders.
     */
    private function anotherRunIsGoing(string $runs): bool
    {
        foreach (glob($runs.'/*', GLOB_ONLYDIR) ?: [] as $folder) {
            if (preg_match(StageRunFolder::NAME_PATTERN, basename($folder)) === 1 && ! StageRunFolder::frontIsGone($folder)) {
                return true;
            }
        }

        return false;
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
            'sh', '-c', self::HOLDER_SHELL, 'holder', $this->inContainer($run),
        ], $this->workplace->root);
        if ($exit !== 0) {
            $this->terminal->error("The server container could not start the stage (exit {$exit}); is it running? docker compose up -d");

            return null;
        }
        $status = $this->awaitStatus($run, [StageState::Ready, StageState::Failed, StageState::Stopped], $this->startSeconds);
        if ($status === null) {
            $ended = $this->holderEnding($run);
            $this->terminal->error($ended ?? "The stage did not come up within {$this->startSeconds} seconds.");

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
     * Write the frontend's GET routes in the run's folder, where the phone project's guard reads them. A
     * list that cannot be made is said, and the guard then fails naming the missing file.
     *
     * @param  StageRunFolder  $run  The run.
     */
    private function writeRoutes(StageRunFolder $run): void
    {
        $exit = $this->processes->run([
            'docker', 'compose', 'exec', '-T', ...$this->account(),
            '-w', Workplace::CONTAINER_ROOT.'/referenceFrontend', Workplace::SERVICE,
            'sh', '-c', self::ROUTES_SHELL, 'routes', $this->inContainer($run),
        ], $this->workplace->root);
        if ($exit !== 0) {
            $this->terminal->error("The frontend's routes could not be listed (exit {$exit}); the phone project's guard fails without them.");
        }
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
     * End the run: let the run lock go, wait for the stage to say it has stopped and say why when it had
     * stopped by itself, keep the report, and remove the run's folder. A stage that never reported is not
     * waited for, nor one whose holder has ended.
     *
     * @param  StageRunFolder  $run  The run.
     * @param  bool  $wasUp  Whether the stage had said it was up, so a reason it gives now is news.
     */
    private function takeDown(StageRunFolder $run, bool $wasUp): void
    {
        $reported = $this->statusOf($run) !== null;
        $run->endRun();
        if ($reported) {
            $status = $this->awaitStatus($run, [StageState::Stopped], $this->stopSeconds);
            if ($status === null) {
                $this->terminal->error($this->holderEnding($run)
                    ?? "The stage did not say it had stopped within {$this->stopSeconds} seconds; it stops by itself once it sees the run has ended.");
            } elseif ($wasUp && $status->reason !== null) {
                $this->terminal->error('The stage stopped by itself: '.$status->reason);
            }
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
    }

    /**
     * Wait for the stage to reach one of some states, or for its holder to end.
     *
     * @param  StageRunFolder  $run  The run.
     * @param  list<StageState>  $states  The states waited for.
     * @param  float  $seconds  How long to wait at most.
     * @return ?StageStatus The status in one of them; null when none came in time or the holder ended
     *                      without one ({@see holderEnding()} says which).
     */
    private function awaitStatus(StageRunFolder $run, array $states, float $seconds): ?StageStatus
    {
        $deadline = microtime(true) + $seconds;
        while (true) {
            $ended = is_file($run->path.'/'.self::HOLDER_EXIT);
            $status = $this->statusOf($run);
            if ($status !== null && in_array($status->state, $states, true)) {
                return $status;
            }
            if ($ended || microtime(true) >= $deadline) {
                return null;
            }
            usleep(self::LOOK_EVERY);
        }
    }

    /**
     * What to tell a person when the holder has ended: its exit code and its last lines.
     *
     * @param  StageRunFolder  $run  The run.
     * @return ?string Null while the holder runs.
     */
    private function holderEnding(StageRunFolder $run): ?string
    {
        $exit = @file_get_contents($run->path.'/'.self::HOLDER_EXIT);
        if ($exit === false) {
            return null;
        }
        $written = (string) @file_get_contents($run->path.'/'.self::HOLDER_OUTPUT);
        $lines = array_slice(array_values(array_filter(explode("\n", $written), static fn (string $line): bool => trim($line) !== '')), -self::HOLDER_LINES);

        return 'The stage\'s holder ended (exit '.trim($exit).") without saying the stage was up or had stopped; it wrote:\n"
            .($lines === [] ? '(nothing)' : implode("\n", $lines));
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
                exit($this->interrupt($run, $received));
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
