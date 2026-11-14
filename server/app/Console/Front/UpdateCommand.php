<?php

declare(strict_types=1);

namespace App\Console\Front;

use App\Enums\EnvironmentName;
use Psr\Clock\ClockInterface;

/**
 * `mh update`: pull the code, install the packages, apply the pending migrations and restart what does
 * not pick new code up by itself (docs/design.md OPS-5), and in production first take a backup and
 * record the version it leaves, so the previous version can be restored.
 *
 * Each step stops the update when it fails, leaving the steps before it done. Whether this is production
 * is asked of the server's PHP, where it runs (here on a server, in the container on a developer's
 * machine), and read by the one reader of `MH_ENVIRONMENT` ({@see EnvironmentName}), so an unset or
 * unknown value is production here as everywhere; the front's own shell is never asked, since a
 * developer's has no such variable.
 *
 * In production the update is made for a person (`--for`, OPS-31), since its first step is a backup,
 * made by `mh backup run` before anything changes, with the code that made the data. Then the commit the
 * checkout is on is the version left, and before the pull one line saying when, the version left and
 * the person is added to {@see HISTORY_FILE}, marked unfinished; the update's last step marks it
 * finished, with the version reached. An update run again after one that did not finish keeps that
 * line's version left, says it is resuming, takes no second backup (the first one is the one to go back
 * to) and adds no second line. A pull that fails on a first run changes nothing, so its line is taken
 * out again. The version left is printed at the end and in any failure after the pull. Going back is
 * the old code with that backup, by `mh backup restore`, as production/README.md says.
 *
 * On a production host, the one that runs production's containers, the door, the scheduler and both
 * workers ({@see WRITERS}) are stopped before the backup, so nothing writes while it is taken and
 * nothing serves or works on a mix of old and new files; mh-server and mh-frontend stay up, since every
 * step runs in them. After the pull the images are built again and those two services made again on
 * them where anything changed, so the packages are installed for, and the migrations run on, the PHP the
 * services will run. Packages are installed without the development ones, in the Composer tool service,
 * with Composer's scripts off (the tool holds no secret, and a script would boot artisan), the server's
 * trim of Amazon's kit run by name; then each running app finds its packages again (`artisan
 * package:discover`, since each keeps its own manifest). Once the migrations have run, every service but
 * the tunnel's connector, which stays under its profile, is brought up on the new code and images, with
 * as many workers as there were. A failure before the pull starts the stopped services again, since
 * nothing changed; a failure at or after it leaves them stopped, and says so with the version left.
 *
 * On a host that runs the server's PHP itself, packages are installed here, and the workers are told to
 * restart (`queue:restart`; each exits after its job and its restart rule starts it again). PHP-FPM
 * reads the new files on its next request, and the scheduler starts each minute's run as a new process.
 *
 * On a developer's machine packages are installed where each app's PHP runs, and both worker containers
 * are restarted. The migrations run through `mh db upgrade`, which adds the deferred steps.
 *
 *     mh update --for=<person id>        In production
 *     mh update                          On a developer's machine
 */
