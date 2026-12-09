<?php

declare(strict_types=1);

namespace App\Console\Front;

use App\Enums\EnvironmentName;
use Psr\Clock\ClockInterface;

/**
 * `mh update`: pull the code, install the packages, apply the pending migrations and restart what does
 * not pick new code up by itself (docs/design.md OPS-5), and in production first take a backup and
 * record the version it leaves, so the previous version can be restored, and build the routes, the views
 * and the server's compiled catalogue.
 *
 * Each step stops the update when it fails, leaving the steps before it done. Whether this is production
 * is read by the one reader of `MH_ENVIRONMENT` ({@see EnvironmentName}), so an unset or unknown value is
 * production here as everywhere: on a production host from the host's own environment file
 * ({@see Workplace::productionEnvironment()}), so no container need be running, as the failure of the
 * step that makes mh-server again can leave it; elsewhere asked of the server's PHP, where it runs (here
 * on a server, in the container on a developer's machine). The front's own shell is never asked, since a
 * developer's has no such variable.
 *
 * The update names no person (OPS-31), from the menu or the terminal: its record names who ran it as the
 * operating-system account at the terminal and the host ({@see Workplace::operatorAt()}), with the
 * system admin's own account where `mh` switched to the service account for them. In production its first
 * step is a backup, made by `mh backup run` before anything changes, with the code that made the data.
 * One update runs at a time: the whole of a production update holds an exclusive lock on
 * {@see LOCK_FILE}, and a second one started meanwhile is refused before it stops, starts or writes
 * anything. What can be known before anything stops is checked first, and a run that would fail at it
 * stops nothing: the checkout is on a branch with an upstream, which `git pull` needs and going back
 * leaves it without.
 *
 * Then the commit the checkout is on is the version left, and one line saying when, the version left,
 * who ran it, whether the tunnel's connector is to be stopped and that no backup is made yet is added to
 * {@see HISTORY_FILE}, marked unfinished, before anything is stopped, so a run killed at any later step
 * leaves a line that says what it had done. The line says the backup is made once it is, and the update's
 * last step marks it finished, with the version reached.
 *
 * An unfinished line is resumed only where the facts say that update is still under way: on a
 * production host whose door, scheduler and workers are all found stopped, as a failure or a kill after
 * the stop leaves them. The run then keeps that line's version left and its connector, says it is
 * resuming and adds no second line; it takes the backup where the line says none is made yet, and
 * otherwise no second one (the first one is the one to go back to). Anywhere else (the services run
 * again, because the update was gone back from or crashed after its last step, or the server's PHP runs
 * on the host, where nothing is stopped) the line is closed as abandoned, keeping its words, and the run
 * is an update of its own, with its own backup, so no update ever migrates without one; a connector the
 * abandoned line stopped is started again at this run's end. A failure before the pull changes nothing
 * but a backup, so its line is taken out again. The version left is printed at the end and in any failure
 * after the pull. Going back is the old code with that backup, by `mh backup restore`, as
 * production/README.md says.
 *
 * Once the migrations have applied, `mh plugins waiting` lists each plugin in use that is handed to
 * nothing, which an update placed in its folder can make (INT-12, SEC-25); it is shown and never fails
 * the update. So is `mh seams waiting --once-whole`, which, once the code declares its phase whole, lists
 * each seam still at its default and each registration still missing (R312), and before then says only
 * that nothing is checked.
 *
 * On a production host, the one that runs production's containers, the door, the scheduler and the
 * workers ({@see WRITERS}) are stopped before the backup, so nothing writes while it is taken and
 * nothing serves or works on a mix of old and new files; mh-server and mh-frontend stay up, since every
 * step runs in them. A job still running when its service's grace period ends (production/compose.yml)
 * is ended, which the run says. A running tunnel connector is stopped first of all, before the door: with
 * the door stopped, its log of each request that failed would carry the whole address, a link's secret
 * with it (LOG-3). It is started again last, by the run that finishes the update, or at once when the
 * update fails before the pull; a connector that was not running is left so, since that is how the
 * system is taken off the internet. After the pull the images are built again and those two services
 * made again on them where anything changed, so the packages are installed for, and the migrations run
 * on, the PHP the services will run. Packages are installed without the development ones, in the
 * Composer tool service, with Composer's scripts off (the tool holds no secret, and a script would boot
 * artisan), the server's trim of Amazon's kit run by name; then each running app finds its packages
 * again (`artisan package:discover`, since each keeps its own manifest). Then, in production wherever it
 * runs, each app's routes and compiled views are built (`route:cache`, `view:cache`), before the
 * migrations, with the server's compiled catalogue beside its routes; never its configuration ({@see CACHES}). Once the migrations have run, the server and the
 * frontend are restarted while the door is still stopped, since production's PHP code cache never looks
 * for a changed file (production/opcache.ini) and would otherwise run the old code on the new schema;
 * then every service but the tunnel's connector, which stays under its profile, is brought up on the new
 * code and images, with as many workers as there were, and then the connector, where the update stopped it.
 * Where that last bringing up fails part way, the writers are stopped again, so the state is the one a
 * rerun resumes. A failure before the pull starts the stopped services again, since nothing changed; a
 * failure at or after it leaves them stopped, and says so with the version left.
 *
 * Once the packages are installed, each Go program whose folder the pull changed, or whose `bin/` is
 * missing, is built again with the host's `go` into its own `bin/`, and the camera barcode reader's user
 * service is restarted where the service account has it ({@see buildGoPrograms()}). A host whose checkout
 * holds a Go program and has no Go is refused before anything stops, saying how to install it; the step
 * asks again before it builds.
 *
 * On a host that runs the server's PHP itself, packages are installed and the routes and views built
 * here, and the workers are told to restart (`queue:restart`; each exits after its job and its restart
 * rule starts it again). PHP-FPM there reads the new files on its next request, since only production's
 * containers take production/opcache.ini, and the scheduler starts each minute's run as a new process.
 *
 * On a developer's machine packages are installed where each app's PHP runs, and the worker containers
 * are brought up, which makes one that is missing, and restarted. The migrations run through `mh db upgrade`, which adds the deferred steps.
 * No route, view or configuration cache is built there: the code changes under the running site, and a
 * route added and not built again would answer 404.
 *
 *     mh update
 */
