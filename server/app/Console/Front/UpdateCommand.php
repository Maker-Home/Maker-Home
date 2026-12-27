<?php

declare(strict_types=1);

namespace App\Console\Front;

use App\Enums\EnvironmentName;
use Psr\Clock\ClockInterface;

/**
 * `mh update`: pull the code, install the packages, apply the pending migrations and restart what does
 * not pick new code up by itself (OPS-5); in production also record the version it leaves,
 * so the previous version can be restored, build the routes, the views and the server's compiled
 * catalogue, and take a backup where `--backup` asks for one.
 *
 * Each step stops the update when it fails, leaving the steps before it done. Whether this is production
 * is read by the one reader of `MH_ENVIRONMENT` ({@see EnvironmentName}), so an unset or unknown value is
 * production here as everywhere: on a production host from the host's own environment file
 * ({@see Workplace::productionEnvironment()}), so no container need be running, as the failure of the
 * step that makes mh-server again can leave it; elsewhere asked of the server's PHP, where it runs (here
 * on a server, in the container on a developer's machine). The front's own shell is never asked, since a
 * developer's has no such variable.
 * The update names no person (OPS-31), from the menu or the terminal: its record names who ran it as the
 * operating-system account at the terminal and the host ({@see Workplace::operatorAt()}), with the
 * system admin's own account where `mh` switched to the service account for them. One update runs at a
 * time: the whole of a production update holds an exclusive lock on {@see LOCK_FILE}, and a second one
 * started meanwhile is refused before it stops, starts or writes anything. What can be known before
 * anything stops is checked first, and a run that would fail at it stops nothing: the checkout is on a
 * branch with an upstream, which `git pull` needs and going back leaves it without.
 * A production update then fetches, and reads what the pull brings before it stops or records anything:
 * the migration files the pull adds or changes in the folders the migrator reads
 * ({@see MIGRATION_FOLDERS}), and the migrations `mh db status` counts as pending. An update that brings
 * none and finds none pending is light: it stops nothing and applies no migration. Any other is full: it
 * stops the door while it migrates. The run says which, and why. Where git cannot say what the pull
 * brings, or the database what is pending, the update is full. Should the pull bring a migration the
 * fetch did not show, as a push between the two can, a light update stops the door there and goes on as
 * a full one.
 * Then the commit the checkout is on is the version left, and one line saying when, the version left,
 * whether a backup is taken, who ran it and whether the tunnel's connector is to be stopped is added to
 * {@see HISTORY_FILE}, marked unfinished, before anything is stopped, so a run killed at any later step
 * leaves a line that says what it had done. With `--backup` a backup is taken by `mh backup run` before
 * the pull: in a full update once the door is stopped, in a light one with everything running, as the
 * nightly backup runs, and in either while the scheduler and the workers may write, since PostgreSQL's
 * dump reads the whole database as one consistent snapshot. A backup that fails stops the update, having changed nothing, and the line
 * says the backup is made once it is. Without `--backup` no backup is taken and the line says so. The
 * update's last step marks the line finished, with the version reached.
 * An unfinished line is resumed only where the facts say that update is still under way: on a
 * production host whose door is found stopped, as a failure or a kill after the stop leaves it. The run is then a full update under that line: it keeps that line's version left
 * and its connector, says it is resuming and adds no second line. It takes a backup only where the line
 * says one was asked for and is not made yet; a line that says no backup is resumed with none, whatever
 * this run asks. Anywhere else (the services run, because the update was light, was gone back from or
 * crashed after its last step, or the server's PHP runs on the host, where nothing is stopped) the line
 * is closed as abandoned, keeping its words, and the run is an update of its own; a connector the
 * abandoned line stopped is started again at this run's end. A failure before the pull changes nothing
 * but a backup, so its line is taken out again. The version left is printed at the end and in any
 * failure after the pull. Going back is the old code, with the newest backup made before the update
 * where it migrated, as production/README.md, Going back, says.
 * Once the migrations have applied, or where none is applied once the routes and views are built,
 * `mh plugins waiting` lists each plugin in use that is handed to nothing, which an update placed in its
 * folder can make (INT-12, SEC-25); it is shown and never fails the update. So is
 * `mh stubs waiting --once-whole`, which, once the code declares its phase whole, lists each contract still
 * at its default and each registration still missing, and before then says only that nothing is checked.
 * On a production host, the one that runs production's containers, a full update stops the door
 * ({@see DOOR}) before the backup, so no request is served on a mix of old and new files or on a schema
 * half changed; mh-server and mh-frontend stay up, since every step runs in them. The scheduler and the
 * workers ({@see SCHEDULER_AND_WORKERS}) keep running: most migrations change tables no running job
 * writes, a job that meets a table as it changes fails and is tried again by the queue, and an import run
 * that fails is made good by the next run. Before the migrations the run says what they change and what
 * runs ({@see showWhatChanges()}). With `--stop-workers` a full update stops the scheduler and the
 * workers too, with the door, and a job still running when its service's grace period ends
 * (production/compose.yml) is ended, which the run says; a light update ignores the flag and says so. A
 * running tunnel connector is stopped first of all, before the door: with the door stopped, its log of
 * each request that failed would carry the whole address, a link's secret with it (LOG-3). It is started
 * again last, by the run that finishes the update, or at once when the update fails before the pull; a
 * connector that was not running is left so, since that is how the system is taken off the internet. A
 * light update stops none of them.
 * After the pull the images are built again. A full update makes the server and the frontend again on
 * them where anything changed, so the packages are installed for, and the migrations run on, the PHP
 * the services will run; a light one only builds them, and brings the two up on them at its end, once
 * the new packages are installed, so the server preloads the new ones. Packages are installed without the development ones, in the Composer tool service, with
 * Composer's scripts off (the tool holds no secret, and a script would boot artisan), the server's trim
 * of Amazon's kit run by name; then each running app finds its packages again (`artisan
 * package:discover`, since each keeps its own manifest). Then, in production wherever it runs, each
 * app's routes and compiled views are built (`route:cache`, `view:cache`), before the migrations, with
 * the server's compiled catalogue beside its routes; never its configuration ({@see CACHES}). The
 * route cache and the catalogue are each replaced whole by one rename, so no running process, the
 * scheduler's each minute among them, finds either missing ({@see buildRoutes()}). Once the
 * new code serves, and before every service is brought up, the frontend's changelog is written from git
 * on the host, with the notes of the remote the pull reads fetched first; a failure of either is said
 * and fails nothing ({@see writeChangelog()}).
 * Production's PHP code cache looks at a file's time once a minute (production/opcache.ini), so the two
 * PHP-FPMs serve the new code, routes and views within a minute of their writing, with no restart. A
 * full update restarts the server and the frontend once the migrations have run and while the door is
 * still stopped, so no request is served by the old code on the new schema. A light one brings the two up
 * (`up -d`), which makes one again only where its image or its configuration changed, and refuses no
 * request. Where the pull changed the code cache's settings ({@see SETTINGS_FILES}) that is a change of
 * their configuration: each settings file is mounted into the containers on its own, and such a mount
 * keeps showing the file it was started with, so the two are made again (`up -d --force-recreate`),
 * which refuses requests while they start. Otherwise the server's PHP-FPM is reloaded in place where the
 * pull changed its packages or the preload script ({@see RELOAD_FILES}), since a preloaded file stays in
 * memory until PHP-FPM starts again (production/preload.php). The reload is PHP-FPM's graceful one, its
 * USR2 signal, which keeps the listening socket open while it replaces its workers, so a request waits
 * and none is refused; it is skipped where `up -d` made the server again, which preloaded afresh. The
 * frontend preloads nothing and is never reloaded. The workers are then told to restart (`queue:restart`;
 * each exits after its job and its restart rule starts it again on the new code), in a full update where
 * they kept running, since a running worker holds the code it started with. Then every service but the tunnel's connector, which stays
 * under its profile, is brought up on the new code and images, which makes again only a service whose
 * image or configuration changed, with as many workers as there were, so one the pull added starts, and
 * then the connector, where the update stopped it. Where that last bringing up fails part way in a full
 * update, what the update stopped is stopped again, so the state is the one a rerun resumes. A failure
 * before the pull starts again only the services the update stopped, since nothing changed; a failure at
 * or after it leaves them as they are, and says so with the version left.
 * Once the packages are installed, each Go program whose folder the pull changed, or whose `bin/` is
 * missing, is compiled again with the host's `go` into its own `bin/`, and the camera barcode reader's user
 * service is restarted where the service account has it ({@see buildGoPrograms()}). A host whose checkout
 * holds a Go program and has no Go is refused before anything stops, saying how to install it; the step
 * asks again before it builds.
 * On a host that runs the server's PHP itself, packages are installed and the routes and views built
 * here, and the workers are told to restart. PHP-FPM there reads the new files on its next request, since
 * only production's containers take production/opcache.ini, and the scheduler starts each minute's run
 * as a new process.
 * On a developer's machine packages are installed where each app's PHP runs, and the worker containers
 * are brought up, which makes one that is missing, and restarted. The migrations run through `mh db upgrade`, which adds the deferred steps.
 * No route, view or configuration cache is made there: the code changes under the running site, and a
 * route added and not built again would answer 404.
 *
 *     mh update
 *     mh update --backup
 *     mh update --stop-workers
 *     mh update --backup --stop-workers
 */