final readonly class UpdateCommand
{
    /** Where each production update is recorded, from the checkout's root; production/.gitignore keeps it out of git. */
    public const string HISTORY_FILE = 'production/updateHistory';

    /** The PHP that says which environment the server's PHP runs in. */
    private const string ASK_ENVIRONMENT = 'echo (string) getenv("MH_ENVIRONMENT");';

    /** The option that names the person the update is made for. */
    private const string FOR_OPTION = '--for=';

    /** The apps whose packages are installed, by folder. */
    private const array PROJECTS = ['server', Workplace::FRONTEND_FOLDER];

    /** What a production host stops while it updates: the door, the scheduler and both workers. */
    public const array WRITERS = ['mh-web', 'mh-scheduler', 'mh-worker', 'mh-webhook-worker'];

    /** The services every step of a production host's update runs in, made again on a new image. */
    private const array STEP_SERVICES = [Workplace::SERVICE, Workplace::FRONTEND_SERVICE];

    /** The worker service whose number of containers is kept through an update. */
    private const string WORKER_SERVICE = 'mh-worker';

    /** How an unfinished line of the record ends. */
    private const string UNFINISHED = '; unfinished';

    /** An unfinished line of the record: when, the version left, the person. */
    private const string UNFINISHED_LINE = '/^(\S+ \S+) UTC left ([0-9a-f]{40,64}), after a backup made for (\S+); unfinished$/';

    /**
     * @param  Workplace  $workplace  Where the server's PHP runs.
     * @param  ProcessRunner  $processes  How git and docker compose are run.
     * @param  Terminal  $terminal  Where the front writes.
     * @param  ClockInterface  $clock  The time written in the record of an update.
     */
    public function __construct(
        private Workplace $workplace,
        private ProcessRunner $processes,
        private Terminal $terminal,
        private ClockInterface $clock,
    ) {}

    /**
     * Run the update.
     *
     * @param  list<string>  $arguments  Everything after `mh update`: `--for=<person id>`, or nothing.
     */
    public function run(array $arguments = []): int
    {
        $forPerson = null;
        foreach ($arguments as $argument) {
            if (! str_starts_with($argument, self::FOR_OPTION) || strlen($argument) === strlen(self::FOR_OPTION)) {
                $this->terminal->error("mh update takes only --for=<person id>, not '{$argument}'; nothing was done.");

                return ExitCode::Error->value;
            }
            $forPerson = substr($argument, strlen(self::FOR_OPTION));
        }

        $asked = $this->workplace->capture(['php', '-r', self::ASK_ENVIRONMENT]);
        if ($asked->exitCode !== 0) {
            $this->terminal->error('The server\'s PHP could not be asked which environment this is; nothing was done.');

            return ExitCode::Error->value;
        }
        if (EnvironmentName::fromVariable(trim($asked->output)) !== EnvironmentName::Production) {
            return $this->updateDevelopment();
        }
        if ($forPerson === null) {
            $this->terminal->error('In production mh update first takes a backup, made for a person: give --for=<person id>. Nothing was done.');

            return ExitCode::Error->value;
        }

        return $this->updateProduction($forPerson);
    }

    /**
     * The update on a developer's machine: pull, install every package, migrate, restart both workers.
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
        $this->terminal->line('Restarting the workers.');
        if ($this->processes->run($this->workplace->compose(['restart', 'mh-worker', 'mh-webhook-worker']), $this->workplace->root) !== 0) {
            $this->terminal->error('The workers did not restart; run docker compose restart mh-worker mh-webhook-worker.');

            return ExitCode::Error->value;
        }
        $this->terminal->line('Update complete.');

        return ExitCode::Success->value;
    }

    /**
     * The update in production: stop what writes on a production host, back up, record the version
     * left, pull, build, install the packages without the development ones, migrate, and bring every
     * service up on the new code; or, where the server's PHP runs here, tell the workers to restart.
     *
     * @param  string  $forPerson  The id of the person the update, and so its backup, is made for.
     */
    private function updateProduction(string $forPerson): int
    {
        $unfinished = $this->unfinished();
        $left = $unfinished['left'] ?? $this->currentCommit();
        if ($left === null) {
            $this->terminal->error('git could not say which commit the checkout is on; nothing was done.');

            return ExitCode::Error->value;
        }
        if ($unfinished !== null) {
            $this->terminal->line("The update begun at {$unfinished['at']} UTC did not finish; resuming it. The version it left is {$left}, and its backup is the one to go back to, so no second one is taken.");
        }
        $workers = $this->workplace->productionHost ? $this->workerCount() : 0;
        if ($this->workplace->productionHost) {
            $this->terminal->line('Stopping the door, the scheduler and the workers, so nothing writes while the update runs.');
            if ($this->compose(['stop', ...self::WRITERS]) !== 0) {
                return $this->failedBeforePull('They could not all be stopped, so nothing was changed.', $unfinished !== null, $left);
            }
        }

        if ($unfinished === null) {
            $this->terminal->line('Taking a backup before anything changes.');
            if ($this->workplace->artisan(['mh:backup:run', self::FOR_OPTION.$forPerson]) !== 0) {
                return $this->failedBeforePull('The backup failed, so nothing was changed.', false, $left);
            }
            if (! $this->recordUnfinished($left, $forPerson)) {
                return $this->failedBeforePull('The update could not be recorded in '.self::HISTORY_FILE.', so the code was not pulled; nothing was changed but the backup.', false, $left);
            }
        }

        if (! $this->pull()) {
            if ($unfinished === null) {
                $this->forgetUnfinished();
            }

            return $this->failedBeforePull('git pull failed; the code and the database are as they were.', $unfinished !== null, $left);
        }
        $reached = $this->currentCommit() ?? 'unknown';

        if ($this->workplace->productionHost) {
            $this->terminal->line('Building the images again and making the server and the frontend again on them.');
            if ($this->compose(['up', '-d', '--build', ...self::STEP_SERVICES]) !== 0) {
                return $this->failedAfterPull('The images could not be built or the services made again; the packages were not installed.', $left);
            }
        }
        foreach ($this->projects() as $project) {
            $this->terminal->line("Installing the packages of {$project}/.");
            if (! $this->installProduction($project)) {
                return $this->failedAfterPull("composer install failed in {$project}/; the migrations were not run.", $left);
            }
        }
        if ($this->workplace->productionHost) {
            $this->terminal->line('Finding the packages again in the running apps.');
            if ($this->workplace->artisan(['package:discover']) !== 0
                || $this->workplace->run(['php', 'artisan', 'package:discover'], Workplace::FRONTEND_FOLDER) !== 0) {
                return $this->failedAfterPull('artisan package:discover failed; the migrations were not run.', $left);
            }
        }
        if (! $this->upgrade()) {
            return $this->failedAfterPull('The migrations failed; the services were not started on the new code.', $left);
        }

        if ($this->workplace->productionHost) {
            $this->terminal->line('Bringing every service up on the new code.');
            $scale = $workers > 1 ? ['--scale', self::WORKER_SERVICE.'='.$workers] : [];
            if ($this->compose(['up', '-d', '--build', ...$scale]) !== 0) {
                return $this->failedAfterPull('The migrations applied, and the services could not all be brought up again.', $left);
            }
        } else {
            $this->terminal->line('Telling the workers to restart on the new code.');
            if ($this->workplace->artisan(['queue:restart']) !== 0) {
                return $this->failedAfterPull('queue:restart failed; restart the workers by hand.', $left);
            }
        }
        $this->recordFinished($reached);
        $this->terminal->line("Update complete. The version left is {$left}; production/README.md says how to go back to it.");

        return ExitCode::Success->value;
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
     * @return ?array{at: string, left: string, person: string}
     */
    private function unfinished(): ?array
    {
        $lines = $this->recordLines();
        if ($lines === [] || preg_match(self::UNFINISHED_LINE, (string) end($lines), $found) !== 1) {
            return null;
        }

        return ['at' => $found[1], 'left' => $found[2], 'person' => $found[3]];
    }

    /**
     * Add the update's line to the record, marked unfinished, before the pull.
     *
     * @param  string  $left  The commit the update leaves.
     * @param  string  $forPerson  The person its backup was made for.
     * @return bool Whether it was written.
     */
    private function recordUnfinished(string $left, string $forPerson): bool
    {
        $line = sprintf(
            "%s UTC left %s, after a backup made for %s%s\n",
            $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
            $left,
            $forPerson,
            self::UNFINISHED,
        );

        return @file_put_contents($this->recordFile(), $line, FILE_APPEND | LOCK_EX) !== false;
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
        $lines[$last] = "{$found[1]} UTC left {$found[2]} for {$reached}, after a backup made for {$found[3]}";
        if (@file_put_contents($this->recordFile(), implode("\n", $lines)."\n", LOCK_EX) === false) {
            $this->terminal->error('The update could not be marked finished in '.self::HISTORY_FILE."; the version left is {$found[2]}.");
        }
    }

    /**
     * Take out the unfinished line of an update whose pull failed and so changed nothing, so that the
     * next update takes a backup of its own.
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
            $this->terminal->error('The unfinished line could not be taken out of '.self::HISTORY_FILE.'; the next update will resume it without a backup of its own.');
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
     * Say what failed before the code was pulled. On a production host the stopped services are started
     * again, since nothing changed, unless this run resumes one that had already pulled.
     *
     * @param  string  $message  What failed and what was not done.
     * @param  bool  $resuming  Whether this run resumes an update that did not finish.
     * @param  string  $left  The commit the update leaves.
     * @return int The failure's exit code.
     */
    private function failedBeforePull(string $message, bool $resuming, string $left): int
    {
        if ($resuming) {
            return $this->failedAfterPull($message, $left);
        }
        if ($this->workplace->productionHost && $this->compose(['start', ...self::WRITERS]) !== 0) {
            $this->terminal->error($message.' The stopped services could not be started again: docker compose start '.implode(' ', self::WRITERS).'.');

            return ExitCode::Error->value;
        }
        $this->terminal->error($message.($this->workplace->productionHost ? ' The stopped services were started again.' : ''));

        return ExitCode::Error->value;
    }

    /**
     * Say what failed after the code was pulled, with the version to go back to. On a production host
     * the door, the scheduler and the workers stay stopped.
     *
     * @param  string  $message  What failed and what was not done.
     * @param  string  $left  The commit the update left.
     * @return int The failure's exit code.
     */
    private function failedAfterPull(string $message, string $left): int
    {
        $stopped = $this->workplace->productionHost ? ' The door, the scheduler and the workers are stopped and stay stopped.' : '';
        $this->terminal->error($message.$stopped." The version left is {$left}; production/README.md says how to go back to it, and mh update run again finishes this one.");

        return ExitCode::Error->value;
    }
}