final readonly class UpdateCommand
{
    /** Where each production update is recorded, from the checkout's root; production/.gitignore keeps it out of git. */
    public const string HISTORY_FILE = 'production/updateHistory';

    /** The file a production update holds its lock on, beside the record and kept out of git with it. */
    public const string LOCK_FILE = 'production/updateHistory.lock';

    /**
     * The architecture each Go program is built for on Linux, as its README names it: the reader and the
     * wall display for their boards, the camera barcode reader for the server host.
     */
    private const array GO_TARGETS = ['referenceReader' => 'arm64', 'referenceWallDisplay' => 'arm64', 'referenceRTSPBarcodeReader' => 'amd64'];

    /** The camera barcode reader's folder, the one Go program that runs on the server host. */
    private const string CAMERA_READER = 'referenceRTSPBarcodeReader';

    /** The camera barcode reader's user service of the service account. */
    private const string CAMERA_READER_SERVICE = 'makerhome-rtsp-barcode-reader';

    /** The PHP that says which environment the server's PHP runs in. */
    private const string ASK_ENVIRONMENT = 'echo (string) getenv("MH_ENVIRONMENT");';

    /** The apps whose packages are installed, by folder. */
    private const array PROJECTS = ['server', Workplace::FRONTEND_FOLDER];

    /** What a production host stops while it updates: the door, the scheduler and the workers. */
    public const array WRITERS = ['mh-web', 'mh-scheduler', 'mh-worker', 'mh-long-worker'];

    /** The services every step of a production host's update runs in, made again on a new image. */
    private const array STEP_SERVICES = [Workplace::SERVICE, Workplace::FRONTEND_SERVICE];

    /** The worker services a developer's machine brings up and restarts on the new code. */
    private const array DEVELOPMENT_WORKERS = ['mh-worker', 'mh-long-worker'];

    /**
     * The caches production builds for each app, by folder, once its packages are found: the routes and
     * the compiled views, and the server's compiled catalogue of its answers' fields, built from its code
     * as the routes are (`mh catalogues cache`). The configuration is never cached, since `env()` then
     * answers null and a restart would no longer take a changed environment, and the events are not,
     * since discovery is off.
     */
    private const array CACHES = [
        'server' => ['route:cache', 'view:cache', 'mh:catalogues:cache'],
        Workplace::FRONTEND_FOLDER => ['route:cache', 'view:cache'],
    ];

    /** The worker service run several times, whose number of containers is kept through an update. */
    private const string WORKER_SERVICE = 'mh-worker';

    /** The tunnel's connector, and the profile it stays under (production/compose.yml). */
    private const array CONNECTOR = ['--profile', 'tunnel'];

    /** The connector's service. */
    private const string CONNECTOR_SERVICE = 'mh-tunnel';

    /** How an unfinished line of the record ends. */
    private const string UNFINISHED = '; unfinished';

    /** What an unfinished line says when the update stops the connector. */
    private const string CONNECTOR_STOPPED = ', with the connector stopped';

    /** How a line of an update closed as abandoned ends, in place of {@see UNFINISHED}. */
    private const string ABANDONED = '; abandoned';

    /** What a line says before who ran it once the update's backup is made. */
    private const string BACKED_UP = 'after a backup made,';

    /** What a line says before who ran it while no backup is made yet. */
    private const string BEFORE_BACKUP = 'before its backup,';

    /**
     * An unfinished line of the record: when, the version left, whether the backup is made, who ran it,
     * whether the connector is stopped. A line the earlier code wrote names the person it was made for
     * (`after a backup made for <id>`, `before its backup, for <id>`) and is read too, so that the update
     * which brings this code, stopped part way by the earlier code, is resumed (production/hostThatRanEarlierCode.md).
     */
    private const string UNFINISHED_LINE = '/^(\S+ \S+) UTC left ([0-9a-f]{40,64}), (after a backup made,?|before its backup,) (?:by|for) (.+?)((?:, with the connector stopped)?); unfinished$/';

    /** What the run says a stop does to a job still running at the end of its grace period. */
    private const string JOBS_IN_FLIGHT = 'A job a worker is still running 90 seconds after the stop is ended: it is tried again once the job queue\'s retry wait has passed, and an import run, which is tried once, is failed. A scheduled run still going after 75 seconds is ended too.';

    /**
     * @param  Workplace  $workplace  Where the server's PHP runs.
     * @param  ProcessRunner  $processes  How git and docker compose are run.
     * @param  Terminal  $terminal  Where the front writes.
     * @param  ClockInterface  $clock  The time written in the record of an update.
     * @param  string  $cameraReaderUnit  The camera barcode reader's user unit in the service account's own
     *                                    folder of user units, where its install writes it; empty for none.
     * @param  string  $runtimeFolder  The account's runtime folder, where its user service manager listens,
     *                                 which `systemctl --user` needs and a shell opened by sudo lacks; empty
     *                                 to leave the environment as it is.
     */
    public function __construct(
        private Workplace $workplace,
        private ProcessRunner $processes,
        private Terminal $terminal,
        private ClockInterface $clock,
        private string $cameraReaderUnit = '',
        private string $runtimeFolder = '',
    ) {}

    /**
     * Run the update.
     *
     * @param  list<string>  $arguments  Everything after `mh update`, which takes nothing.
     */
    public function run(array $arguments = []): int
    {
        if ($arguments !== []) {
            $this->terminal->error("mh update takes nothing after it, not '".implode(' ', $arguments)."'; nothing was done.");

            return ExitCode::Error->value;
        }

        if ($this->workplace->productionHost) {
            $named = $this->workplace->productionEnvironment();
        } else {
            $asked = $this->workplace->capture(['php', '-r', self::ASK_ENVIRONMENT]);
            if ($asked->exitCode !== 0) {
                $this->terminal->error('The server\'s PHP could not be asked which environment this is; nothing was done.');

                return ExitCode::Error->value;
            }
            $named = trim($asked->output);
        }
        if (EnvironmentName::fromVariable($named) !== EnvironmentName::Production) {
            return $this->updateDevelopment();
        }
        $lock = @fopen($this->workplace->root.'/'.self::LOCK_FILE, 'c');
        if ($lock === false) {
            $this->terminal->error('The update\'s lock, '.self::LOCK_FILE.', could not be opened; nothing was done.');

            return ExitCode::Error->value;
        }
        if (! flock($lock, LOCK_EX | LOCK_NB)) {
            fclose($lock);
            $this->terminal->error('Another mh update is running on this host (it holds '.self::LOCK_FILE.'); this one stopped, started and changed nothing. Let it finish.');

            return ExitCode::Error->value;
        }
        try {
            return $this->updateProduction($this->workplace->operatorAt());
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * The update on a developer's machine: pull, install every package, migrate, bring every worker up and
     * restart it.
     */
    private function updateDevelopment(): int
    {
        if (! $this->pull()) {
            $this->terminal->error('git pull failed; nothing else was done.');

            return ExitCode::Error->value;
        }
        foreach ($this->projects() as $project) {
            $this->terminal->line("Installing the packages of {$project}/.");
            if ($this->workplace->composer(['install', '--no-interaction'], $project) !== 0) {
                $this->terminal->error("composer install failed in {$project}/; the migrations were not run.");

                return ExitCode::Error->value;
            }
        }
        if (! $this->upgrade()) {
            $this->terminal->error('The migrations failed; the services were not restarted.');

            return ExitCode::Error->value;
        }
        // Brought up first: a restart restarts only the containers that exist, so a worker service added
        // since the machine last ran `up -d` would otherwise never start, and its queue would wait.
        $this->terminal->line('Restarting the workers.');
        $workers = implode(' ', self::DEVELOPMENT_WORKERS);
        if ($this->processes->run($this->workplace->compose(['up', '-d', ...self::DEVELOPMENT_WORKERS]), $this->workplace->root) !== 0) {
            $this->terminal->error("The workers did not come up; run docker compose up -d {$workers}.");

            return ExitCode::Error->value;
        }
        if ($this->processes->run($this->workplace->compose(['restart', ...self::DEVELOPMENT_WORKERS]), $this->workplace->root) !== 0) {
            $this->terminal->error("The workers did not restart; run docker compose restart {$workers}.");

            return ExitCode::Error->value;
        }
        $this->terminal->line('Update complete.');

        return ExitCode::Success->value;
    }

    /**
     * The update in production: check what can be checked, record the update, stop what writes on a
     * production host, back up, pull, build, install the packages without the development ones, build the
     * routes and views, migrate, restart the server and the frontend and bring every service up on the new
     * code; or, where the server's PHP runs here, tell the workers to restart.
     *
     * @param  string  $ranBy  Who ran it: the account at the terminal and the host.
     */
    private function updateProduction(string $ranBy): int
    {
        $refused = $this->refusalBeforeAnything();
        if ($refused !== null) {
            $this->terminal->error($refused);

            return ExitCode::Error->value;
        }
        $unfinished = $this->unfinished();
        $abandonedConnector = false;
        if ($unfinished !== null && ! ($this->workplace->productionHost && $this->writersStopped())) {
            $abandonedConnector = $this->workplace->productionHost && $unfinished['connector'];
            $this->terminal->line("The update begun at {$unfinished['at']} UTC did not finish, and nothing here is waiting on it: it is closed as abandoned, and this update takes a backup of its own."
                .($abandonedConnector ? ' It had stopped the tunnel\'s connector, which this update starts again at its end.' : ''));
            if (! $this->closeAbandoned()) {
                $this->terminal->error('The unfinished line in '.self::HISTORY_FILE.' could not be closed; nothing was done.');

                return ExitCode::Error->value;
            }
            $unfinished = null;
        }
        $left = $unfinished['left'] ?? $this->currentCommit();
        if ($left === null) {
            $this->terminal->error('git could not say which commit the checkout is on; nothing was done.'.self::stillStopped($abandonedConnector));

            return ExitCode::Error->value;
        }
        $pastBackup = $unfinished !== null && $unfinished['backedUp'];
        if ($unfinished !== null) {
            $this->terminal->line("The update begun at {$unfinished['at']} UTC did not finish, and its services are still stopped; resuming it. The version it left is {$left}"
                .($pastBackup ? ', and its backup is the one to go back to, so no second one is taken.' : ', and it had taken no backup yet, so this run takes it.'));
        }
        $running = $unfinished === null && $this->workplace->productionHost && $this->connectorRunning();
        $connector = $unfinished !== null ? $unfinished['connector'] : ($running || $abandonedConnector);
        $workers = $this->workplace->productionHost ? $this->workerCount() : 0;
        if ($unfinished === null && ! $this->recordUnfinished($left, $ranBy, $connector)) {
            $this->terminal->error('The update could not be recorded in '.self::HISTORY_FILE.', so nothing was stopped or changed.'.self::stillStopped($abandonedConnector));

            return ExitCode::Error->value;
        }
        if ($this->workplace->productionHost) {
            if ($running) {
                $this->terminal->line('Stopping the tunnel\'s connector first, so no request reaches the stopped door from outside.');
                if ($this->compose([...self::CONNECTOR, 'stop', self::CONNECTOR_SERVICE]) !== 0) {
                    return $this->failedBeforePull('The connector could not be stopped, so nothing was changed.', $left, true);
                }
            }
            $this->terminal->line('Stopping the door, the scheduler and the workers, so nothing writes while the update runs. '.self::JOBS_IN_FLIGHT);
            if ($this->compose(['stop', ...self::WRITERS]) !== 0) {
                return $pastBackup
                    ? $this->failedAfterPull('They could not all be stopped.', $left)
                    : $this->failedBeforePull('They could not all be stopped, so nothing was changed.', $left, $connector);
            }
        }

        if (! $pastBackup) {
            $this->terminal->line('Taking a backup before anything changes.');
            if ($this->workplace->artisan(['mh:backup:run']) !== 0) {
                return $this->failedBeforePull('The backup failed, so nothing was changed.', $left, $connector);
            }
            if (! $this->recordBackedUp()) {
                return $this->failedBeforePull('The backup could not be recorded in '.self::HISTORY_FILE.', so the code was not pulled; nothing was changed but the backup.', $left, $connector);
            }
        }

        if (! $this->pull()) {
            return $pastBackup
                ? $this->failedAfterPull('git pull failed.', $left)
                : $this->failedBeforePull('git pull failed; the code and the database are as they were.', $left, $connector);
        }
        $reached = $this->currentCommit() ?? 'unknown';

        if ($this->workplace->productionHost) {
            $this->terminal->line('Building the images again and making the server and the frontend again on them.');
            if ($this->compose(['up', '-d', '--build', ...self::STEP_SERVICES]) !== 0) {
                return $this->failedAfterPull('The images could not be built or the services recreated; the packages were not installed.', $left);
            }
        }
        foreach ($this->projects() as $project) {
            $this->terminal->line("Installing the packages of {$project}/.");
            if (! $this->installProduction($project)) {
                return $this->failedAfterPull("composer install failed in {$project}/; the migrations were not run.", $left);
            }
        }
        $unbuilt = $this->buildGoPrograms($left, $reached);
        if ($unbuilt !== null) {
            return $this->failedAfterPull($unbuilt, $left);
        }
        if ($this->workplace->productionHost) {
            $this->terminal->line('Finding the packages again in the running apps.');
            if ($this->workplace->artisan(['package:discover']) !== 0
                || $this->workplace->run(['php', 'artisan', 'package:discover'], Workplace::FRONTEND_FOLDER) !== 0) {
                return $this->failedAfterPull('artisan package:discover failed; the migrations were not run.', $left);
            }
        }
        $built = $this->buildCaches();
        if ($built !== null) {
            return $this->failedAfterPull("The routes and views of {$built}/ could not be built; the migrations were not run.", $left);
        }
        if (! $this->upgrade()) {
            return $this->failedAfterPull('The migrations failed; the services were not started on the new code.', $left);
        }
        $this->showWaitingPlugins();
        $this->showWaitingSeams();

        if ($this->workplace->productionHost) {
            // PHP's code cache in production never looks for a changed file (production/opcache.ini), so
            // the two PHP-FPMs read the new code, routes and views only once restarted, before the door opens.
            $this->terminal->line('Restarting the server and the frontend on the new code.');
            if ($this->compose(['restart', ...self::STEP_SERVICES]) !== 0) {
                return $this->failedAfterPull('The migrations applied, and the server and the frontend could not be restarted; no other service was started.', $left);
            }
            $this->terminal->line('Bringing every service up on the new code.');
            // The number compose.yml sets is brought back where docker compose could not say how many there were.
            $scale = $workers > 0 ? ['--scale', self::WORKER_SERVICE.'='.$workers] : [];
            if ($this->compose(['up', '-d', '--build', ...$scale]) !== 0) {
                return $this->failedAfterPull($this->compose(['stop', ...self::WRITERS]) === 0
                    ? 'The migrations applied, and the services could not all be brought up again; those that started were stopped again.'
                    : 'The migrations applied, the services could not all be brought up again, and those that started could not be stopped again: stop them (docker compose -f compose.yml -f production/compose.yml --env-file '.Workplace::PRODUCTION_ENVIRONMENT_FILE.' stop '.implode(' ', self::WRITERS).') before mh update is run again, which would otherwise close this update as abandoned.', $left);
            }
            if ($connector) {
                $this->terminal->line('Starting the tunnel\'s connector again.');
                if ($this->compose([...self::CONNECTOR, 'up', '-d', self::CONNECTOR_SERVICE]) !== 0) {
                    $this->recordFinished($reached);
                    $this->terminal->error("The update is complete, and the tunnel's connector could not be started again: production/README.md, step 10. The version left is {$left}.");

                    return ExitCode::Error->value;
                }
            }
        } else {
            $this->terminal->line('Telling the workers to restart on the new code.');
            if ($this->workplace->artisan(['queue:restart']) !== 0) {
                return $this->failedAfterPull('queue:restart failed; restart the workers manually.', $left);
            }
        }
        $this->recordFinished($reached);
        $this->terminal->line("Update complete. The version left is {$left}; production/README.md says how to go back to it.");

        return ExitCode::Success->value;
    }

    /**
     * Build again each Go program whose folder the pull changed, or whose `bin/` is missing, with the host's
     * `go`, for the target its README names ({@see GO_TARGETS}), into its own `bin/`, each file replaced in
     * one step; then restart the camera barcode reader's user service where the service account has it
     * (docs/design.md OPS-5, HW-18). The reader's and the wall display's programs are left in their `bin/`:
     * a reader's release is uploaded on the Hardware page (HW-15), and a wall display is installed by hand.
     *
     * @param  string  $left  The commit the update left.
     * @param  string  $reached  The commit the pull reached.
     * @return ?string What failed and what was not done; null when every step worked.
     */
    private function buildGoPrograms(string $left, string $reached): ?string
    {
        $folders = $this->goFolders();
        if ($folders === []) {
            return null;
        }
        $diff = $this->processes->capture(['git', 'diff', '--name-only', $left, $reached, '--', ...$folders], $this->workplace->root);
        $changed = array_map(static fn (string $path): string => explode('/', $path)[0], preg_split('/\R/', trim($diff->output), -1, PREG_SPLIT_NO_EMPTY) ?: []);
        $toBuild = array_values(array_filter($folders, fn (string $folder): bool => $diff->exitCode !== 0
            || in_array($folder, $changed, true)
            || ! $this->built($folder)));
        if ($toBuild === []) {
            $this->terminal->line('No Go program changed; none was built.');

            return null;
        }
        if ($this->processes->capture(['go', 'version'], $this->workplace->root)->exitCode !== 0) {
            return 'Go is not installed on this host, and '.implode(', ', $toBuild).' must be built: install it with sudo apt-get install -y golang-go (production/README.md, step 14); the migrations were not run.';
        }
        $version = '-X main.version='.substr($reached, 0, 12);
        foreach ($toBuild as $folder) {
            $architecture = self::GO_TARGETS[$folder];
            $this->terminal->line("Building {$folder}/ for linux/{$architecture} into its bin/.");
            if (! $this->buildGoProgram($folder, $architecture, $version)) {
                return "go build failed in {$folder}/, or its programs could not be put in its bin/; the migrations were not run.";
            }
        }
        if (in_array(self::CAMERA_READER, $toBuild, true)) {
            if ($this->cameraReaderUnit === '' || ! is_file($this->cameraReaderUnit)) {
                $this->terminal->line('The camera barcode reader\'s service is not installed for this account; its program is left in its bin/.');
            } else {
                $this->terminal->line('Restarting the camera barcode reader on its new program.');
                if ($this->processes->run(['systemctl', '--user', 'restart', self::CAMERA_READER_SERVICE], $this->workplace->root, $this->runtimeFolder === '' ? [] : ['XDG_RUNTIME_DIR' => $this->runtimeFolder]) !== 0) {
                    return 'The camera barcode reader could not be restarted (systemctl --user restart '.self::CAMERA_READER_SERVICE.'; is lingering on for the account?); the migrations were not run.';
                }
            }
        }
        $others = array_values(array_diff($toBuild, [self::CAMERA_READER]));
        if ($others !== []) {
            $this->terminal->line('Built '.implode(' and ', $others).' into their bin/: a reader\'s release takes a numbered version and is uploaded on the Hardware page (HW-15), and a wall display is installed by hand, as their READMEs say.');
        }

        return null;
    }

    /**
     * The Go programs of this checkout: the folders with a `go.mod`.
     *
     * @return list<string>
     */
    private function goFolders(): array
    {
        return array_values(array_filter(TestCommand::GO_PROGRAMS, fn (string $folder): bool => is_file($this->workplace->root.'/'.$folder.'/go.mod')));
    }

    /**
     * Whether a Go program's `bin/` holds a program: anything but a `.building/` an earlier build left.
     *
     * @param  string  $folder  The program's folder, from the checkout's root.
     */
    private function built(string $folder): bool
    {
        $files = @scandir($this->workplace->root.'/'.$folder.'/bin');

        return is_array($files) && array_diff($files, ['.', '..', '.building']) !== [];
    }

    /**
     * Build one Go program's commands into a folder beside its `bin/`, then move each into `bin/`, so a
     * program is never seen half written.
     *
     * @param  string  $folder  The program's folder, from the checkout's root.
     * @param  string  $architecture  The `GOARCH` it is built for.
     * @param  string  $version  The linker's flag that sets its version.
     * @return bool Whether it built and every file was moved into place.
     */
    private function buildGoProgram(string $folder, string $architecture, string $version): bool
    {
        $bin = $this->workplace->root.'/'.$folder.'/bin';
        $building = $bin.'/.building';
        if ((! is_dir($bin) && ! @mkdir($bin, 0755, true)) || ! self::emptyFolder($building)) {
            return false;
        }
        $built = $this->processes->run(
            ['go', 'build', '-ldflags', $version, '-o', 'bin/.building/', './cmd/...'],
            $this->workplace->root.'/'.$folder,
            ['GOOS' => 'linux', 'GOARCH' => $architecture, 'CGO_ENABLED' => '0'],
        );
        if ($built !== 0) {
            return false;
        }
        foreach (scandir($building) ?: [] as $file) {
            if ($file !== '.' && $file !== '..' && ! @rename($building.'/'.$file, $bin.'/'.$file)) {
                return false;
            }
        }

        return @rmdir($building);
    }

    /**
     * Make a folder that is there and empty: remove what an earlier build left in it.
     *
     * @param  string  $folder  The folder.
     * @return bool Whether it is there and empty.
     */
    private static function emptyFolder(string $folder): bool
    {
        if (! is_dir($folder)) {
            return @mkdir($folder, 0755);
        }
        foreach (scandir($folder) ?: [] as $file) {
            if ($file !== '.' && $file !== '..' && ! @unlink($folder.'/'.$file)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Why a production update would fail at a step that can be checked before anything is stopped: a
     * checkout that git can pull, on a branch with an upstream, and Go on a host whose checkout holds a Go
     * program, which the update may build ({@see buildGoPrograms()}).
     *
     * @return ?string What to do instead; null when the update may go on.
     */
    private function refusalBeforeAnything(): ?string
    {
        if ($this->processes->capture(['git', 'symbolic-ref', '-q', 'HEAD'], $this->workplace->root)->exitCode !== 0) {
            return 'The checkout is on no branch, as going back leaves it, so git pull cannot work. Nothing was stopped or changed. Put the branch the host follows on the version running, git checkout -B <the branch the host follows> <the version running> (production/README.md, Going back), then run mh update again.';
        }
        if ($this->processes->capture(['git', 'rev-parse', '--abbrev-ref', '--symbolic-full-name', '@{u}'], $this->workplace->root)->exitCode !== 0) {
            return 'The checkout\'s branch follows no upstream, so git pull cannot work. Nothing was stopped or changed. Set it, git branch --set-upstream-to=<the remote>/<its branch>, then run mh update again.';
        }
        if ($this->goFolders() !== [] && $this->processes->capture(['go', 'version'], $this->workplace->root)->exitCode !== 0) {
            return 'Go is not installed on this host, and the update builds the Go programs with it. Nothing was stopped or changed. Install it with sudo apt-get install -y golang-go (production/README.md, step 14), then run mh update again.';
        }

        return null;
    }

    /**
     * What a run that stops before it starts anything says of a connector an abandoned update stopped.
     *
     * @param  bool  $abandonedConnector  Whether the abandoned line stopped the connector.
     */
    private static function stillStopped(bool $abandonedConnector): string
    {
        return $abandonedConnector ? ' The tunnel\'s connector the abandoned update stopped is still stopped: production/README.md, step 10.' : '';
    }

    /**
     * Install one app's packages for production: in the Composer tool on a production host, with the
     * scripts off and the server's one script run by name; here, with its scripts, elsewhere.
     *
     * @param  string  $project  The app's folder.
     * @return bool Whether the install worked.
     */
    private function installProduction(string $project): bool
    {
        if (! $this->workplace->productionHost) {
            return $this->workplace->composer(['install', '--no-dev', '--no-interaction'], $project) === 0;
        }
        if ($this->workplace->composer(['install', '--no-dev', '--no-interaction', '--no-scripts'], $project) !== 0) {
            return false;
        }

        return $project !== 'server' || $this->workplace->composer(['run-script', 'pre-autoload-dump'], $project) === 0;
    }

    /**
     * Build the routes and the compiled views of each app, and the server's compiled catalogue, where its
     * PHP runs, once its packages are installed and found ({@see CACHES}). Each is written into that app's own storage
     * (`APP_ROUTES_CACHE` in compose.yml), never into the checkout.
     *
     * @return ?string The folder of the app whose cache could not be built; null when every one was.
     */
    private function buildCaches(): ?string
    {
        foreach ($this->projects() as $project) {
            $this->terminal->line("Building the routes and views of {$project}/.");
            foreach (self::CACHES[$project] as $cache) {
                $built = $project === 'server'
                    ? $this->workplace->artisan([$cache])
                    : $this->workplace->run(['php', 'artisan', $cache], $project);
                if ($built !== 0) {
                    return $project;
                }
            }
        }

        return null;
    }

    /**
     * Run a docker compose command with this host's files, on the person's terminal.
     *
     * @param  list<string>  $words  The compose command and its arguments.
     * @return int Its exit code.
     */
    private function compose(array $words): int
    {
        return $this->processes->run($this->workplace->compose($words), $this->workplace->root);
    }

    /**
     * How many containers the worker service has, stopped ones included, so the update brings back as
     * many as there were.
     *
     * @return int Zero when docker compose cannot say.
     */
    private function workerCount(): int
    {
        $listed = $this->processes->capture($this->workplace->compose(['ps', '--all', '--quiet', self::WORKER_SERVICE]), $this->workplace->root);

        return $listed->exitCode === 0 ? count(preg_split('/\s+/', trim($listed->output), -1, PREG_SPLIT_NO_EMPTY) ?: []) : 0;
    }

    /**
     * Whether the door, the scheduler and every worker are found stopped, as an update that failed after
     * its pull leaves them.
     *
     * @return bool False when any runs, or when docker compose cannot say.
     */
    private function writersStopped(): bool
    {
        $running = $this->processes->capture($this->workplace->compose(['ps', '--status', 'running', '--quiet', ...self::WRITERS]), $this->workplace->root);

        return $running->exitCode === 0 && trim($running->output) === '';
    }

    /**
     * Whether the tunnel's connector is running.
     *
     * @return bool False when it is not, or when docker compose cannot say, so a connector stopped on
     *              purpose is never started by an update.
     */
    private function connectorRunning(): bool
    {
        $running = $this->processes->capture($this->workplace->compose([...self::CONNECTOR, 'ps', '--status', 'running', '--quiet', self::CONNECTOR_SERVICE]), $this->workplace->root);

        return $running->exitCode === 0 && trim($running->output) !== '';
    }

    /**
     * Show each plugin in use that is handed to nothing, as `mh plugins waiting` lists them. It fails
     * while there is one, which is said and does not fail the update.
     */
    private function showWaitingPlugins(): void
    {
        $this->terminal->line('Listing the plugins waiting for an admin.');
        if ($this->workplace->artisan(['mh:plugins:waiting']) !== 0) {
            $this->terminal->error('A plugin is waiting for an admin, as listed above (or the list could not be read); the update goes on.');
        }
    }

    /**
     * Show what still waits for the part that fulfils it, as `mh seams waiting` lists it, once the new
     * code declares its phase whole. It fails while there is one, which is said and does not fail the
     * update.
     */
    private function showWaitingSeams(): void
    {
        $this->terminal->line('Listing the seams still at their default, once the phase is whole.');
        if ($this->workplace->artisan(['mh:seams:waiting', '--once-whole']) !== 0) {
            $this->terminal->error('A seam or a registration is still missing, as listed above (or the list could not be read); the update goes on.');
        }
    }

    /**
     * Pull the code, fast-forward only.
     *
     * @return bool Whether the pull worked.
     */
    private function pull(): bool
    {
        $this->terminal->line('Pulling the code.');

        return $this->processes->run(['git', 'pull', '--ff-only'], $this->workplace->root) === 0;
    }

    /**
     * Apply the pending migrations.
     *
     * @return bool Whether they applied.
     */
    private function upgrade(): bool
    {
        $this->terminal->line('Applying the pending migrations.');

        return $this->workplace->artisan(['mh:db:upgrade']) === 0;
    }

    /**
     * The apps of this checkout whose packages are installed: those with a `composer.json`.
     *
     * @return list<string>
     */
    private function projects(): array
    {
        return array_values(array_filter(self::PROJECTS, fn (string $project): bool => is_file($this->workplace->root.'/'.$project.'/composer.json')));
    }

    /**
     * The commit the checkout is on.
     *
     * @return ?string Its full hash, or null when git cannot say.
     */
    private function currentCommit(): ?string
    {
        $answer = $this->processes->capture(['git', 'rev-parse', 'HEAD'], $this->workplace->root);
        $commit = trim($answer->output);

        return $answer->exitCode === 0 && preg_match('/^[0-9a-f]{40,64}\z/', $commit) === 1 ? $commit : null;
    }

    /**
     * The record's last line, when it is an update that did not finish.
     *
     * @return ?array{at: string, left: string, backedUp: bool, ranBy: string, connector: bool}
     */
    private function unfinished(): ?array
    {
        $lines = $this->recordLines();
        if ($lines === [] || preg_match(self::UNFINISHED_LINE, (string) end($lines), $found) !== 1) {
            return null;
        }

        return ['at' => $found[1], 'left' => $found[2], 'backedUp' => str_starts_with($found[3], 'after'), 'ranBy' => $found[4], 'connector' => $found[5] !== ''];
    }

    /**
     * Add the update's line to the record, marked unfinished and with no backup made, before anything is
     * stopped.
     *
     * @param  string  $left  The commit the update leaves.
     * @param  string  $ranBy  Who ran it: the account at the terminal and the host.
     * @param  bool  $connector  Whether the update stops the tunnel's connector, to start it again.
     * @return bool Whether it was written.
     */
    private function recordUnfinished(string $left, string $ranBy, bool $connector): bool
    {
        $line = sprintf(
            "%s UTC left %s, %s by %s%s%s\n",
            $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
            $left,
            self::BEFORE_BACKUP,
            $ranBy,
            $connector ? self::CONNECTOR_STOPPED : '',
            self::UNFINISHED,
        );

        return @file_put_contents($this->recordFile(), $line, FILE_APPEND | LOCK_EX) !== false;
    }

    /**
     * Say in the record's unfinished line that the update's backup is made, before the pull.
     *
     * @return bool Whether it was written.
     */
    private function recordBackedUp(): bool
    {
        $lines = $this->recordLines();
        $last = array_key_last($lines);
        if ($last === null || preg_match(self::UNFINISHED_LINE, $lines[$last], $found) !== 1) {
            return false;
        }
        $lines[$last] = "{$found[1]} UTC left {$found[2]}, ".self::BACKED_UP." by {$found[4]}{$found[5]}".self::UNFINISHED;

        return @file_put_contents($this->recordFile(), implode("\n", $lines)."\n", LOCK_EX) !== false;
    }

    /**
     * Mark the record's unfinished line finished, with the version reached and its own time kept. A
     * record that cannot be written is said and does not fail the update, which has finished: the
     * version left is printed at the end as well.
     *
     * @param  string  $reached  The commit the update reached.
     */
    private function recordFinished(string $reached): void
    {
        $lines = $this->recordLines();
        $last = array_key_last($lines);
        if ($last === null || preg_match(self::UNFINISHED_LINE, $lines[$last], $found) !== 1) {
            $this->terminal->error('The record in '.self::HISTORY_FILE.' has no unfinished line to mark finished.');

            return;
        }
        $lines[$last] = "{$found[1]} UTC left {$found[2]} for {$reached}, ".self::BACKED_UP." by {$found[4]}";
        if (@file_put_contents($this->recordFile(), implode("\n", $lines)."\n", LOCK_EX) === false) {
            $this->terminal->error('The update could not be marked finished in '.self::HISTORY_FILE."; the version left is {$found[2]}.");
        }
    }

    /**
     * Close the record's unfinished line as abandoned, keeping what it says, the connector it stopped
     * among it: that update is not under way, and is never resumed.
     *
     * @return bool Whether the record was written.
     */
    private function closeAbandoned(): bool
    {
        $lines = $this->recordLines();
        $last = array_key_last($lines);
        if ($last === null || preg_match(self::UNFINISHED_LINE, $lines[$last]) !== 1) {
            return true;
        }
        $lines[$last] = substr($lines[$last], 0, -strlen(self::UNFINISHED)).self::ABANDONED;

        return @file_put_contents($this->recordFile(), implode("\n", $lines)."\n", LOCK_EX) !== false;
    }

    /**
     * Take out the unfinished line of an update that failed before its pull and so changed nothing but a
     * backup, so that the next update takes a backup of its own.
     */
    private function forgetUnfinished(): void
    {
        $lines = $this->recordLines();
        $last = array_key_last($lines);
        if ($last === null || preg_match(self::UNFINISHED_LINE, $lines[$last]) !== 1) {
            return;
        }
        array_pop($lines);
        if (@file_put_contents($this->recordFile(), $lines === [] ? '' : implode("\n", $lines)."\n", LOCK_EX) === false) {
            $this->terminal->error('The unfinished line could not be taken out of '.self::HISTORY_FILE.'; the next update will resume it, or close it as abandoned.');
        }
    }

    /**
     * The record's lines, empty ones left out.
     *
     * @return list<string>
     */
    private function recordLines(): array
    {
        $text = is_file($this->recordFile()) ? @file_get_contents($this->recordFile()) : '';

        return array_values(array_filter(explode("\n", (string) $text), static fn (string $line): bool => trim($line) !== ''));
    }

    /**
     * The record's file on this host.
     */
    private function recordFile(): string
    {
        return $this->workplace->root.'/'.self::HISTORY_FILE;
    }

    /**
     * Say what failed before the code was pulled, which changed nothing but a backup: the update's line is
     * taken out, and on a production host the stopped services are started again, the connector last.
     *
     * @param  string  $message  What failed and what was not done.
     * @param  string  $left  The commit the update leaves.
     * @param  bool  $connector  Whether the connector is stopped by the update, and so started again.
     * @return int The failure's exit code.
     */
    private function failedBeforePull(string $message, string $left, bool $connector): int
    {
        $this->forgetUnfinished();
        if ($this->workplace->productionHost && $this->compose(['start', ...self::WRITERS]) !== 0) {
            $this->terminal->error($message.' The stopped services could not be started again: docker compose start '.implode(' ', self::WRITERS).($connector ? ', then the connector, production/README.md step 10' : '').". The version running is {$left}.");

            return ExitCode::Error->value;
        }
        if ($this->workplace->productionHost && $connector && $this->compose([...self::CONNECTOR, 'up', '-d', self::CONNECTOR_SERVICE]) !== 0) {
            $this->terminal->error($message.' The stopped services were started again, and the tunnel\'s connector could not be: production/README.md, step 10.');

            return ExitCode::Error->value;
        }
        $this->terminal->error($message.($this->workplace->productionHost ? ' The stopped services were started again.' : ''));

        return ExitCode::Error->value;
    }

    /**
     * Say what failed after the code was pulled, with the version to go back to. On a production host
     * the door, the scheduler and the workers stay stopped, and the connector with them, so the next run
     * resumes the update and starts it at its end.
     *
     * @param  string  $message  What failed and what was not done.
     * @param  string  $left  The commit the update left.
     * @return int The failure's exit code.
     */
    private function failedAfterPull(string $message, string $left): int
    {
        $stopped = $this->workplace->productionHost ? ' The door, the scheduler and the workers are stopped and stay stopped, and so does the tunnel\'s connector where the update stopped it.' : '';
        $this->terminal->error($message.$stopped." The version left is {$left}; production/README.md says how to go back to it, and mh update run again finishes this one.");

        return ExitCode::Error->value;
    }
}
