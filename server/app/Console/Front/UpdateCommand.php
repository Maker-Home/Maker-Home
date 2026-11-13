<?php

declare(strict_types=1);

namespace App\Console\Front;

/**
 * `mh update`: pull the code, install the packages, apply the pending migrations and restart what does
 * not pick new code up by itself (docs/design.md OPS-5).
 *
 * Each step stops the update when it fails, leaving the steps before it done. In production
 * (`MH_ENVIRONMENT=production` on the host) packages are installed without the development ones and the
 * workers are told to restart (`queue:restart`; each exits after its job and its unit starts it again).
 * On a developer's machine they are installed where the server's PHP runs and the worker container is
 * restarted. PHP-FPM reads the new files on its next request, and the scheduler starts each minute's run
 * as a new process. The migrations run through `mh db upgrade` when the database commands exist, which
 * adds the deferred steps; until then through Laravel's own `migrate`.
 */
final readonly class UpdateCommand
{
    /**
     * @param  Workplace  $workplace  Where the server's PHP runs.
     * @param  ProcessRunner  $processes  How git, Composer and docker compose are run.
     * @param  HostFacts  $host  Whether this is production.
     * @param  CommandCatalogue  $catalogue  Whether `mh db upgrade` exists.
     * @param  Terminal  $terminal  Where the front writes.
     */
    public function __construct(
        private Workplace $workplace,
        private ProcessRunner $processes,
        private HostFacts $host,
        private CommandCatalogue $catalogue,
        private Terminal $terminal,
    ) {}

    /**
     * Run the update.
     */
    public function run(): int
    {
        $production = $this->host->variable('MH_ENVIRONMENT') === 'production';
        $root = $this->workplace->root;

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
                ? $this->processes->run(['composer', 'install', '--no-dev', '--no-interaction'], $root.'/'.$project)
                : $this->workplace->run(['composer', 'install', '--no-interaction'], $project);
            if ($exit !== 0) {
                $this->terminal->error("composer install failed in {$project}/; the migrations were not run.");

                return ExitCode::Error->value;
            }
        }

        $hasUpgrade = $this->catalogue->resolve(['db', 'upgrade']) !== null;
        $this->terminal->line('Applying the pending migrations.');
        if ($this->workplace->artisan($hasUpgrade ? ['mh:db:upgrade'] : ['migrate', '--force']) !== 0) {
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