final readonly class UpdateCommand
{
    /** Where each production update is recorded, from the checkout's root; production/.gitignore keeps it out of git. */
    public const string HISTORY_FILE = 'production/updateHistory';

    /** The file a production update holds its lock on, beside the record and kept out of git with it. */
    public const string LOCK_FILE = 'production/updateHistory.lock';

    /**
     * The architecture each Go program targets on Linux, as its README names it: the reader and the wall
     * display for their boards, the camera barcode reader for the server host.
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

    /** What a full update stops on a production host, once the tunnel's connector is stopped: the door. */
    public const array DOOR = ['mh-web'];

    /** The scheduler and the workers, which a full update leaves running unless `--stop-workers` asks it to stop them too. */
    public const array SCHEDULER_AND_WORKERS = ['mh-scheduler', 'mh-worker', 'mh-long-worker'];

    /** The argument that asks for a backup before the pull. */
    private const string BACKUP = '--backup';

    /** The argument that asks a full update to stop the scheduler and the workers too. */
    private const string STOP_WORKERS = '--stop-workers';

    /** The server's command that says what runs now: the jobs the workers hold and the import runs in progress. */
    private const string RUNNING = 'mh:update:running';

    /** A row of `mh db status` for a migration pending, with its name as the one group. */
    private const string PENDING_ROW = '/^\|\s*(\S+)\s*\|\s*pending\s*\|/m';

    /** The services every step of a production host's update runs in, made again on a new image. */
    private const array STEP_SERVICES = [Workplace::SERVICE, Workplace::FRONTEND_SERVICE];

    /**
     * The files, from the checkout's root, whose change in a light update reloads the server's PHP-FPM:
     * the server's packages, the framework it preloads among them, and the preload script
     * (production/preload.php).
     */
    private const array RELOAD_FILES = ['server/composer.lock', 'production/preload.php'];

    /**
     * The code cache's settings files, from the checkout's root, each mounted into the server's or the
     * frontend's container on its own (production/compose.yml); their change in a light update makes the
     * two again, since a mount of one file keeps showing the file the container started with.
     */
    private const array SETTINGS_FILES = ['production/opcache.ini', 'production/opcachePreload.ini'];

    /** The worker services a developer's machine brings up and restarts on the new code. */
    private const array DEVELOPMENT_WORKERS = ['mh-worker', 'mh-long-worker'];

    /**
     * The caches production builds for each app, by folder, once its packages are found and its routes
     * are built ({@see buildRoutes()}): the compiled views, and the server's compiled catalogue of its
     * answers' fields, built from its code as the routes are (`mh catalogues cache`). The configuration is
     * never cached, since `env()` then answers null and a restart would not take a changed environment,
     * and the sessions are not, since discovery is off.
     */
    private const array CACHES = [
        'server' => ['view:cache', 'mh:catalogues:cache'],
        Workplace::FRONTEND_FOLDER => ['view:cache'],
    ];

    /** The PHP that says where an app keeps its route cache: compose.yml's `APP_ROUTES_CACHE`, read where the app runs. */
    private const string ASK_ROUTES_CACHE = 'echo (string) getenv("APP_ROUTES_CACHE");';

    /** Laravel's own route cache where `APP_ROUTES_CACHE` is unset, from the app's folder. */
    private const string LARAVEL_ROUTES_CACHE = 'bootstrap/cache/routes.php';

    /** What names the route cache being built, beside the one in use. */
    private const string BUILDING = '.building';

    /** The worker service run several times, whose number of containers is kept through an update. */
    private const string WORKER_SERVICE = 'mh-worker';

    /** The tunnel's connector, and the profile it stays under (production/compose.yml). */
    private const array CONNECTOR = ['--profile', 'tunnel'];

    /** The connector's service. */
    private const string CONNECTOR_SERVICE = 'mh-tunnel';

    /** The git notes the fetch takes beside the code, which mark a commit as news (docs/codingStandards.md, Git). */
    private const string NOTES = '+refs/notes/*:refs/notes/*';

    /** How an unfinished line of the record ends. */
    private const string UNFINISHED = '; unfinished';

    /** What an unfinished line says when the update stops the connector. */
    private const string CONNECTOR_STOPPED = ', with the connector stopped';

    /** How a line of an update closed as abandoned ends, in place of {@see UNFINISHED}. */
    private const string ABANDONED = '; abandoned';

    /** What a line says before who ran it once the update's backup is made. */
    private const string BACKED_UP = 'after a backup made,';

    /** What a line says before who ran it while the backup it was asked for is not made yet. */
    private const string BEFORE_BACKUP = 'before its backup,';

    /** What a line says before who ran it when the update was asked for no backup. */
    private const string NO_BACKUP = 'with no backup,';

    /**
     * An unfinished line of the record: when, the version left, the backup, who ran it, whether the
     * connector is stopped. A line that names the person it was made for (`after a backup made for <id>`,
     * `before its backup, for <id>`) is read too, so that an update stopped part way under such a line is
     * resumed (production/README.md, Update).
     */
    private const string UNFINISHED_LINE = '/^(\S+ \S+) UTC left ([0-9a-f]{40,64}), (after a backup made,?|before its backup,|with no backup,) (?:by|for) (.+?)((?:, with the connector stopped)?); unfinished$/';

    /**
     * The folders of migrations the migrator reads, from the checkout's root: the server's own, which
     * DatabaseServiceProvider hands the migration catalogue. No plugin registers one (P3), and a folder
     * given to `mh db upgrade --path` by hand is never one an update applies.
     */
    private const array MIGRATION_FOLDERS = ['server/database/migrations'];

    /** The first line of `mh db status`, which counts the migrations pending. */
    private const string STATUS_COUNT = '/^\d+ migrations applied, (\d+) pending\.$/m';

    /** What the run says a stop does to a job still running at the end of its grace period. */
    private const string JOBS_IN_FLIGHT = 'A job a worker is still running 90 seconds after the stop is ended, and is tried again once the job queue\'s retry wait has passed. An import run gets ten minutes to finish: one still going then is ended, failed by the next start of its source, and its job\'s second try leaves it. A scheduled run still going after 75 seconds is ended.';

    /**
     * The workplace, how git and docker compose are run, where the front writes, the clock the record's
     * time is taken from, and the camera barcode reader's service.
     *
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
     * @param  list<string>  $arguments  Everything after `mh update`: nothing, `--backup`, `--stop-workers`,
     *                                   or both, in either order.
     */
    public function run(array $arguments = []): int
    {
        $backup = in_array(self::BACKUP, $arguments, true);
        $stopWorkers = in_array(self::STOP_WORKERS, $arguments, true);
        if (count($arguments) !== count(array_unique($arguments)) || array_diff($arguments, [self::BACKUP, self::STOP_WORKERS]) !== []) {
            $this->terminal->error("mh update takes nothing after it but --backup and --stop-workers, not '".implode(' ', $arguments)."'; nothing was done.");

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
            if ($backup) {
                $this->terminal->line('--backup is for production; a developer\'s machine takes no backup.');
            }
            if ($stopWorkers) {
                $this->terminal->line('--stop-workers is for production; a developer\'s machine stops no service.');
            }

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
            return $this->updateProduction($this->workplace->operatorAt(), $backup, $stopWorkers);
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
     * The update in production: check what can be checked, fetch and read whether the update migrates,
     * record it, stop the door on a production host where it migrates, and the scheduler and the workers
     * where asked, back up where asked, pull, build, install the packages without the development ones,
     * build the routes and views, say what the migrations change and what runs, migrate where it migrates,
     * restart the server and the frontend and bring every service up on the new code; or, where the
     * server's PHP runs here, tell the workers to restart.
     *
     * @param  string  $ranBy  Who ran it: the account at the terminal and the host.
     * @param  bool  $backupAsked  Whether `--backup` asks for a backup before the pull.
     * @param  bool  $stopWorkers  Whether `--stop-workers` asks a full update to stop the scheduler and the
     *                             workers too.
     */
    private function updateProduction(string $ranBy, bool $backupAsked, bool $stopWorkers): int
    {
        $host = $this->workplace->productionHost;
        [$refused, $remote] = $this->refusalBeforeAnything();
        if ($refused !== null) {
            $this->terminal->error($refused);

            return ExitCode::Error->value;
        }
        $this->terminal->line('Fetching the code, to read what the pull brings.');
        if ($this->processes->run(['git', 'fetch'], $this->workplace->root) !== 0) {
            $this->terminal->error('git fetch failed; nothing was stopped or changed.');

            return ExitCode::Error->value;
        }
        $unfinished = $this->unfinished();
        $abandonedConnector = false;
        if ($unfinished !== null && ! ($host && $this->doorStopped())) {
            $abandonedConnector = $host && $unfinished['connector'];
            $this->terminal->line("The update begun at {$unfinished['at']} UTC did not finish, and nothing here is waiting on it: it is closed as abandoned, and this run is an update of its own."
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
        $resumed = $unfinished !== null;
        if ($unfinished !== null) {
            $full = true;
            $takeBackup = $unfinished['backup'] === 'pending';
            $this->terminal->line("The update begun at {$unfinished['at']} UTC did not finish, and its services are still stopped; resuming it. The version it left is {$left}".match ($unfinished['backup']) {
                'made' => ', and its backup is the one to go back to, so no second one is taken.',
                'pending' => ', and it had not yet taken the backup it was asked for, so this run takes it.',
                'none' => ', and it was run with no backup, so this run takes none'.($backupAsked ? ', whatever --backup asks.' : '.'),
            });
        } else {
            $full = $this->migrates($stopWorkers);
            $takeBackup = $backupAsked;
            if (! $full && $stopWorkers) {
                $this->terminal->line('--stop-workers is for an update that migrates; this one stops nothing.');
            }
        }
        $running = ! $resumed && $full && $host && $this->connectorRunning();
        $connector = $unfinished !== null ? $unfinished['connector'] : ($running || $abandonedConnector);
        $workers = $host ? $this->workerCount() : 0;
        if (! $resumed && ! $this->recordUnfinished($left, $ranBy, $takeBackup, $connector)) {
            $this->terminal->error('The update could not be recorded in '.self::HISTORY_FILE.', so nothing was stopped or changed.'.self::stillStopped($abandonedConnector));

            return ExitCode::Error->value;
        }
        // Whether the services stopped here could hold an earlier run's pull: a resumed run that takes no
        // backup may follow a pull, and one that takes it cannot, since the backup comes first.
        $pulledBefore = $resumed && ! $takeBackup;
        $stopping = $stopWorkers ? [...self::DOOR, ...self::SCHEDULER_AND_WORKERS] : self::DOOR;
        $stopped = $full && $host ? $stopping : [];
        if ($stopped !== []) {
            $notStopped = $this->stopServices($running, $stopped);
            if ($notStopped !== null) {
                return $pulledBefore
                    ? $this->failedAfterPull($notStopped.'.', $left, $stopped)
                    : $this->failedBeforePull($notStopped.', so nothing was changed.', $left, $connector, $stopped);
            }
        }

        if ($takeBackup) {
            $this->terminal->line('Taking a backup before anything changes.');
            if ($this->workplace->artisan(['mh:backup:run']) !== 0) {
                return $this->failedBeforePull('The backup failed, so nothing was changed.', $left, $connector, $stopped);
            }
            if (! $this->rewriteUnfinished(self::BACKED_UP)) {
                return $this->failedBeforePull('The backup could not be recorded in '.self::HISTORY_FILE.', so the code was not pulled; nothing was changed but the backup.', $left, $connector, $stopped);
            }
        }

        if (! $this->pull()) {
            return $pulledBefore
                ? $this->failedAfterPull('git pull failed.', $left, $stopped)
                : $this->failedBeforePull('git pull failed; the code and the database are as they were.', $left, $connector, $stopped);
        }
        $reached = $this->currentCommit() ?? 'unknown';

        if (! $full) {
            $late = $this->migrationsBetween($left, $reached);
            if ($late !== []) {
                $this->terminal->line('The pull brought '.($late === null ? 'what git could not name' : 'the database migrations '.implode(', ', $late)).', which the fetch had not shown, so this update migrates.');
                $full = true;
                if ($host) {
                    $running = $this->connectorRunning();
                    if ($running && ! $this->rewriteUnfinished(null, true)) {
                        return $this->failedAfterPull('The update could not record in '.self::HISTORY_FILE.' that it stops the tunnel\'s connector, so nothing was stopped; the migrations were not run.', $left, []);
                    }
                    $connector = $connector || $running;
                    $stopped = $stopping;
                    $notStopped = $this->stopServices($running, $stopped);
                    if ($notStopped !== null) {
                        return $this->failedAfterPull($notStopped.'; the migrations were not run.', $left, $stopped);
                    }
                }
            }
        }

        if ($host) {
            if ($full) {
                $this->terminal->line('Building the images again and making the server and the frontend again on them.');
                if ($this->compose(['up', '-d', '--build', ...self::STEP_SERVICES]) !== 0) {
                    return $this->failedAfterPull('The images could not be built or the services recreated; the packages were not installed.', $left, $stopped);
                }
            } else {
                // Only built: a server made again here would preload the old packages, which are installed after.
                $this->terminal->line('Building the images of the server and the frontend again; where one changed, they are made again on it once the new code is ready.');
                if ($this->compose(['build', ...self::STEP_SERVICES]) !== 0) {
                    return $this->failedAfterPull('The images could not be built; the packages were not installed.', $left, $stopped);
                }
            }
        }
        foreach ($this->projects() as $project) {
            $this->terminal->line("Installing the packages of {$project}/.");
            if (! $this->installProduction($project)) {
                return $this->failedAfterPull("composer install failed in {$project}/; the migrations were not run.", $left, $stopped);
            }
        }
        $unbuilt = $this->buildGoPrograms($left, $reached);
        if ($unbuilt !== null) {
            return $this->failedAfterPull($unbuilt, $left, $stopped);
        }
        if ($host) {
            $this->terminal->line('Finding the packages again in the running apps.');
            if ($this->workplace->artisan(['package:discover']) !== 0
                || $this->workplace->run(['php', 'artisan', 'package:discover'], Workplace::FRONTEND_FOLDER) !== 0) {
                return $this->failedAfterPull('artisan package:discover failed; the migrations were not run.', $left, $stopped);
            }
        }
        $built = $this->buildCaches();
        if ($built !== null) {
            return $this->failedAfterPull("The routes and views of {$built}/ could not be built; the migrations were not run.", $left, $stopped);
        }
        if ($full) {
            $this->showWhatChanges(in_array(self::SCHEDULER_AND_WORKERS[0], $stopped, true));
        }
        if ($full && ! $this->upgrade()) {
            return $this->failedAfterPull('The migrations failed; the services were not started on the new code.', $left, $stopped);
        }
        $this->showWaitingPlugins();
        $this->showWaitingStubs();

        if ($host) {
            if ($full) {
                $this->terminal->line('Restarting the server and the frontend on the new code.');
                if ($this->compose(['restart', ...self::STEP_SERVICES]) !== 0) {
                    return $this->failedAfterPull('The migrations applied, and the server and the frontend could not be restarted; no other service was started.', $left, $stopped);
                }
                // Workers left running hold the old code in memory until they restart; stopped ones start on the new.
                if ($stopped === self::DOOR && ! $this->restartWorkers()) {
                    return $this->failedAfterPull('The migrations applied, and queue:restart failed; restart the workers manually.', $left, $stopped);
                }
            } else {
                $unserved = $this->serveWithoutRestart($left, $reached);
                if ($unserved !== null) {
                    return $this->failedAfterPull($unserved, $left, $stopped);
                }
                if (! $this->restartWorkers()) {
                    return $this->failedAfterPull('queue:restart failed; restart the workers manually.', $left, $stopped);
                }
            }
            $this->writeChangelog($remote);
            $this->terminal->line('Bringing every service up on the new code.');
            // The number compose.yml sets is brought back where docker compose could not say how many there were.
            $scale = $workers > 0 ? ['--scale', self::WORKER_SERVICE.'='.$workers] : [];
            if ($this->compose(['up', '-d', '--build', ...$scale]) !== 0) {
                if (! $full) {
                    return $this->failedAfterPull('The services could not all be brought up on the new code: bring them up (docker compose -f compose.yml -f production/compose.yml --env-file '.Workplace::PRODUCTION_ENVIRONMENT_FILE.' up -d).', $left, []);
                }

                return $this->failedAfterPull($this->compose(['stop', ...$stopped]) === 0
                    ? 'The migrations applied, and the services could not all be brought up again; those the update had stopped were stopped again.'
                    : 'The migrations applied, the services could not all be brought up again, and those the update had stopped could not be stopped again: stop them (docker compose -f compose.yml -f production/compose.yml --env-file '.Workplace::PRODUCTION_ENVIRONMENT_FILE.' stop '.implode(' ', $stopped).') before mh update is run again, which would otherwise close this update as abandoned.', $left, $stopped);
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
            if (! $this->restartWorkers()) {
                return $this->failedAfterPull('queue:restart failed; restart the workers manually.', $left, []);
            }
            $this->writeChangelog($remote);
        }
        $this->recordFinished($reached);
        $this->terminal->line("Update complete. The version left is {$left}; production/README.md says how to go back to it.");

        return ExitCode::Success->value;
    }

    /**
     * Read, once the code is fetched, whether the update migrates: whether the pull brings a migration, or
     * one is pending already, and say which and why.
     *
     * @param  bool  $stopWorkers  Whether `--stop-workers` asks the update to stop the scheduler and the
     *                             workers too.
     * @return bool Whether it migrates; true where git or the database cannot say.
     */
    private function migrates(bool $stopWorkers): bool
    {
        $brought = $this->migrationsBetween('HEAD', '@{u}');
        if ($brought === null) {
            $this->terminal->line('git could not say which database migrations the pull brings, so this update is taken as one that migrates.');

            return true;
        }
        $pending = $this->migrationsPending();
        if ($pending === null) {
            $this->terminal->line('The database could not be asked whether a migration is pending, so this update is taken as one that migrates.');

            return true;
        }
        if ($brought === [] && $pending === 0) {
            $this->terminal->line('This update brings no database migration and finds none pending, so it stops nothing.');

            return false;
        }
        $why = array_filter([
            $brought === [] ? '' : 'brings the database migrations '.implode(', ', $brought),
            $pending === 0 ? '' : "finds {$pending} database ".($pending === 1 ? 'migration' : 'migrations').' pending',
        ]);
        $this->terminal->line('This update '.implode(' and ', $why)
            .match (true) {
                ! $this->workplace->productionHost => ', so it migrates.',
                $stopWorkers => ', so it stops the door, the scheduler and the workers while it migrates, as --stop-workers asks.',
                default => ', so it stops the door while it migrates; the scheduler and the workers keep running.',
            });

        return true;
    }

    /**
     * The migrations whose files one commit adds or changes over another, in the folders the migrator
     * reads. A file renamed is read as one added under its new name.
     *
     * @param  string  $from  The commit, or revision, before.
     * @param  string  $to  The commit, or revision, after.
     * @return ?list<string> Their names, as the migrator names them; null when git cannot say.
     */
    private function migrationsBetween(string $from, string $to): ?array
    {
        $diff = $this->processes->capture(['git', 'diff', '--name-only', '--no-renames', '--diff-filter=AM', $from, $to, '--', ...self::MIGRATION_FOLDERS], $this->workplace->root);
        if ($diff->exitCode !== 0) {
            return null;
        }
        $files = preg_split('/\R/', trim($diff->output), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return array_values(array_map(static fn (string $file): string => basename($file, '.php'), array_filter($files, static fn (string $file): bool => str_ends_with($file, '.php'))));
    }

    /**
     * How many migrations the database has not applied of those the code now holds, as `mh db status`
     * counts them.
     *
     * @return ?int Null when the status could not be read.
     */
    private function migrationsPending(): ?int
    {
        $status = $this->workplace->capture(['php', '-d', Workplace::ARTISAN_MEMORY, 'artisan', 'mh:db:status']);

        return $status->exitCode === 0 && preg_match(self::STATUS_COUNT, $status->output, $found) === 1 ? (int) $found[1] : null;
    }

    /**
     * Stop the tunnel's connector where it runs, then the door, and the scheduler and the workers where
     * `--stop-workers` asks.
     *
     * @param  bool  $connectorRunning  Whether the connector runs, and so is stopped first.
     * @param  list<string>  $services  The services to stop: {@see DOOR}, with {@see SCHEDULER_AND_WORKERS}
     *                                  where asked.
     * @return ?string What could not be stopped; null when everything was.
     */
    private function stopServices(bool $connectorRunning, array $services): ?string
    {
        if ($connectorRunning) {
            $this->terminal->line('Stopping the tunnel\'s connector first, so no request reaches the stopped door from outside.');
            if ($this->compose([...self::CONNECTOR, 'stop', self::CONNECTOR_SERVICE]) !== 0) {
                return 'The connector could not be stopped';
            }
        }
        $this->terminal->line($services === self::DOOR
            ? 'Stopping the door, so no request is served while the update migrates.'
            : 'Stopping the door, the scheduler and the workers, so nothing writes while the update migrates. '.self::JOBS_IN_FLIGHT);
        if ($this->compose(['stop', ...$services]) !== 0) {
            return $services === self::DOOR ? 'The door could not be stopped' : 'They could not all be stopped';
        }

        return null;
    }

    /**
     * Put the server and the frontend on the new code in a light update: make them again where the pull
     * changed a file of {@see SETTINGS_FILES}; otherwise bring them up, which makes one again only where
     * its image or its configuration changed, and reload the server's PHP-FPM gracefully where the pull
     * changed a file of {@see RELOAD_FILES} and `up -d` did not make the server again. Their code cache
     * serves the rest of the new code within a minute (production/opcache.ini).
     *
     * @param  string  $left  The commit the update left.
     * @param  string  $reached  The commit the pull reached.
     * @return ?string What failed; null when both serve the new code.
     */
    private function serveWithoutRestart(string $left, string $reached): ?string
    {
        $changed = $this->processes->capture(['git', 'diff', '--name-only', $left, $reached, '--', ...self::RELOAD_FILES, ...self::SETTINGS_FILES], $this->workplace->root);
        $files = preg_split('/\R/', trim($changed->output), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        // Where git cannot say what the pull changed, the two are made again, so no old setting is kept.
        if ($changed->exitCode !== 0 || array_intersect($files, self::SETTINGS_FILES) !== []) {
            $this->terminal->line('Making the server and the frontend again, since the code cache\'s settings changed; requests are refused while they start.');

            return $this->compose(['up', '-d', '--force-recreate', ...self::STEP_SERVICES]) === 0
                ? null
                : 'The server and the frontend could not be made again on the new settings.';
        }
        $reload = $files !== [];
        $before = $reload ? $this->serverContainer() : null;
        $this->terminal->line('Bringing the server and the frontend up; one is made again only where its image changed, and the rest of the new code is served within a minute.');
        if ($this->compose(['up', '-d', ...self::STEP_SERVICES]) !== 0) {
            return 'The server and the frontend could not be brought up on the new code.';
        }
        if (! $reload) {
            return null;
        }
        $after = $this->serverContainer();
        if ($before !== null && $after !== null && $before !== $after) {
            $this->terminal->line('The server was made again on its new image, so it loaded its new packages at its start.');

            return null;
        }
        $this->terminal->line('Reloading the server\'s PHP in place, since its packages or its preload script changed; no request is refused.');

        return $this->compose(['kill', '-s', 'USR2', Workplace::SERVICE]) === 0
            ? null
            : 'The server\'s PHP could not be reloaded on its new packages; reload it (docker compose -f compose.yml -f production/compose.yml --env-file '.Workplace::PRODUCTION_ENVIRONMENT_FILE.' kill -s USR2 '.Workplace::SERVICE.').';
    }

    /**
     * The id of the server's container, to tell whether `up -d` made it again.
     *
     * @return ?string Null where docker compose cannot say, or there is none.
     */
    private function serverContainer(): ?string
    {
        $listed = $this->processes->capture($this->workplace->compose(['ps', '--quiet', Workplace::SERVICE]), $this->workplace->root);
        $id = trim($listed->output);

        return $listed->exitCode === 0 && $id !== '' ? $id : null;
    }

    /**
     * Tell the workers to restart on the new code, each once its job is done.
     *
     * @return bool Whether artisan could tell them.
     */
    private function restartWorkers(): bool
    {
        $this->terminal->line('Telling the workers to restart on the new code, each after its job.');

        return $this->workplace->artisan(['queue:restart']) === 0;
    }

    /**
     * Build again each Go program whose folder the pull changed, or whose `bin/` is missing, with the host's
     * `go`, for the target its README names ({@see GO_TARGETS}), into its own `bin/`, each file replaced in
     * one step; then restart the camera barcode reader's user service where the service account has it
     * (OPS-5, HW-18). The reader's and the wall display's programs are left in their `bin/`:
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
            return 'Go is not installed on this host, and '.implode(', ', $toBuild).' must be built: install it with sudo apt-get install -y golang-go (production/README.md, What the host needs); the migrations were not run.';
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
     * @param  string  $architecture  The `GOARCH` it targets.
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
     * program, which the update may build ({@see buildGoPrograms()}); and the remote the pull reads, whose
     * notes the fetch fetches too.
     *
     * @return array{0: ?string, 1: string} What to do instead, null when the update may go on; and the remote.
     */
    private function refusalBeforeAnything(): array
    {
        if ($this->processes->capture(['git', 'symbolic-ref', '-q', 'HEAD'], $this->workplace->root)->exitCode !== 0) {
            return ['The checkout is on no branch, as going back leaves it, so git pull cannot work. Nothing was stopped or changed. Put the branch the host follows on the version running, git checkout -B <the branch the host follows> <the version running> (production/README.md, Going back), then run mh update again.', ''];
        }
        $upstream = $this->processes->capture(['git', 'rev-parse', '--abbrev-ref', '--symbolic-full-name', '@{u}'], $this->workplace->root);
        if ($upstream->exitCode !== 0) {
            return ['The checkout\'s branch follows no upstream, so git pull cannot work. Nothing was stopped or changed. Set it, git branch --set-upstream-to=<the remote>/<its branch>, then run mh update again.', ''];
        }
        // The upstream is written `<remote>/<branch>`, so the remote the pull reads is its first part.
        $remote = explode('/', trim($upstream->output), 2)[0];
        if ($this->goFolders() !== [] && $this->processes->capture(['go', 'version'], $this->workplace->root)->exitCode !== 0) {
            return ['Go is not installed on this host, and the update builds the Go programs with it. Nothing was stopped or changed. Install it with sudo apt-get install -y golang-go (production/README.md, What the host needs), then run mh update again.', $remote];
        }

        return [null, $remote === '' ? 'origin' : $remote];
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
     * PHP runs, once its packages are installed and found ({@see buildRoutes()}, {@see CACHES}). Each is
     * written into that app's own storage (`APP_ROUTES_CACHE` in compose.yml), never into the checkout.
     *
     * @return ?string The folder of the app whose cache could not be built; null when every one was.
     */
    private function buildCaches(): ?string
    {
        foreach ($this->projects() as $project) {
            $this->terminal->line("Building the routes and views of {$project}/.");
            if (! $this->buildRoutes($project)) {
                return $project;
            }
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
     * Build an app's routes beside its route cache and rename them over it, where its PHP runs and as the
     * account that runs it, so a process of the app that finds the cache in use always finds it whole.
     * `route:cache` removes the file it writes before it builds, so it is pointed at a file of its own
     * (`APP_ROUTES_CACHE` with {@see BUILDING} added) in the same folder, which makes the rename one swap.
     * A build that fails is not renamed, and one that writes nothing, as `route:cache` does for an app
     * with no routes, leaves nothing to rename, so the rename fails: either way the cache in use stays as
     * it was.
     *
     * @param  string  $project  The app's folder.
     * @return bool Whether the routes were built and put in place.
     */
    private function buildRoutes(string $project): bool
    {
        $asked = $this->workplace->capture(['php', '-r', self::ASK_ROUTES_CACHE], $project);
        if ($asked->exitCode !== 0) {
            return false;
        }
        $routes = trim($asked->output);
        if ($routes === '') {
            $routes = self::LARAVEL_ROUTES_CACHE;
        }
        $building = ['APP_ROUTES_CACHE' => $routes.self::BUILDING];
        $built = $project === 'server'
            ? $this->workplace->artisan(['route:cache'], $building)
            : $this->workplace->run(['php', 'artisan', 'route:cache'], $project, $building);

        return $built === 0 && $this->workplace->run(['mv', '-f', $routes.self::BUILDING, $routes], $project) === 0;
    }

    /**
     * Write the frontend's changelog from git, here on the host, once the new code serves
     * ({@see ChangelogCommand}), with the notes of the remote the pull reads fetched first, since a note
     * marks as news a commit pushed before its Changelog line was written (docs/codingStandards.md, Git).
     * Neither fails the update: a notes fetch that fails leaves the changes marked by a note alone out,
     * and a changelog that cannot be written leaves the one before, each said.
     *
     * @param  string  $remote  The remote the pull reads.
     */
    private function writeChangelog(string $remote): void
    {
        $this->terminal->line("Writing the frontend's changelog.");
        if ($this->processes->capture(['git', 'fetch', '--quiet', $remote, self::NOTES], $this->workplace->root)->exitCode !== 0) {
            $this->terminal->line("The notes could not be fetched from {$remote}; What's new leaves out the changes a note alone marks.");
        }
        $unwritten = (new ChangelogCommand($this->workplace, $this->processes, $this->terminal, $this->clock))->write();
        if ($unwritten !== null) {
            $this->terminal->line($unwritten.' The admin home shows the one before; run mh changelog once it can be.');
        }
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
     * Whether the door is found stopped, as a full update that failed after its pull leaves it, whether or
     * not it stopped the scheduler and the workers too.
     *
     * @return bool False when it runs, or when docker compose cannot say.
     */
    private function doorStopped(): bool
    {
        $running = $this->processes->capture($this->workplace->compose(['ps', '--status', 'running', '--quiet', ...self::DOOR]), $this->workplace->root);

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
     * Say, before the migrations apply, what they change and what runs while they do: each migration
     * pending, as `mh db status` lists it, with the tables its file names ({@see MigrationTables}), and
     * what the server says runs now (`mh:update:running`), since the front's own PHP may have no database
     * driver; then, where the scheduler and the workers keep running, what that means and how to stop them
     * first. What cannot be read is said, and the update goes on.
     *
     * @param  bool  $workersStopped  Whether the update stopped the scheduler and the workers.
     */
    private function showWhatChanges(bool $workersStopped): void
    {
        $status = $this->workplace->capture(['php', '-d', Workplace::ARTISAN_MEMORY, 'artisan', 'mh:db:status']);
        if ($status->exitCode !== 0) {
            $this->terminal->line('The migrations pending could not be read; the update goes on.');
        } elseif (preg_match_all(self::PENDING_ROW, $status->output, $pending) === 0) {
            $this->terminal->line('No migration is pending.');
        } else {
            $this->terminal->line('The migrations to apply, and the tables each changes:');
            foreach ($pending[1] as $migration) {
                $file = $this->workplace->root.'/'.self::MIGRATION_FOLDERS[0].'/'.$migration.'.php';
                $tables = is_file($file) ? MigrationTables::in((string) @file_get_contents($file)) : [];
                $this->terminal->line("  {$migration}: ".($tables === [] ? 'tables not read' : implode(', ', $tables)));
            }
        }
        $running = $this->workplace->capture(['php', '-d', Workplace::ARTISAN_MEMORY, 'artisan', self::RUNNING]);
        if ($running->exitCode !== 0) {
            $this->terminal->line('What is running now could not be asked; the update goes on.');
        } else {
            $this->terminal->line('What is running now:');
            foreach (preg_split('/\R/', trim($running->output), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $line) {
                $this->terminal->line('  '.$line);
            }
        }
        if (! $workersStopped) {
            $this->terminal->line('The scheduler and the workers keep running while these tables change. A job that writes to one of them as it changes fails and is tried again, and an import run that fails is made good by its next run.'
                .($this->workplace->productionHost ? ' To stop them first, run mh update --stop-workers.' : ''));
        }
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
     * Show what still waits for the part that fulfils it, as `mh stubs waiting` lists it, once the new
     * code declares its phase whole. It fails while there is one, which is said and does not fail the
     * update.
     */
    private function showWaitingStubs(): void
    {
        $this->terminal->line('Listing the contracts still at their stub, once the phase is whole.');
        if ($this->workplace->artisan(['mh:stubs:waiting', '--once-whole']) !== 0) {
            $this->terminal->error('A stub or a registration is still missing, as listed above (or the list could not be read); the update goes on.');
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
     * The record's last line, when it is an update that did not finish. Its backup is made, pending where
     * the update was asked for one and had not made it, or none where none was asked for.
     *
     * @return ?array{at: string, left: string, backup: 'made'|'pending'|'none', ranBy: string, connector: bool}
     */
    private function unfinished(): ?array
    {
        $lines = $this->recordLines();
        if ($lines === [] || preg_match(self::UNFINISHED_LINE, (string) end($lines), $found) !== 1) {
            return null;
        }
        $backup = match (true) {
            str_starts_with($found[3], 'after') => 'made',
            $found[3] === self::BEFORE_BACKUP => 'pending',
            default => 'none',
        };

        return ['at' => $found[1], 'left' => $found[2], 'backup' => $backup, 'ranBy' => $found[4], 'connector' => $found[5] !== ''];
    }

    /**
     * Add the update's line to the record, marked unfinished, before anything is stopped.
     *
     * @param  string  $left  The commit the update leaves.
     * @param  string  $ranBy  Who ran it: the account at the terminal and the host.
     * @param  bool  $backup  Whether the update takes a backup, not made yet.
     * @param  bool  $connector  Whether the update stops the tunnel's connector, to start it again.
     * @return bool Whether it was written.
     */
    private function recordUnfinished(string $left, string $ranBy, bool $backup, bool $connector): bool
    {
        $line = sprintf(
            "%s UTC left %s, %s by %s%s%s\n",
            $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
            $left,
            $backup ? self::BEFORE_BACKUP : self::NO_BACKUP,
            $ranBy,
            $connector ? self::CONNECTOR_STOPPED : '',
            self::UNFINISHED,
        );

        return @file_put_contents($this->recordFile(), $line, FILE_APPEND | LOCK_EX) !== false;
    }

    /**
     * Say something new in the record's unfinished line: that the backup is made, or that the update
     * stops the connector.
     *
     * @param  ?string  $backup  What the line now says of the backup; null to keep what it says.
     * @param  ?bool  $connector  Whether the update stops the connector; null to keep what the line says.
     * @return bool Whether it was written.
     */
    private function rewriteUnfinished(?string $backup, ?bool $connector = null): bool
    {
        $lines = $this->recordLines();
        $last = array_key_last($lines);
        if ($last === null || preg_match(self::UNFINISHED_LINE, $lines[$last], $found) !== 1) {
            return false;
        }
        $stopsConnector = $connector ?? $found[5] !== '';
        $lines[$last] = "{$found[1]} UTC left {$found[2]}, ".($backup ?? $found[3])." by {$found[4]}".($stopsConnector ? self::CONNECTOR_STOPPED : '').self::UNFINISHED;

        return @file_put_contents($this->recordFile(), implode("\n", $lines)."\n", LOCK_EX) !== false;
    }

    /**
     * Mark the record's unfinished line finished, with the version reached, whether a backup was made and
     * its own time kept. A record that cannot be written is said and does not fail the update, which has
     * finished: the version left is printed at the end as well.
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
        $backup = str_starts_with($found[3], 'after') ? self::BACKED_UP : self::NO_BACKUP;
        $lines[$last] = "{$found[1]} UTC left {$found[2]} for {$reached}, {$backup} by {$found[4]}";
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
     * backup, so that the next update is one of its own.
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
     * taken out, and on a production host the services it stopped are started again, the connector last.
     *
     * @param  string  $message  What failed and what was not done.
     * @param  string  $left  The commit the update leaves.
     * @param  bool  $connector  Whether the connector is stopped by the update, and so started again.
     * @param  list<string>  $stopped  The services the update stopped; empty for none.
     * @return int The failure's exit code.
     */
    private function failedBeforePull(string $message, string $left, bool $connector, array $stopped): int
    {
        $this->forgetUnfinished();
        if ($stopped !== [] && $this->compose(['start', ...$stopped]) !== 0) {
            $this->terminal->error($message.' The stopped services could not be started again: docker compose start '.implode(' ', $stopped).($connector ? ', then the connector, production/README.md step 10' : '').". The version running is {$left}.");

            return ExitCode::Error->value;
        }
        if ($this->workplace->productionHost && $connector && $this->compose([...self::CONNECTOR, 'up', '-d', self::CONNECTOR_SERVICE]) !== 0) {
            $this->terminal->error($message.' The tunnel\'s connector could not be started again: production/README.md, step 10.');

            return ExitCode::Error->value;
        }
        $this->terminal->error($message.($stopped !== [] ? ' The stopped services were started again.' : ''));

        return ExitCode::Error->value;
    }

    /**
     * Say what failed after the code was pulled, with the version to go back to. On a production host
     * where the update stopped the door, and the scheduler and the workers where asked, what it stopped
     * stays stopped, and the connector with it, so the next run resumes the update and starts them at its
     * end; where it stopped nothing, the services run on and the next run is an update of its own.
     *
     * @param  string  $message  What failed and what was not done.
     * @param  string  $left  The commit the update left.
     * @param  list<string>  $stopped  The services the update stopped; empty for none.
     * @return int The failure's exit code.
     */
    private function failedAfterPull(string $message, string $left, array $stopped): int
    {
        $state = match (true) {
            $stopped === self::DOOR => ' The door is stopped and stays stopped, and so does the tunnel\'s connector where the update stopped it; the scheduler and the workers run on.',
            $stopped !== [] => ' The door, the scheduler and the workers are stopped and stay stopped, and so does the tunnel\'s connector where the update stopped it.',
            default => $this->workplace->productionHost ? ' The update stopped nothing, and the services run on.' : '',
        };
        $again = $stopped !== [] ? 'mh update run again finishes this one' : 'mh update run again updates afresh';
        $this->terminal->error($message.$state." The version left is {$left}; production/README.md says how to go back to it, and {$again}.");

        return ExitCode::Error->value;
    }
}
