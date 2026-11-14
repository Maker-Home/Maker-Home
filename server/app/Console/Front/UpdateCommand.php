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
 * checkout is on is the version left; once the pull has moved it, one line saying when, the version
 * left, the version reached and that the backup was made is added to {@see HISTORY_FILE}, and the
 * version left is printed again at the end and in any failure after the pull. Going back is the old
 * code with that backup, by `mh backup restore`, as production/README.md says. Packages are installed
 * without the development ones: on a production host in the Composer tool service, after which each
 * running app finds its packages again (`artisan package:discover`, since each keeps its own manifest);
 * on a host that runs the server's PHP itself, here. Then the workers are told to restart
 * (`queue:restart`; each exits after its job and its restart rule starts it again). PHP-FPM reads the
 * new files on its next request, and the scheduler starts each minute's run as a new process.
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
     * The update in production: back up, record the version left, pull, install the packages without
     * the development ones, migrate, and tell the workers to restart.
     *
     * @param  string  $forPerson  The id of the person the update, and so its backup, is made for.
     */
    private function updateProduction(string $forPerson): int
    {
        $left = $this->currentCommit();
        if ($left === null) {
            $this->terminal->error('git could not say which commit the checkout is on; nothing was done.');

            return ExitCode::Error->value;
        }

        $this->terminal->line('Taking a backup before anything changes.');
        if ($this->workplace->artisan(['mh:backup:run', self::FOR_OPTION.$forPerson]) !== 0) {
            $this->terminal->error('The backup failed, so nothing was changed.');

            return ExitCode::Error->value;
        }

        if (! $this->pull()) {
            $this->terminal->error('git pull failed; the code and the database are as they were.');

            return ExitCode::Error->value;
        }
        $reached = $this->currentCommit() ?? 'unknown';
        $this->record($left, $reached, $forPerson);

        foreach ($this->projects() as $project) {
            $this->terminal->line("Installing the packages of {$project}/.");
            if ($this->workplace->composer(['install', '--no-dev', '--no-interaction'], $project) !== 0) {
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
            return $this->failedAfterPull('The migrations failed; the workers were not told to restart.', $left);
        }

        $this->terminal->line('Telling the workers to restart on the new code.');
        if ($this->workplace->artisan(['queue:restart']) !== 0) {
            return $this->failedAfterPull('queue:restart failed; restart the workers by hand.', $left);
        }
        $this->terminal->line("Update complete. The version left is {$left}; production/README.md says how to go back to it.");

        return ExitCode::Success->value;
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
     * Add the update's line to the record. A record that cannot be written is said and does not stop
     * the update, which has already pulled the code: the version left is printed at the end as well.
     *
     * @param  string  $left  The commit the update left.
     * @param  string  $reached  The commit it pulled.
     * @param  string  $forPerson  The person it was made for.
     */
    private function record(string $left, string $reached, string $forPerson): void
    {
        $line = sprintf(
            "%s UTC left %s for %s, after a backup made for %s\n",
            $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
            $left,
            $reached,
            $forPerson,
        );
        $file = $this->workplace->root.'/'.self::HISTORY_FILE;
        if (@file_put_contents($file, $line, FILE_APPEND | LOCK_EX) === false) {
            $this->terminal->error("The update could not be recorded in {$file}; the version left is {$left}.");
        }
    }

    /**
     * Say what failed after the code was pulled, with the version to go back to.
     *
     * @param  string  $message  What failed and what was not done.
     * @param  string  $left  The commit the update left.
     * @return int The failure's exit code.
     */
    private function failedAfterPull(string $message, string $left): int
    {
        $this->terminal->error($message." The version left is {$left}; production/README.md says how to go back to it.");

        return ExitCode::Error->value;
    }
}
