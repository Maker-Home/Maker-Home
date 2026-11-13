<?php

declare(strict_types=1);

namespace App\Console\Front;

use App\Enums\EnvironmentName;

/**
 * `mh update`: pull the code, install the packages, apply the pending migrations and restart what does
 * not pick new code up by itself (docs/design.md OPS-5).
 *
 * Each step stops the update when it fails, leaving the steps before it done. Whether this is production
 * is asked of the server's PHP, where it runs (here on a server, in the container on a developer's
 * machine), and read by the one reader of `MH_ENVIRONMENT` ({@see EnvironmentName}), so an unset or
 * unknown value is production here as everywhere; the front's own shell is never asked, since a
 * developer's has no such variable. In production packages are installed without the development ones
 * and the workers are told to restart (`queue:restart`; each exits after its job and its unit starts it
 * again). On a developer's machine they are installed where the server's PHP runs and the worker
 * container is restarted. PHP-FPM reads the new files on its next request, and the scheduler starts each
 * minute's run as a new process. The migrations run through `mh db upgrade`, which adds the deferred
 * steps.
 */
final readonly class UpdateCommand
{
    /** The PHP that says which environment the server's PHP runs in. */
    private const string ASK_ENVIRONMENT = 'echo (string) getenv("MH_ENVIRONMENT");';

    /**
     * @param  Workplace  $workplace  Where the server's PHP runs.
     * @param  ProcessRunner  $processes  How git, Composer and docker compose are run.
     * @param  Terminal  $terminal  Where the front writes.
     */
    public function __construct(
        private Workplace $workplace,
        private ProcessRunner $processes,
        private Terminal $terminal,
    ) {}

    /**
     * Run the update.
     */
    public function run(): int
    {
        $root = $this->workplace->root;
        $asked = $this->workplace->capture(['php', '-r', self::ASK_ENVIRONMENT]);
        if ($asked->exitCode !== 0) {
            $this->terminal->error('The server\'s PHP could not be asked which environment this is; nothing was done.');

            return ExitCode::Error->value;
        }
        $production = EnvironmentName::fromVariable(trim($asked->output)) === EnvironmentName::Production;

        $this->terminal->line('Pulling the code.');
        if ($this->processes->run(['git', 'pull', '--ff-only'], $root) !== 0) {
            $this->terminal->error('git pull failed; nothing else was done.');

            return ExitCode::Error->value;
        }

        foreach (['server', 'referenceFrontend'] as $project) {
            if (! is_file($root.'/'.$project.'/composer.json')) {
                continue;
            }
            $this->terminal->line("Installing the packages of {$project}/.");
            $exit = $production
                ? $this->workplace->run(['composer', 'install', '--no-dev', '--no-interaction'], $project)
                : $this->workplace->run(['composer', 'install', '--no-interaction'], $project);
            if ($exit !== 0) {
                $this->terminal->error("composer install failed in {$project}/; the migrations were not run.");

                return ExitCode::Error->value;
            }
        }

        $this->terminal->line('Applying the pending migrations.');
        if ($this->workplace->artisan(['mh:db:upgrade']) !== 0) {
            $this->terminal->error('The migrations failed; the services were not restarted.');

            return ExitCode::Error->value;
        }

        if ($production) {
            $this->terminal->line('Telling the workers to restart on the new code.');
            if ($this->workplace->artisan(['queue:restart']) !== 0) {
                $this->terminal->error('queue:restart failed; restart the workers by hand.');

                return ExitCode::Error->value;
            }
        } else {
            $this->terminal->line('Restarting the worker.');
            if ($this->processes->run(['docker', 'compose', 'restart', 'mh-worker'], $root) !== 0) {
                $this->terminal->error('The worker did not restart; run docker compose restart mh-worker.');

                return ExitCode::Error->value;
            }
        }
        $this->terminal->line('Update complete.');

        return ExitCode::Success->value;
    }
}
