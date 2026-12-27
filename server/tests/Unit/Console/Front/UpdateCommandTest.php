<?php

declare(strict_types=1);

namespace Tests\Unit\Console\Front;

use App\Console\Front\ChangelogCommand;
use App\Console\Front\ProcessOutput;
use App\Console\Front\ProcessRunner;
use App\Console\Front\UpdateCommand;
use App\Console\Front\Workplace;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Tests\Support\FixedHostDetails;
use Tests\Support\GoBuildingProcessRunner;
use Tests\Support\MemoryTerminal;
use Tests\Support\RecordingProcessRunner;
use Tests\Support\SnapshottingProcessRunner;

/**
 * `mh update` on a developer's machine and on a production host: what it stops, backs up, migrates, restarts
 * and records, and how a killed update is resumed.
 */
final class UpdateCommandTest extends TestCase
{
    /** The commit a pretend checkout is on before the update. */
    private const string LEFT = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    /** The commit the pretend pull reaches. */
    private const string REACHED = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

    /** The production compose files, as a production host names them. */
    private const string COMPOSE = 'docker compose -f compose.yml -f production/compose.yml --env-file /etc/makerhome/makerhome.env';

    /** Who ran an update, as the record names them: the account at the terminal on the host. */
    private const string RAN_BY = 'admin as makerhome on app1';

    /** Who ran another update. */
    private const string OTHER = 'another as makerhome on app1';

    /** The server's commands on a production host, as mh hands them to its container. */
    private const string SERVER = self::COMPOSE.' exec -T --user 1000:1000 -e HOME=/tmp -e MH_IN_CONTAINER=1 -e MH_OPERATOR_HOST=app1 -e MH_OPERATOR_ACCOUNT=admin as makerhome -w /opt/makerhome/server mh-server';

    /** The server's other programs on a production host, which no person is named to: a capture, or a program that is not artisan. */
    private const string SERVER_PROGRAM = self::COMPOSE.' exec -T --user 1000:1000 -e HOME=/tmp -e MH_IN_CONTAINER=1 -w /opt/makerhome/server mh-server';

    /** Where each app keeps its route cache in production's containers (compose.yml). */
    private const string ROUTES = '/var/lib/makerhome/storage/bootstrapCache/routes.php';

    /** Where Laravel keeps an app's route cache where nothing names one, from the app's folder. */
    private const string LARAVEL_ROUTES = 'bootstrap/cache/routes.php';

    /** What each app is asked of where it keeps its route cache. */
    private const string ASK_ROUTES = 'php -r echo (string) getenv("APP_ROUTES_CACHE");';

    /** The frontend's commands on a production host, as mh hands them to its container. */
    private const string FRONTEND = self::COMPOSE.' exec -T --user 1000:1000 -e HOME=/tmp -w /opt/makerhome/referenceFrontend mh-frontend';

    /** The server's capture of the database's status on a production host, as mh hands it to its container. */
    private const string STATUS = self::COMPOSE.' exec -T --user 1000:1000 -e HOME=/tmp -e MH_IN_CONTAINER=1 -w /opt/makerhome/server mh-server php -d memory_limit=1G artisan mh:db:status';

    /** The server's capture of what runs now on a production host, as mh hands it to its container. */
    private const string RUNNING = self::COMPOSE.' exec -T --user 1000:1000 -e HOME=/tmp -e MH_IN_CONTAINER=1 -w /opt/makerhome/server mh-server php -d memory_limit=1G artisan mh:update:running';

    /** What a full update stops by default: the door. */
    private const string STOP_DOOR = self::COMPOSE.' stop mh-web';

    /** What a full update stops with --stop-workers: the door, the scheduler and the workers. */
    private const string STOP_ALL = self::COMPOSE.' stop mh-web mh-scheduler mh-worker mh-long-worker';

    /** What git is asked of the migrations the pull brings, once the code is fetched. */
    private const string BROUGHT = 'git diff --name-only --no-renames --diff-filter=AM HEAD @{u} -- server/database/migrations';

    /** What git is asked of the migrations the pull brought, once it is done. */
    private const string PULLED = 'git diff --name-only --no-renames --diff-filter=AM '.self::LEFT.' '.self::REACHED.' -- server/database/migrations';

    /** What git is asked, at a light update's end, of the files whose change reloads the server's PHP. */
    private const string RELOADING = 'git diff --name-only '.self::LEFT.' '.self::REACHED.' -- server/composer.lock production/preload.php production/opcache.ini production/opcachePreload.ini';

    /** What git is asked once the new code serves: the notes of the remote the pull reads, then the log the changelog is written from. */
    private const array CHANGELOG = ['git fetch --quiet origin +refs/notes/*:refs/notes/*', 'git log --since=90.days --format=%x1e%h%x1f%ct%x1f%s%x1f%b%x1f%N'];

    /** A migration a pretend pull brings, as git diff names its file. */
    private const string MIGRATION = 'server/database/migrations/2030_06_01_000000_add_a_column.php';

    /** The line of an update recorded and asked for a backup still to be made, at the pretend moment. */
    private const string BEFORE_BACKUP = '2030-06-01 12:30:00 UTC left '.self::LEFT.', before its backup, by '.self::RAN_BY;

    /** The line of an update whose backup is made, at the pretend moment. */
    private const string BACKED_UP = '2030-06-01 12:30:00 UTC left '.self::LEFT.', after a backup made, by '.self::RAN_BY;

    /** The line of an update recorded with no backup, at the pretend moment. */
    private const string NO_BACKUP = '2030-06-01 12:30:00 UTC left '.self::LEFT.', with no backup, by '.self::RAN_BY;

    /** The line of an update that finished with no backup, at the pretend moment. */
    private const string FINISHED = '2030-06-01 12:30:00 UTC left '.self::LEFT.' for '.self::REACHED.', with no backup, by '.self::RAN_BY;

    /** The line of an update that finished after its backup, at the pretend moment. */
    private const string FINISHED_BACKED_UP = '2030-06-01 12:30:00 UTC left '.self::LEFT.' for '.self::REACHED.', after a backup made, by '.self::RAN_BY;

    private string $checkout;

    public function test_on_a_developers_machine_the_update_installs_in_the_container_migrates_and_brings_up_and_restarts_every_worker(): void
    {
        $processes = new RecordingProcessRunner([], [new ProcessOutput(0, 'local')]);

        $this->assertSame(0, $this->update($processes, new FixedHostDetails([], null))->run());
        $this->assertSame([
            'docker compose exec -T -e HOME=/tmp -e MH_IN_CONTAINER=1 -w /opt/makerhome/server mh-server php -r echo (string) getenv("MH_ENVIRONMENT");',
            'git pull --ff-only',
            'docker compose exec -T -e HOME=/tmp -e MH_IN_CONTAINER=1 -w /opt/makerhome/server mh-server composer install --no-interaction',
            'docker compose exec -T -e HOME=/tmp -e MH_IN_CONTAINER=1 -w /opt/makerhome/server mh-server php -d memory_limit=1G artisan mh:db:upgrade',
            'docker compose up -d mh-worker mh-long-worker',
            'docker compose restart mh-worker mh-long-worker',
        ], $processes->commandLines());
        $this->assertFileDoesNotExist($this->checkout.'/'.UpdateCommand::HISTORY_FILE, 'Development keeps no record.');
    }

    public function test_on_a_production_host_an_update_that_brings_a_migration_stops_the_door_says_what_changes_and_runs_migrates_restarts_the_php_and_the_workers_and_brings_everything_up(): void
    {
        touch($this->checkout.'/referenceFrontend/composer.json');
        mkdir($this->checkout.'/server/database/migrations', 0700, true);
        file_put_contents($this->checkout.'/'.self::MIGRATION, "<?php\nreturn new class extends Migration { public function up(): void { Schema::table('people', function (Blueprint \$table): void {}); } };\n");
        $processes = $this->productionRun(true, true, [
            new ProcessOutput(0, self::ROUTES."\n"),
            new ProcessOutput(0, self::ROUTES."\n"),
            new ProcessOutput(0, "312 migrations applied, 2 pending.\n| 2030_06_01_000000_add_a_column | pending |  |\n| 2030_06_01_000001_run_a_service | pending |  |\n"),
            new ProcessOutput(0, "Jobs the workers hold:\n  Run import (long in the job queue), held for 3 minutes\nNo import run is in progress.\n"),
        ]);
        $terminal = new MemoryTerminal;

        $this->assertSame(0, $this->update($processes, self::host([], '1000:1000'), $terminal, true)->run());
        $this->assertSame([
            'git symbolic-ref -q HEAD',
            'git rev-parse --abbrev-ref --symbolic-full-name @{u}',
            'git fetch',
            'git rev-parse HEAD',
            self::BROUGHT,
            self::STATUS,
            self::COMPOSE.' --profile tunnel ps --status running --quiet mh-tunnel',
            self::COMPOSE.' ps --all --quiet mh-worker',
            self::STOP_DOOR,
            'git pull --ff-only',
            'git rev-parse HEAD',
            self::COMPOSE.' up -d --build mh-server mh-frontend',
            self::COMPOSE.' run --rm -T -w /opt/makerhome/server mh-composer composer install --no-dev --no-interaction --no-scripts',
            self::COMPOSE.' run --rm -T -w /opt/makerhome/server mh-composer composer run-script pre-autoload-dump',
            self::COMPOSE.' run --rm -T -w /opt/makerhome/referenceFrontend mh-composer composer install --no-dev --no-interaction --no-scripts',
            self::SERVER.' php -d memory_limit=1G artisan package:discover',
            self::FRONTEND.' php artisan package:discover',
            ...self::serverRoutes(self::ROUTES),
            self::SERVER.' php -d memory_limit=1G artisan view:cache',
            self::SERVER.' php -d memory_limit=1G artisan mh:catalogues:cache',
            ...self::frontendRoutes(self::ROUTES),
            self::FRONTEND.' php artisan view:cache',
            self::STATUS,
            self::RUNNING,
            self::SERVER.' php -d memory_limit=1G artisan mh:db:upgrade',
            self::SERVER.' php -d memory_limit=1G artisan mh:plugins:waiting',
            self::SERVER.' php -d memory_limit=1G artisan mh:stubs:waiting --once-whole',
            self::COMPOSE.' restart mh-server mh-frontend',
            self::SERVER.' php -d memory_limit=1G artisan queue:restart',
            ...self::CHANGELOG,
            self::COMPOSE.' up -d --build --scale mh-worker=1',
        ], $processes->commandLines(), 'No container is asked which environment this is: the host\'s own file says. No backup is taken unasked. The scheduler and the workers run on, and the workers restart on the new code.');
        $this->assertStringContainsString('This update brings the database migrations 2030_06_01_000000_add_a_column, so it stops the door while it migrates; the scheduler and the workers keep running.', $terminal->output());
        $this->assertStringContainsString("The migrations to apply, and the tables each changes:\n  2030_06_01_000000_add_a_column: people\n  2030_06_01_000001_run_a_service: tables not read\n", $terminal->output());
        $this->assertStringContainsString("What is running now:\n  Jobs the workers hold:\n    Run import (long in the job queue), held for 3 minutes\n  No import run is in progress.\n", $terminal->output());
        $this->assertStringContainsString('The scheduler and the workers keep running while these tables change. A job that writes to one of them as it changes fails and is tried again, and an import run that fails is made good by its next run. To stop them first, run mh update --stop-workers.', $terminal->output());
        $this->assertStringContainsString('The version left is '.self::LEFT, $terminal->output());
        $this->assertStringNotContainsString('An import run gets ten minutes to finish', $terminal->output(), 'Nothing a worker holds is ended.');
        $this->assertStringNotContainsString('mh-tunnel', implode("\n", array_slice($processes->commandLines(), 7)), 'A connector that was not running is left so.');
        $this->assertSame(self::FINISHED."\n", file_get_contents($this->checkout.'/'.UpdateCommand::HISTORY_FILE), 'The line says no backup was taken.');
    }

    public function test_on_a_production_host_an_update_that_brings_no_migration_stops_nothing_and_restarts_the_server_the_frontend_and_the_workers(): void
    {
        $processes = $this->productionRun(true, false);
        $terminal = new MemoryTerminal;

        $this->assertSame(0, $this->update($processes, self::host([], '1000:1000'), $terminal, true)->run());
        $this->assertFileExists($this->checkout.'/'.ChangelogCommand::FILE, 'The frontend\'s changelog is written from git.');
        $this->assertSame([
            'git symbolic-ref -q HEAD',
            'git rev-parse --abbrev-ref --symbolic-full-name @{u}',
            'git fetch',
            'git rev-parse HEAD',
            self::BROUGHT,
            self::STATUS,
            self::COMPOSE.' ps --all --quiet mh-worker',
            'git pull --ff-only',
            'git rev-parse HEAD',
            self::PULLED,
            self::COMPOSE.' build mh-server mh-frontend',
            self::COMPOSE.' run --rm -T -w /opt/makerhome/server mh-composer composer install --no-dev --no-interaction --no-scripts',
            self::COMPOSE.' run --rm -T -w /opt/makerhome/server mh-composer composer run-script pre-autoload-dump',
            self::SERVER.' php -d memory_limit=1G artisan package:discover',
            self::FRONTEND.' php artisan package:discover',
            ...self::serverRoutes(self::LARAVEL_ROUTES),
            self::SERVER.' php -d memory_limit=1G artisan view:cache',
            self::SERVER.' php -d memory_limit=1G artisan mh:catalogues:cache',
            self::SERVER.' php -d memory_limit=1G artisan mh:plugins:waiting',
            self::SERVER.' php -d memory_limit=1G artisan mh:stubs:waiting --once-whole',
            self::RELOADING,
            self::COMPOSE.' up -d mh-server mh-frontend',
            self::SERVER.' php -d memory_limit=1G artisan queue:restart',
            ...self::CHANGELOG,
            self::COMPOSE.' up -d --build --scale mh-worker=1',
        ], $processes->commandLines(), 'No connector, door, scheduler or worker is stopped, nothing is migrated or restarted, and the server and the frontend are brought up only once the new code is ready, made again only where their image changed.');
        $this->assertStringContainsString('This update brings no database migration and finds none pending, so it stops nothing.', $terminal->output());
        $this->assertSame(self::FINISHED."\n", file_get_contents($this->checkout.'/'.UpdateCommand::HISTORY_FILE));
    }

    public function test_an_update_that_brings_no_migration_reloads_the_servers_php_for_new_packages_and_makes_both_again_for_new_cache_settings(): void
    {
        $tail = static fn (RecordingProcessRunner $processes): array => array_slice($processes->commandLines(), array_search(self::RELOADING, $processes->commandLines(), true) + 1, 4);

        $reloaded = $this->lightRun([new ProcessOutput(0, "production/preload.php\nserver/composer.lock\n"), new ProcessOutput(0, "c0ffee\n"), new ProcessOutput(0, "c0ffee\n")]);
        $this->assertSame([
            self::COMPOSE.' ps --quiet mh-server',
            self::COMPOSE.' up -d mh-server mh-frontend',
            self::COMPOSE.' ps --quiet mh-server',
            self::COMPOSE.' kill -s USR2 mh-server',
        ], $tail($reloaded), 'The same server, whose preloaded framework is the old one, reloads gracefully; the frontend preloads nothing.');

        $remade = $this->lightRun([new ProcessOutput(0, "server/composer.lock\n"), new ProcessOutput(0, "c0ffee\n"), new ProcessOutput(0, "decade\n")]);
        $this->assertNotContains(self::COMPOSE.' kill -s USR2 mh-server', $remade->commandLines(), 'A server up -d made again preloaded the new packages at its start.');

        $settings = $this->lightRun([new ProcessOutput(0, "production/opcache.ini\nserver/composer.lock\n")]);
        $this->assertSame([
            self::COMPOSE.' up -d --force-recreate mh-server mh-frontend',
            self::SERVER.' php -d memory_limit=1G artisan queue:restart',
        ], array_slice($tail($settings), 0, 2), 'A mount of one settings file shows the new file only to a container made again, so both are made again and nothing is reloaded.');
    }

    public function test_a_migration_already_pending_makes_the_update_stop_the_door_and_migrate_and_what_runs_unasked_is_said(): void
    {
        $processes = new RecordingProcessRunner([], [...self::onBranch(), new ProcessOutput(0, self::LEFT), self::brought(false), self::pending(1), new ProcessOutput(0, ''), new ProcessOutput(0, "1a2b\n"), new ProcessOutput(0, self::REACHED), new ProcessOutput(0, self::ROUTES."\n"), self::pending(1), new ProcessOutput(1, '')]);
        $terminal = new MemoryTerminal;

        $this->assertSame(0, $this->update($processes, self::host([], '1000:1000'), $terminal, true)->run());
        $lines = $processes->commandLines();
        $this->assertContains(self::STOP_DOOR, $lines);
        $this->assertContains(self::SERVER.' php -d memory_limit=1G artisan mh:db:upgrade', $lines);
        $this->assertStringContainsString('This update finds 1 database migration pending, so it stops the door', $terminal->output());
        $this->assertStringContainsString('What is running now could not be asked; the update goes on.', $terminal->output(), 'A server that cannot say does not stop the update.');
    }

    public function test_a_migration_the_pull_brings_that_the_fetch_did_not_show_stops_the_door_before_the_build_and_migrates(): void
    {
        $processes = new RecordingProcessRunner([], [...self::onBranch(), new ProcessOutput(0, self::LEFT), self::brought(false), self::pending(), new ProcessOutput(0, "1a2b\n"), new ProcessOutput(0, self::REACHED), self::brought(true), new ProcessOutput(0, '')]);
        $terminal = new MemoryTerminal;

        $this->assertSame(0, $this->update($processes, self::host([], '1000:1000'), $terminal, true)->run());
        $lines = $processes->commandLines();
        $pulled = array_search(self::PULLED, $lines, true);
        $this->assertSame([
            self::COMPOSE.' --profile tunnel ps --status running --quiet mh-tunnel',
            self::STOP_DOOR,
            self::COMPOSE.' up -d --build mh-server mh-frontend',
        ], array_slice($lines, (int) $pulled + 1, 3));
        $this->assertContains(self::SERVER.' php -d memory_limit=1G artisan mh:db:upgrade', $lines);
        $this->assertContains(self::COMPOSE.' restart mh-server mh-frontend', $lines, 'It goes on as an update that migrates.');
        $this->assertStringContainsString('which the fetch had not shown', $terminal->output());
    }

    public function test_with_backup_an_update_that_stops_nothing_backs_up_with_everything_running_and_a_failed_backup_stops_it_before_the_pull(): void
    {
        $processes = $this->productionRun(true, false);
        $this->assertSame(0, $this->update($processes, self::host([], '1000:1000'), null, true)->run(['--backup']));
        $lines = $processes->commandLines();
        $this->assertSame([self::SERVER.' php -d memory_limit=1G artisan mh:backup:run', 'git pull --ff-only'], array_slice($lines, 7, 2));
        $this->assertSame([], array_values(array_filter($lines, static fn (string $line): bool => str_contains($line, ' stop '))), 'Nothing is stopped for the backup.');
        $this->assertSame(self::FINISHED_BACKED_UP."\n", file_get_contents($this->checkout.'/'.UpdateCommand::HISTORY_FILE));

        unlink($this->checkout.'/'.UpdateCommand::HISTORY_FILE);
        $failed = new RecordingProcessRunner([0, 1], [...self::onBranch(), new ProcessOutput(0, self::LEFT), self::brought(false), self::pending(), new ProcessOutput(0, "1a2b\n")]);
        $terminal = new MemoryTerminal;
        $this->assertSame(1, $this->update($failed, self::host([], '1000:1000'), $terminal, true)->run(['--backup']));
        $failedLines = $failed->commandLines();
        $this->assertSame(self::SERVER.' php -d memory_limit=1G artisan mh:backup:run', end($failedLines), 'No pull, and nothing to start again.');
        $this->assertStringContainsString('The backup failed, so nothing was changed.', $terminal->errors());
        $this->assertSame('', file_get_contents($this->checkout.'/'.UpdateCommand::HISTORY_FILE), 'Its line is taken out again.');
    }

    public function test_with_backup_an_update_that_migrates_backs_up_once_the_door_is_stopped_and_the_line_says_the_backup_once_it_is_made(): void
    {
        $inner = new RecordingProcessRunner([], [...self::onBranch(), new ProcessOutput(0, self::LEFT), self::brought(true), self::pending(), new ProcessOutput(0, "7t7t\n"), new ProcessOutput(0, "1a2b\n"), new ProcessOutput(0, self::REACHED)]);
        $processes = new SnapshottingProcessRunner($inner, $this->checkout.'/'.UpdateCommand::HISTORY_FILE);

        $this->assertSame(0, $this->update($processes, self::host([], '1000:1000'), null, true)->run(['--backup']));
        $this->assertSame(self::BEFORE_BACKUP.', with the connector stopped; unfinished', $processes->lastLineAt(self::COMPOSE.' --profile tunnel stop mh-tunnel'), 'A kill once the connector is stopped leaves a line that says so.');
        $this->assertSame(self::BEFORE_BACKUP.', with the connector stopped; unfinished', $processes->lastLineAt(self::SERVER.' php -d memory_limit=1G artisan mh:backup:run'));
        $this->assertSame(self::BACKED_UP.', with the connector stopped; unfinished', $processes->lastLineAt('git pull --ff-only'));
        $lines = $inner->commandLines();
        $this->assertSame([self::STOP_DOOR, self::SERVER.' php -d memory_limit=1G artisan mh:backup:run'], array_slice($lines, 9, 2));
        $this->assertSame(self::FINISHED_BACKED_UP."\n", file_get_contents($this->checkout.'/'.UpdateCommand::HISTORY_FILE));
    }

    public function test_with_stop_workers_an_update_that_migrates_stops_the_scheduler_and_the_workers_with_the_door_and_starts_them_again_at_its_end(): void
    {
        $processes = $this->productionRun(true);
        $terminal = new MemoryTerminal;

        $this->assertSame(0, $this->update($processes, self::host([], '1000:1000'), $terminal, true)->run(['--stop-workers']));
        $lines = $processes->commandLines();
        $this->assertSame(self::STOP_ALL, $lines[8]);
        $this->assertNotContains(self::SERVER.' php -d memory_limit=1G artisan queue:restart', $lines, 'The stopped workers start on the new code.');
        $this->assertSame(self::COMPOSE.' up -d --build --scale mh-worker=1', end($lines), 'Every service is brought up again at the end.');
        $this->assertStringContainsString('so it stops the door, the scheduler and the workers while it migrates, as --stop-workers asks.', $terminal->output());
        $this->assertStringContainsString('An import run gets ten minutes to finish: one still going then is ended, failed by the next start of its source, and its job\'s second try leaves it.', $terminal->output(), 'The run says what the stop does to a job in flight.');
        $this->assertStringNotContainsString('To stop them first', $terminal->output());
    }

    public function test_backup_and_stop_workers_are_taken_in_either_order_and_a_failed_backup_starts_again_all_that_was_stopped(): void
    {
        $backedUp = $this->productionRun(true);
        $this->assertSame(0, $this->update($backedUp, self::host([], '1000:1000'), null, true)->run(['--stop-workers', '--backup']));
        $this->assertSame([self::STOP_ALL, self::SERVER.' php -d memory_limit=1G artisan mh:backup:run'], array_slice($backedUp->commandLines(), 8, 2));
        $this->assertSame(self::FINISHED_BACKED_UP."\n", file_get_contents($this->checkout.'/'.UpdateCommand::HISTORY_FILE));

        unlink($this->checkout.'/'.UpdateCommand::HISTORY_FILE);
        // fetch, stop, then the backup fails.
        $failed = new RecordingProcessRunner([0, 0, 1], [...self::onBranch(), new ProcessOutput(0, self::LEFT), self::brought(true), self::pending(), new ProcessOutput(0, ''), new ProcessOutput(0, '')]);
        $terminal = new MemoryTerminal;
        $this->assertSame(1, $this->update($failed, self::host([], '1000:1000'), $terminal, true)->run(['--backup', '--stop-workers']));
        $failedLines = $failed->commandLines();
        $this->assertSame(self::COMPOSE.' start mh-web mh-scheduler mh-worker mh-long-worker', end($failedLines));
        $this->assertStringContainsString('The stopped services were started again.', $terminal->errors());
    }

    public function test_a_light_update_ignores_stop_workers_and_says_so(): void
    {
        $processes = $this->productionRun(true, false);
        $terminal = new MemoryTerminal;

        $this->assertSame(0, $this->update($processes, self::host([], '1000:1000'), $terminal, true)->run(['--stop-workers']));
        $this->assertSame([], array_values(array_filter($processes->commandLines(), static fn (string $line): bool => str_contains($line, ' stop '))), 'Nothing is stopped.');
        $this->assertStringContainsString('--stop-workers is for an update that migrates; this one stops nothing.', $terminal->output());
    }

    public function test_on_a_production_host_routes_that_cannot_be_built_or_put_in_place_stop_the_update_before_the_migrations_and_leave_the_routes_in_use(): void
    {
        // fetch, stop, pull, up, the server's install, the trim, both discoveries, then the server's routes fail.
        $processes = new RecordingProcessRunner([0, 0, 0, 0, 0, 0, 0, 0, 1], [...self::onBranch(), new ProcessOutput(0, self::LEFT), self::brought(true), self::pending(), new ProcessOutput(0, ''), new ProcessOutput(0, "1a2b\n"), new ProcessOutput(0, self::REACHED), new ProcessOutput(0, self::ROUTES."\n")]);
        $terminal = new MemoryTerminal;

        $this->assertSame(1, $this->update($processes, self::host([], '1000:1000'), $terminal, true)->run());
        $lines = $processes->commandLines();
        $this->assertSame(array_slice(self::serverRoutes(self::ROUTES), 0, 2), array_slice($lines, -2), 'The routes are built beside the file in use, and nothing comes after: no rename, no migration, no restart, no service started.');
        $this->assertStringContainsString('The routes and views of server/ could not be built; the migrations were not run.', $terminal->errors());
        $this->assertStringContainsString('The door is stopped and stays stopped', $terminal->errors());

        unlink($this->checkout.'/'.UpdateCommand::HISTORY_FILE);
        // The same, but the build leaves nothing to rename, so the rename fails.
        $unrenamed = new RecordingProcessRunner([0, 0, 0, 0, 0, 0, 0, 0, 0, 1], [...self::onBranch(), new ProcessOutput(0, self::LEFT), self::brought(true), self::pending(), new ProcessOutput(0, ''), new ProcessOutput(0, "1a2b\n"), new ProcessOutput(0, self::REACHED), new ProcessOutput(0, self::ROUTES."\n")]);
        $this->assertSame(1, $this->update($unrenamed, self::host([], '1000:1000'), null, true)->run());
        $unrenamedLines = $unrenamed->commandLines();
        $this->assertSame(self::serverRoutes(self::ROUTES), array_slice($unrenamedLines, -3), 'Nothing after the failed rename.');
    }

    public function test_an_update_killed_before_the_backup_it_was_asked_for_is_resumed_with_the_backup_taken_and_the_connector_started_at_its_end(): void
    {
        file_put_contents($this->checkout.'/'.UpdateCommand::HISTORY_FILE, self::BEFORE_BACKUP.", with the connector stopped; unfinished\n");
        // The door is found stopped, as the kill left it.
        $again = new RecordingProcessRunner([], [...self::onBranch(), new ProcessOutput(0, ''), new ProcessOutput(0, "1a2b\n"), new ProcessOutput(0, self::REACHED)]);
        $terminal = new MemoryTerminal;

        $this->assertSame(0, $this->update($again, self::host([], '1000:1000'), $terminal, true)->run());
        $lines = $again->commandLines();
        $this->assertContains(self::SERVER.' php -d memory_limit=1G artisan mh:backup:run', $lines, 'The backup the killed run never finished is taken, though this run did not ask.');
        $this->assertNotContains(self::COMPOSE.' --profile tunnel ps --status running --quiet mh-tunnel', $lines, 'The line says the connector was stopped; it is not asked again.');
        $this->assertSame(self::COMPOSE.' --profile tunnel up -d mh-tunnel', end($lines));
        $this->assertStringContainsString('it had not yet taken the backup it was asked for', $terminal->output());
        $this->assertSame(self::FINISHED_BACKED_UP."\n", file_get_contents($this->checkout.'/'.UpdateCommand::HISTORY_FILE), 'One line, finished.');
    }

    public function test_a_line_closed_as_abandoned_keeps_the_connector_it_stopped_and_this_update_starts_it_at_its_end(): void
    {
        file_put_contents($this->checkout.'/'.UpdateCommand::HISTORY_FILE, self::BEFORE_BACKUP.", with the connector stopped; unfinished\n");
        // Someone started the door again by hand; the connector is still stopped.
        $again = new RecordingProcessRunner([], [...self::onBranch(), new ProcessOutput(0, "9z8y\n"), new ProcessOutput(0, self::LEFT), self::brought(false), self::pending(), new ProcessOutput(0, "1a2b\n"), new ProcessOutput(0, self::REACHED)]);
        $terminal = new MemoryTerminal;

        $this->assertSame(0, $this->update($again, self::host([], '1000:1000', 'another as makerhome'), $terminal, true)->run());
        $lines = $again->commandLines();
        $this->assertSame(self::COMPOSE.' --profile tunnel up -d mh-tunnel', end($lines));
        $this->assertNotContains(self::COMPOSE.' --profile tunnel stop mh-tunnel', $lines, 'A connector not running is not stopped.');
        $this->assertStringContainsString('starts again at its end', $terminal->output());
        $this->assertSame(
            self::BEFORE_BACKUP.", with the connector stopped; abandoned\n"
            .'2030-06-01 12:30:00 UTC left '.self::LEFT.' for '.self::REACHED.', with no backup, by '.self::OTHER."\n",
            file_get_contents($this->checkout.'/'.UpdateCommand::HISTORY_FILE),
            'The abandoned line keeps what it said.',
        );
    }

    public function test_a_failed_update_is_resumed_while_no_container_runs_since_the_host_file_says_it_is_production(): void
    {
        $this->failAfterThePullOnAProductionHost();

        // mh-server does not start on the new image: an exec into it would fail, so none is made.
        $again = new RecordingProcessRunner([], [...self::onBranch(), new ProcessOutput(0, ''), new ProcessOutput(0, "1a2b\n"), new ProcessOutput(0, self::REACHED)]);
        $terminal = new MemoryTerminal;
        $this->assertSame(0, $this->update($again, self::host([], '1000:1000'), $terminal, true)->run());

        $lines = $again->commandLines();
        $built = (int) array_search(self::COMPOSE.' up -d --build mh-server mh-frontend', $lines, true);
        $this->assertSame([], array_values(array_filter(array_slice($lines, 0, $built), static fn (string $line): bool => str_contains($line, 'getenv') || str_contains($line, 'mh:db:status'))), 'No container was asked anything before the build.');
        $this->assertSame(self::COMPOSE.' up -d --build mh-server mh-frontend', $lines[array_search('git pull --ff-only', $lines, true) + 2], 'The pull and the build come first, which make mh-server again.');
        $this->assertStringContainsString('resuming it', $terminal->output());
    }

    public function test_a_production_host_reads_its_environment_from_its_own_file(): void
    {
        $file = $this->checkout.'/hostEnvironment.env';
        file_put_contents($file, "# a comment\nMH_ENVIRONMENT=local\nMH_DB=makerhome\nMH_ENVIRONMENT=\"production\"\n");
        $processes = new RecordingProcessRunner;

        $this->assertSame('production', (new Workplace(new FixedHostDetails, $processes, $this->checkout, true, $file))->productionEnvironment(), 'The last assignment counts, unquoted.');
        $this->assertNull((new Workplace(new FixedHostDetails, $processes, $this->checkout, true, $this->checkout.'/none.env'))->productionEnvironment(), 'A file that cannot be read names none, which is production.');
        file_put_contents($file, "MH_ENVIRONMENT=local\n");
        $this->assertSame(0, $this->update($processes, new FixedHostDetails([], '1000:1000'), null, true, $file)->run());
        $this->assertSame('git pull --ff-only', $processes->commandLines()[0], 'A host whose file says local updates as a developer\'s machine, asking nothing first.');
    }

    public function test_on_a_production_host_the_update_brings_back_as_many_workers_as_there_were(): void
    {
        $processes = new RecordingProcessRunner([], [...self::onBranch(), new ProcessOutput(0, self::LEFT."\n"), self::brought(true), self::pending(), new ProcessOutput(0, ''), new ProcessOutput(0, "1a2b\n3c4d\n5e6f\n"), new ProcessOutput(0, self::REACHED."\n")]);

        $this->assertSame(0, $this->update($processes, self::host([], '1000:1000'), null, true)->run());
        $lines = $processes->commandLines();
        $this->assertSame(self::COMPOSE.' up -d --build --scale mh-worker=3', end($lines));

        $unknown = new RecordingProcessRunner([], [...self::onBranch(), new ProcessOutput(0, self::LEFT."\n"), self::brought(true), self::pending(), new ProcessOutput(0, ''), new ProcessOutput(1, ''), new ProcessOutput(0, self::REACHED."\n")]);
        $this->assertSame(0, $this->update($unknown, self::host([], '1000:1000'), null, true)->run());
        $unknownLines = $unknown->commandLines();
        $this->assertSame(self::COMPOSE.' up -d --build', end($unknownLines), 'Where docker compose cannot say how many there were, the number compose.yml sets comes back.');
    }

    public function test_on_a_production_host_a_failure_before_the_pull_starts_the_services_again_and_one_after_it_leaves_them_stopped(): void
    {
        $failedBackup = new RecordingProcessRunner([0, 0, 1], [...self::onBranch(), new ProcessOutput(0, self::LEFT), self::brought(true), self::pending(), new ProcessOutput(0, ''), new ProcessOutput(0, '')]);
        $beforeTerminal = new MemoryTerminal;
        $this->assertSame(1, $this->update($failedBackup, self::host([], '1000:1000'), $beforeTerminal, true)->run(['--backup']));
        $beforeLines = $failedBackup->commandLines();
        $this->assertSame(self::COMPOSE.' start mh-web', end($beforeLines), 'Only what the update stopped is started again.');
        $this->assertStringContainsString('The stopped services were started again.', $beforeTerminal->errors());
        $this->assertSame('', file_get_contents($this->checkout.'/'.UpdateCommand::HISTORY_FILE), 'Nothing changed, so the line is taken out again.');

        $afterTerminal = new MemoryTerminal;
        $this->failAfterThePullOnAProductionHost($afterTerminal);
        $this->assertStringContainsString('The door is stopped and stays stopped', $afterTerminal->errors());
        $this->assertStringContainsString('the scheduler and the workers run on', $afterTerminal->errors());
        $this->assertStringContainsString('The version left is '.self::LEFT, $afterTerminal->errors());
    }

    public function test_a_last_step_that_half_starts_the_services_stops_them_again_and_the_rerun_finishes_the_one_line(): void
    {
        // fetch, tunnel stop, stop, pull, up, install, trim, both discoveries, the routes, views and catalogue, migrations, the waiting plugins and stubs, the restart, the workers' restart, then the last up fails.
        $failed = new RecordingProcessRunner([0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 1], [...self::onBranch(), new ProcessOutput(0, self::LEFT), self::brought(true), self::pending(), new ProcessOutput(0, "7t7t\n"), new ProcessOutput(0, "1a2b\n"), new ProcessOutput(0, self::REACHED)]);
        $terminal = new MemoryTerminal;
        $this->assertSame(1, $this->update($failed, self::host([], '1000:1000'), $terminal, true)->run());
        $lines = $failed->commandLines();
        $this->assertSame([self::COMPOSE.' up -d --build --scale mh-worker=1', self::STOP_DOOR], array_slice($lines, -2), 'What the update stopped is stopped again.');
        $this->assertStringContainsString('stopped again', $terminal->errors());

        $again = new RecordingProcessRunner([], [...self::onBranch(), new ProcessOutput(0, ''), new ProcessOutput(0, "1a2b\n"), new ProcessOutput(0, self::REACHED)]);
        $this->assertSame(0, $this->update($again, self::host([], '1000:1000'), null, true)->run());
        $againLines = $again->commandLines();
        $this->assertSame(self::COMPOSE.' --profile tunnel up -d mh-tunnel', end($againLines));
        $this->assertSame(self::FINISHED."\n", file_get_contents($this->checkout.'/'.UpdateCommand::HISTORY_FILE), 'One line, from the old version to the new.');
    }

    public function test_a_production_update_records_the_version_it_left_and_who_ran_it(): void
    {
        $this->assertSame(0, $this->update($this->productionRun(), self::host(['pdo_pgsql']))->run());
        $this->assertSame(0, $this->update($this->productionRun(), self::host(['pdo_pgsql'], '1000:1000', 'another as makerhome'))->run());

        $this->assertSame(
            self::FINISHED."\n"
            .'2030-06-01 12:30:00 UTC left '.self::LEFT.' for '.self::REACHED.', with no backup, by '.self::OTHER."\n",
            file_get_contents($this->checkout.'/'.UpdateCommand::HISTORY_FILE),
        );
    }

    public function test_an_update_run_with_no_backup_and_left_with_the_services_stopped_is_resumed_with_none_whatever_this_run_asks(): void
    {
        $this->failAfterThePullOnAProductionHost();

        // The checkout is on the pulled commit now; the door is found stopped.
        $again = new RecordingProcessRunner([], [...self::onBranch(), new ProcessOutput(0, ''), new ProcessOutput(0, "1a2b\n"), new ProcessOutput(0, self::REACHED)]);
        $terminal = new MemoryTerminal;
        $this->assertSame(0, $this->update($again, self::host([], '1000:1000'), $terminal, true)->run(['--backup']));

        $lines = $again->commandLines();
        $this->assertSame(self::COMPOSE.' ps --status running --quiet mh-web', $lines[3]);
        $this->assertSame([], array_values(array_filter($lines, static fn (string $line): bool => str_contains($line, 'mh:backup:run'))), 'No backup, though --backup asks.');
        $this->assertContains(self::SERVER.' php -d memory_limit=1G artisan mh:db:upgrade', $lines);
        $this->assertSame(self::COMPOSE.' up -d --build --scale mh-worker=1', end($lines));
        $this->assertStringContainsString('it was run with no backup, so this run takes none, whatever --backup asks.', $terminal->output());
        $this->assertStringContainsString('The version left is '.self::LEFT, $terminal->output());
        $this->assertSame(self::FINISHED."\n", file_get_contents($this->checkout.'/'.UpdateCommand::HISTORY_FILE), 'No second line.');
    }

    public function test_the_earlier_codes_unfinished_line_naming_a_person_is_resumed_with_no_second_backup_and_the_connector_started_at_its_end(): void
    {
        file_put_contents($this->checkout.'/'.UpdateCommand::HISTORY_FILE, '2030-06-01 12:30:00 UTC left '.self::LEFT.", after a backup made for 0PersonI, with the connector stopped; unfinished\n");
        // The earlier code stopped after its pull; the door is found stopped.
        $again = new RecordingProcessRunner([], [...self::onBranch(), new ProcessOutput(0, ''), new ProcessOutput(0, "1a2b\n"), new ProcessOutput(0, self::REACHED)]);
        $terminal = new MemoryTerminal;

        $this->assertSame(0, $this->update($again, self::host([], '1000:1000'), $terminal, true)->run());
        $lines = $again->commandLines();
        $this->assertSame([], array_values(array_filter($lines, static fn (string $line): bool => str_contains($line, 'mh:backup:run'))), 'No second backup.');
        $this->assertSame(self::COMPOSE.' --profile tunnel up -d mh-tunnel', end($lines));
        $this->assertStringContainsString('The version left is '.self::LEFT, $terminal->output());
        $this->assertSame('2030-06-01 12:30:00 UTC left '.self::LEFT.' for '.self::REACHED.", after a backup made, by 0PersonI\n", file_get_contents($this->checkout.'/'.UpdateCommand::HISTORY_FILE), 'One line, finished.');
    }

    public function test_an_unfinished_line_of_an_update_that_stopped_nothing_is_closed_as_abandoned_and_the_run_is_an_update_of_its_own_with_no_backup(): void
    {
        file_put_contents($this->checkout.'/'.UpdateCommand::HISTORY_FILE, self::NO_BACKUP."; unfinished\n");
        // An update that stopped nothing failed after its pull; the services run.
        $again = new RecordingProcessRunner([], [...self::onBranch(), new ProcessOutput(0, "9z8y\n"), new ProcessOutput(0, self::REACHED), self::brought(false), self::pending(), new ProcessOutput(0, "1a2b\n"), new ProcessOutput(0, self::REACHED)]);
        $terminal = new MemoryTerminal;
        $this->assertSame(0, $this->update($again, self::host([], '1000:1000', 'another as makerhome'), $terminal, true)->run());

        $lines = $again->commandLines();
        $this->assertSame([], array_values(array_filter($lines, static fn (string $line): bool => str_contains($line, 'mh:backup:run') || str_contains($line, ' stop '))), 'No backup and no stop.');
        $this->assertStringContainsString('closed as abandoned, and this run is an update of its own', $terminal->output());
        $this->assertSame(
            self::NO_BACKUP."; abandoned\n"
            .'2030-06-01 12:30:00 UTC left '.self::REACHED.' for '.self::REACHED.', with no backup, by '.self::OTHER."\n",
            file_get_contents($this->checkout.'/'.UpdateCommand::HISTORY_FILE),
        );
    }

    public function test_where_the_server_runs_on_the_host_an_unfinished_line_is_closed_as_abandoned_and_never_resumed(): void
    {
        // fetch, pull, install, the routes and views, then the catalogue fails.
        $failed = new RecordingProcessRunner([0, 0, 0, 0, 0, 0, 1], [new ProcessOutput(0, 'production'), ...self::onBranch(), new ProcessOutput(0, self::LEFT), self::brought(true), self::pending(), new ProcessOutput(0, self::REACHED)]);
        $this->assertSame(1, $this->update($failed, self::host(['pdo_pgsql']))->run());
        $this->assertSame(self::NO_BACKUP."; unfinished\n", file_get_contents($this->checkout.'/'.UpdateCommand::HISTORY_FILE), 'Written before the pull, and unfinished.');

        // The pull is done, and its migration is pending.
        $again = new RecordingProcessRunner([], [new ProcessOutput(0, 'production'), ...self::onBranch(), new ProcessOutput(0, self::REACHED), self::brought(false), self::pending(1), new ProcessOutput(0, self::REACHED)]);
        $this->assertSame(0, $this->update($again, self::host(['pdo_pgsql']))->run());

        $this->assertSame([
            'php -r echo (string) getenv("MH_ENVIRONMENT");',
            'git symbolic-ref -q HEAD',
            'git rev-parse --abbrev-ref --symbolic-full-name @{u}',
            'git fetch',
            'git rev-parse HEAD',
            self::BROUGHT,
            'php -d memory_limit=1G artisan mh:db:status',
            'git pull --ff-only',
            'git rev-parse HEAD',
            'composer install --no-dev --no-interaction',
            self::ASK_ROUTES,
            'php -d memory_limit=1G artisan route:cache',
            'mv -f '.self::LARAVEL_ROUTES.'.building '.self::LARAVEL_ROUTES,
            'php -d memory_limit=1G artisan view:cache',
            'php -d memory_limit=1G artisan mh:catalogues:cache',
            'php -d memory_limit=1G artisan mh:db:status',
            'php -d memory_limit=1G artisan mh:update:running',
            'php -d memory_limit=1G artisan mh:db:upgrade',
            'php -d memory_limit=1G artisan mh:plugins:waiting',
            'php -d memory_limit=1G artisan mh:stubs:waiting --once-whole',
            'php -d memory_limit=1G artisan queue:restart',
            ...self::CHANGELOG,
        ], $again->commandLines(), 'Nothing here says whether the update before is still under way, so this one is an update of its own.');
        $this->assertStringStartsWith(self::NO_BACKUP."; abandoned\n", (string) file_get_contents($this->checkout.'/'.UpdateCommand::HISTORY_FILE));
    }

    public function test_a_running_connector_is_stopped_before_the_door_and_started_again_last(): void
    {
        $processes = new RecordingProcessRunner([], [...self::onBranch(), new ProcessOutput(0, self::LEFT), self::brought(true), self::pending(), new ProcessOutput(0, "7t7t\n"), new ProcessOutput(0, "1a2b\n"), new ProcessOutput(0, self::REACHED)]);

        $this->assertSame(0, $this->update($processes, self::host([], '1000:1000'), null, true)->run());
        $lines = $processes->commandLines();
        $this->assertSame(self::COMPOSE.' --profile tunnel stop mh-tunnel', $lines[8]);
        $this->assertSame(self::STOP_DOOR, $lines[9]);
        $this->assertSame([self::COMPOSE.' up -d --build --scale mh-worker=1', self::COMPOSE.' --profile tunnel up -d mh-tunnel'], array_slice($lines, -2));
    }

    public function test_a_connector_the_update_stopped_is_started_again_when_it_fails_before_the_pull_and_by_the_run_that_finishes_it(): void
    {
        $failedBackup = new RecordingProcessRunner([0, 0, 0, 1], [...self::onBranch(), new ProcessOutput(0, self::LEFT), self::brought(true), self::pending(), new ProcessOutput(0, "7t7t\n"), new ProcessOutput(0, '')]);
        $this->assertSame(1, $this->update($failedBackup, self::host([], '1000:1000'), null, true)->run(['--backup']));
        $this->assertSame(
            [self::COMPOSE.' start mh-web', self::COMPOSE.' --profile tunnel up -d mh-tunnel'],
            array_slice($failedBackup->commandLines(), -2),
        );

        // fetch, tunnel stop, stop, backup, pull, up, install, trim, both discoveries, the routes, views and catalogue, then the migrations fail.
        $failed = new RecordingProcessRunner([0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 1], [...self::onBranch(), new ProcessOutput(0, self::LEFT), self::brought(true), self::pending(), new ProcessOutput(0, "7t7t\n"), new ProcessOutput(0, ''), new ProcessOutput(0, self::REACHED)]);
        $terminal = new MemoryTerminal;
        $this->assertSame(1, $this->update($failed, self::host([], '1000:1000'), $terminal, true)->run(['--backup']));
        $this->assertStringContainsString('connector', $terminal->errors());
        $this->assertSame(self::BACKED_UP.", with the connector stopped; unfinished\n", (string) file_get_contents($this->checkout.'/'.UpdateCommand::HISTORY_FILE));

        $again = new RecordingProcessRunner([], [...self::onBranch(), new ProcessOutput(0, ''), new ProcessOutput(0, ''), new ProcessOutput(0, self::REACHED)]);
        $this->assertSame(0, $this->update($again, self::host([], '1000:1000'), null, true)->run());
        $lines = $again->commandLines();
        $this->assertSame(self::COMPOSE.' --profile tunnel up -d mh-tunnel', end($lines), 'The run that finishes the update starts the connector the first one stopped.');
    }

    public function test_a_checkout_on_no_branch_or_with_no_upstream_is_refused_before_anything_stops(): void
    {
        $detached = new RecordingProcessRunner([], [new ProcessOutput(1, '')]);
        $terminal = new MemoryTerminal;
        $this->assertSame(1, $this->update($detached, self::host([], '1000:1000'), $terminal, true)->run());
        $this->assertSame(['git symbolic-ref -q HEAD'], $detached->commandLines(), 'Nothing stopped, no backup.');
        $this->assertStringContainsString('git checkout -B <the branch the host follows>', $terminal->errors());

        $noUpstream = new RecordingProcessRunner([], [new ProcessOutput(0, 'refs/heads/main'), new ProcessOutput(128, '')]);
        $upstreamTerminal = new MemoryTerminal;
        $this->assertSame(1, $this->update($noUpstream, self::host([], '1000:1000'), $upstreamTerminal, true)->run());
        $this->assertCount(2, $noUpstream->commandLines());
        $this->assertStringContainsString('git branch --set-upstream-to=', $upstreamTerminal->errors());
        $this->assertFileDoesNotExist($this->checkout.'/'.UpdateCommand::HISTORY_FILE);
    }

    public function test_a_second_update_while_one_runs_is_refused_and_stops_or_starts_nothing(): void
    {
        $held = fopen($this->checkout.'/'.UpdateCommand::LOCK_FILE, 'c');
        $this->assertNotFalse($held);
        $this->assertTrue(flock($held, LOCK_EX | LOCK_NB));
        $processes = new RecordingProcessRunner;
        $terminal = new MemoryTerminal;

        try {
            $this->assertSame(1, $this->update($processes, self::host([], '1000:1000'), $terminal, true)->run());
        } finally {
            flock($held, LOCK_UN);
            fclose($held);
        }
        $this->assertSame([], $processes->commandLines(), 'Nothing was run.');
        $this->assertStringContainsString('update is running', $terminal->errors());
        $this->assertFileDoesNotExist($this->checkout.'/'.UpdateCommand::HISTORY_FILE);
    }

    public function test_a_plugin_waiting_for_an_admin_is_shown_and_does_not_fail_the_update(): void
    {
        // The fetch, the pull, the install, the routes, views and catalogue and the migrations work; the list of waiting plugins fails.
        $processes = new RecordingProcessRunner([0, 0, 0, 0, 0, 0, 0, 0, 1], [new ProcessOutput(0, 'production'), ...self::onBranch(), new ProcessOutput(0, self::LEFT), self::brought(true), self::pending(), new ProcessOutput(0, self::REACHED)]);
        $terminal = new MemoryTerminal;

        $this->assertSame(0, $this->update($processes, self::host(['pdo_pgsql']), $terminal)->run());
        $this->assertSame('php -d memory_limit=1G artisan mh:plugins:waiting', $processes->commandLines()[18]);
        $this->assertStringContainsString('waiting for an admin', $terminal->errors());
        $this->assertStringContainsString('Update complete', $terminal->output());
    }

    public function test_a_seam_still_at_its_default_once_the_phase_is_whole_is_shown_and_does_not_fail_the_update(): void
    {
        // The fetch, the pull, the install, the routes, views and catalogue, the migrations and the waiting plugins work; the list of waiting stubs fails.
        $processes = new RecordingProcessRunner([0, 0, 0, 0, 0, 0, 0, 0, 0, 1], [new ProcessOutput(0, 'production'), ...self::onBranch(), new ProcessOutput(0, self::LEFT), self::brought(true), self::pending(), new ProcessOutput(0, self::REACHED)]);
        $terminal = new MemoryTerminal;

        $this->assertSame(0, $this->update($processes, self::host(['pdo_pgsql']), $terminal)->run());
        $this->assertSame('php -d memory_limit=1G artisan mh:stubs:waiting --once-whole', $processes->commandLines()[19]);
        $this->assertStringContainsString('A stub or a registration is still missing', $terminal->errors());
        $this->assertStringContainsString('Update complete', $terminal->output());
    }

    public function test_a_pull_that_fails_on_a_first_run_takes_its_line_out_again(): void
    {
        file_put_contents($this->checkout.'/'.UpdateCommand::HISTORY_FILE, '2030-05-01 10:00:00 UTC left '.self::REACHED.' for '.self::LEFT.', after a backup made, by '.self::OTHER."\n");
        $processes = new RecordingProcessRunner([0, 1], [new ProcessOutput(0, 'production'), ...self::onBranch(), new ProcessOutput(0, self::LEFT), self::brought(true), self::pending()]);
        $terminal = new MemoryTerminal;

        $this->assertSame(1, $this->update($processes, self::host(['pdo_pgsql']), $terminal)->run());
        $this->assertStringContainsString('git pull failed', $terminal->errors());
        $this->assertSame(
            '2030-05-01 10:00:00 UTC left '.self::REACHED.' for '.self::LEFT.', after a backup made, by '.self::OTHER."\n",
            file_get_contents($this->checkout.'/'.UpdateCommand::HISTORY_FILE),
            'The next update is one of its own.',
        );
    }

    public function test_where_the_server_runs_on_the_host_production_installs_here_without_the_development_packages(): void
    {
        $processes = $this->productionRun();

        $this->assertSame(0, $this->update($processes, self::host(['pdo_pgsql']))->run());
        $this->assertSame([
            'php -r echo (string) getenv("MH_ENVIRONMENT");',
            'git symbolic-ref -q HEAD',
            'git rev-parse --abbrev-ref --symbolic-full-name @{u}',
            'git fetch',
            'git rev-parse HEAD',
            self::BROUGHT,
            'php -d memory_limit=1G artisan mh:db:status',
            'git pull --ff-only',
            'git rev-parse HEAD',
            'composer install --no-dev --no-interaction',
            self::ASK_ROUTES,
            'php -d memory_limit=1G artisan route:cache',
            'mv -f '.self::LARAVEL_ROUTES.'.building '.self::LARAVEL_ROUTES,
            'php -d memory_limit=1G artisan view:cache',
            'php -d memory_limit=1G artisan mh:catalogues:cache',
            'php -d memory_limit=1G artisan mh:db:status',
            'php -d memory_limit=1G artisan mh:update:running',
            'php -d memory_limit=1G artisan mh:db:upgrade',
            'php -d memory_limit=1G artisan mh:plugins:waiting',
            'php -d memory_limit=1G artisan mh:stubs:waiting --once-whole',
            'php -d memory_limit=1G artisan queue:restart',
            ...self::CHANGELOG,
        ], $processes->commandLines());
        $this->assertSame(['APP_ROUTES_CACHE' => self::LARAVEL_ROUTES.'.building'], $processes->runs()[11]['environment'], 'Where nothing names the route cache, the routes are built beside Laravel\'s own.');
    }

    public function test_the_update_builds_each_go_program_the_pull_changed_into_its_bin_and_restarts_the_camera_barcode_readers_user_service(): void
    {
        $this->goPrograms(withBin: true);
        $unit = $this->checkout.'/makerhome-rtsp-barcode-reader.service';
        touch($unit);
        $processes = $this->goRun("referenceRTSPBarcodeReader/internal/loop/loop.go\n", 0);
        $terminal = new MemoryTerminal;

        $this->assertSame(0, $this->update($processes, self::host(['pdo_pgsql']), $terminal, false, null, $unit)->run());
        $lines = $processes->commandLines();
        $install = array_search('composer install --no-dev --no-interaction', $lines, true);
        $this->assertSame([
            'git diff --name-only '.self::LEFT.' '.self::REACHED.' -- referenceReader referenceWallDisplay referenceRTSPBarcodeReader',
            'go version',
            'go build -ldflags -X main.version='.substr(self::REACHED, 0, 12).' -o bin/.building/ ./cmd/...',
            'systemctl --user restart makerhome-rtsp-barcode-reader',
        ], array_slice($lines, (int) $install + 1, 4), 'After the packages, before the routes: only the program whose folder changed is built.');
        $build = $processes->runs()[(int) $install + 3];
        $this->assertSame($this->checkout.'/referenceRTSPBarcodeReader', $build['workingDirectory']);
        $this->assertSame(['GOOS' => 'linux', 'GOARCH' => 'amd64', 'CGO_ENABLED' => '0'], $build['environment']);
        $this->assertSame(['XDG_RUNTIME_DIR' => '/run/user/1000'], $processes->runs()[(int) $install + 4]['environment'], 'A shell opened by sudo has no runtime folder, which systemctl --user needs.');
        $this->assertSame('built', file_get_contents($this->checkout.'/referenceRTSPBarcodeReader/bin/rtspBarcodeReader'), 'The program is moved into bin/.');
        $this->assertDirectoryDoesNotExist($this->checkout.'/referenceRTSPBarcodeReader/bin/.building');
    }

    public function test_a_go_program_whose_bin_holds_only_a_leftover_build_is_built_for_its_board_and_left_there(): void
    {
        $this->goPrograms(withBin: true);
        unlink($this->checkout.'/referenceWallDisplay/bin/program');
        mkdir($this->checkout.'/referenceWallDisplay/bin/.building');
        $processes = $this->goRun('', 0);
        $terminal = new MemoryTerminal;

        $this->assertSame(0, $this->update($processes, self::host(['pdo_pgsql']), $terminal, false, null, $this->checkout.'/none.service')->run());
        $builds = array_values(array_filter($processes->runs(), static fn (array $run): bool => $run['command'][0] === 'go' && $run['command'][1] === 'build'));
        $this->assertCount(1, $builds);
        $this->assertSame($this->checkout.'/referenceWallDisplay', $builds[0]['workingDirectory']);
        $this->assertSame('arm64', $builds[0]['environment']['GOARCH']);
        $this->assertNotContains('systemctl --user restart makerhome-rtsp-barcode-reader', $processes->commandLines());
        $this->assertStringContainsString('uploaded on the Hardware page', $terminal->output());
    }

    public function test_nothing_is_built_where_no_go_program_changed_and_the_camera_reader_not_installed_is_said(): void
    {
        $this->goPrograms(withBin: true);
        $quiet = $this->goRun('', 0);
        $terminal = new MemoryTerminal;

        $this->assertSame(0, $this->update($quiet, self::host(['pdo_pgsql']), $terminal, false, null, $this->checkout.'/none.service')->run());
        $this->assertSame(['go version'], array_values(array_filter($quiet->commandLines(), static fn (string $line): bool => str_starts_with($line, 'go '))), 'Go is asked for before anything stops, and nothing is built.');
        $this->assertStringContainsString('No Go program changed; none was built.', $terminal->output());

        $changed = $this->goRun("referenceRTSPBarcodeReader/go.mod\n", 0);
        $said = new MemoryTerminal;
        $this->assertSame(0, $this->update($changed, self::host(['pdo_pgsql']), $said, false, null, $this->checkout.'/none.service')->run());
        $this->assertNotContains('systemctl --user restart makerhome-rtsp-barcode-reader', $changed->commandLines());
        $this->assertStringContainsString('service is not installed for this account', $said->output());
    }

    public function test_a_host_with_no_go_is_refused_before_anything_stops_and_a_go_gone_later_fails_before_the_migrations(): void
    {
        $this->goPrograms(withBin: true);
        $processes = $this->goRun('', 127);
        $terminal = new MemoryTerminal;

        $this->assertSame(1, $this->update($processes, self::host(['pdo_pgsql']), $terminal)->run());
        $this->assertSame('go version', array_slice($processes->commandLines(), -1)[0], 'Nothing after: no fetch, no stop, no pull.');
        $this->assertStringContainsString('Nothing was stopped or changed. Install it with sudo apt-get install -y golang-go', $terminal->errors());
        $this->assertFileDoesNotExist($this->checkout.'/'.UpdateCommand::HISTORY_FILE);

        $gone = $this->goRun("referenceReader/cmd/reader/main.go\n", 0, 127);
        $failed = new MemoryTerminal;
        $this->assertSame(1, $this->update($gone, self::host(['pdo_pgsql']), $failed)->run());
        $lines = $gone->commandLines();
        $this->assertSame('go version', end($lines), 'Nothing after: no build, no migration.');
        $this->assertStringContainsString('The version left is '.self::LEFT, $failed->errors());
        $this->assertStringContainsString('unfinished', (string) file_get_contents($this->checkout.'/'.UpdateCommand::HISTORY_FILE), 'mh update run again resumes it.');
    }

    public function test_an_argument_it_does_not_take_does_nothing(): void
    {
        $processes = new RecordingProcessRunner;
        $terminal = new MemoryTerminal;

        $this->assertSame(1, $this->update($processes, new FixedHostDetails(['pdo_pgsql']), $terminal)->run(['--force']));
        $this->assertSame(1, $this->update($processes, new FixedHostDetails(['pdo_pgsql']), $terminal)->run(['--for=0PersonI']));
        $this->assertSame(1, $this->update($processes, new FixedHostDetails(['pdo_pgsql']), $terminal)->run(['--backup', '--backup']));
        $this->assertSame([], $processes->commandLines());
        $this->assertStringContainsString('nothing was done', $terminal->errors());
    }

    public function test_a_failure_after_the_pull_names_the_version_left(): void
    {
        $processes = new RecordingProcessRunner([0, 0, 0, 0, 0, 0, 0, 1], [new ProcessOutput(0, 'production'), ...self::onBranch(), new ProcessOutput(0, self::LEFT), self::brought(true), self::pending(), new ProcessOutput(0, self::REACHED)]);
        $terminal = new MemoryTerminal;

        $this->assertSame(1, $this->update($processes, self::host(['pdo_pgsql']), $terminal)->run());
        $this->assertSame('php -d memory_limit=1G artisan mh:db:upgrade', $processes->commandLines()[17]);
        $this->assertCount(18, $processes->commandLines(), 'Nothing after the failed migrations.');
        $this->assertStringContainsString('The migrations failed', $terminal->errors());
        $this->assertStringContainsString('The version left is '.self::LEFT, $terminal->errors());
        $this->assertStringContainsString('left '.self::LEFT, (string) file_get_contents($this->checkout.'/'.UpdateCommand::HISTORY_FILE), 'The record was written before anything could fail.');
    }

    public function test_a_checkout_whose_commit_git_cannot_name_does_nothing(): void
    {
        $processes = new RecordingProcessRunner([], [new ProcessOutput(0, 'production'), ...self::onBranch(), new ProcessOutput(128, '')]);
        $terminal = new MemoryTerminal;

        $this->assertSame(1, $this->update($processes, self::host(['pdo_pgsql']), $terminal)->run());
        $this->assertSame('git rev-parse HEAD', $processes->commandLines()[4]);
        $this->assertCount(5, $processes->commandLines());
        $this->assertStringContainsString('nothing was done', $terminal->errors());
    }

    public function test_where_the_servers_php_names_no_environment_the_update_is_production_whatever_the_fronts_shell_says(): void
    {
        $processes = new RecordingProcessRunner([], [new ProcessOutput(0, '')]);
        $host = new FixedHostDetails(['pdo_pgsql'], null, false, ['MH_ENVIRONMENT' => 'local']);
        $terminal = new MemoryTerminal;

        $this->assertSame(1, $this->update($processes, $host, $terminal)->run());
        $this->assertSame('git symbolic-ref -q HEAD', $processes->commandLines()[1], 'Checked as production is.');
    }

    public function test_an_update_that_cannot_ask_the_environment_does_nothing(): void
    {
        $processes = new RecordingProcessRunner([], [new ProcessOutput(1, '')]);
        $terminal = new MemoryTerminal;

        $this->assertSame(1, $this->update($processes, new FixedHostDetails(['pdo_pgsql']), $terminal)->run());
        $this->assertSame(['php -r echo (string) getenv("MH_ENVIRONMENT");'], $processes->commandLines());
        $this->assertStringContainsString('nothing was done', $terminal->errors());
    }

    public function test_a_failed_step_stops_the_update(): void
    {
        $processes = new RecordingProcessRunner([0, 1], [new ProcessOutput(0, 'local')]);
        $terminal = new MemoryTerminal;

        $this->assertSame(1, $this->update($processes, new FixedHostDetails(['pdo_pgsql']), $terminal)->run());
        $this->assertCount(3, $processes->runs(), 'The environment asked, the pull, the failed install, and nothing after.');
        $this->assertStringContainsString('the migrations were not run', $terminal->errors());
    }

    /**
     * A checkout in the run's temp directory with the server's composer.json, the production folder and
     * a production host's environment file that says production.
     */
    #[\Override]
    protected function setUp(): void
    {
        $this->checkout = sys_get_temp_dir().'/checkout'.bin2hex(random_bytes(4));
        mkdir($this->checkout.'/server', 0700, true);
        mkdir($this->checkout.'/referenceFrontend', 0700, true);
        mkdir($this->checkout.'/production', 0700, true);
        touch($this->checkout.'/server/composer.json');
        file_put_contents($this->checkout.'/makerhome.env', "MH_ENVIRONMENT=production\n");
    }

    /**
     * What git answers for a checkout on a branch with an upstream: the branch, then its upstream.
     *
     * @return list<ProcessOutput>
     */
    private static function onBranch(): array
    {
        return [new ProcessOutput(0, "refs/heads/main\n"), new ProcessOutput(0, "origin/main\n")];
    }

    /**
     * A first update on a production host that brings a migration, pulls and then fails at the
     * migrations, leaving the door stopped and its line unfinished, with no backup.
     *
     * @param  ?MemoryTerminal  $terminal  Where it writes.
     */
    private function failAfterThePullOnAProductionHost(?MemoryTerminal $terminal = null): void
    {
        // fetch, stop, pull, up, the server's install, the trim, both discoveries, the server's routes, views and catalogue, then the migrations fail.
        $failed = new RecordingProcessRunner([0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 1], [...self::onBranch(), new ProcessOutput(0, self::LEFT), self::brought(true), self::pending(), new ProcessOutput(0, ''), new ProcessOutput(0, "1a2b\n"), new ProcessOutput(0, self::REACHED)]);
        $this->assertSame(1, $this->update($failed, self::host([], '1000:1000'), $terminal, true)->run());
        $lines = $failed->commandLines();
        $this->assertSame(self::SERVER.' php -d memory_limit=1G artisan mh:db:upgrade', end($lines), 'Nothing after the failed migrations: no service is started.');
        $this->assertSame(self::NO_BACKUP."; unfinished\n", file_get_contents($this->checkout.'/'.UpdateCommand::HISTORY_FILE), 'Written before the pull, and unfinished.');
    }

    /**
     * What git answers when asked which migrations the pull brings: one, or none.
     *
     * @param  bool  $migration  Whether it brings one.
     */
    private static function brought(bool $migration): ProcessOutput
    {
        return new ProcessOutput(0, $migration ? self::MIGRATION."\n" : '');
    }

    /**
     * What `mh db status` answers, with the number of migrations pending.
     *
     * @param  int  $count  How many are pending.
     */
    private static function pending(int $count = 0): ProcessOutput
    {
        return new ProcessOutput(0, "312 migrations applied, {$count} pending.\n+-----------+\n");
    }

    /**
     * A pretend run of a production update in which every step works: the environment where the server
     * runs on the host, the branch and its upstream, the commit before, what the pull brings and what is
     * pending, on a production host for an update that migrates no connector running, on a production
     * host the one worker container, the commit after, and for an update that does not migrate no
     * migration brought after all.
     *
     * @param  bool  $productionHost  Whether the run is on a host that runs production's containers.
     * @param  bool  $migrates  Whether the pull brings a migration.
     * @param  list<ProcessOutput>  $after  What the captures after those answer, in order.
     */
    private function productionRun(bool $productionHost = false, bool $migrates = true, array $after = []): RecordingProcessRunner
    {
        return new RecordingProcessRunner([], [
            ...($productionHost ? [] : [new ProcessOutput(0, 'production')]),
            ...self::onBranch(),
            new ProcessOutput(0, self::LEFT."\n"),
            self::brought($migrates),
            self::pending(),
            ...($productionHost && $migrates ? [new ProcessOutput(0, '')] : []),
            ...($productionHost ? [new ProcessOutput(0, "1a2b\n")] : []),
            new ProcessOutput(0, self::REACHED."\n"),
            ...($migrates ? [] : [self::brought(false)]),
            ...$after,
        ]);
    }

    /**
     * A light update on a production host that works, from a record with no line, whose server keeps its
     * routes where compose.yml names.
     *
     * @param  list<ProcessOutput>  $after  What the captures after the server's answer of where it keeps its routes answer, in order.
     */
    private function lightRun(array $after): RecordingProcessRunner
    {
        if (is_file($this->checkout.'/'.UpdateCommand::HISTORY_FILE)) {
            unlink($this->checkout.'/'.UpdateCommand::HISTORY_FILE);
        }
        $processes = $this->productionRun(true, false, [new ProcessOutput(0, self::ROUTES."\n"), ...$after]);
        $this->assertSame(0, $this->update($processes, self::host([], '1000:1000'), null, true)->run());

        return $processes;
    }

    /**
     * The three Go programs in the pretend checkout, each with its go.mod, and with a program in its bin/ where asked.
     *
     * @param  bool  $withBin  Whether each has its bin/ already.
     */
    private function goPrograms(bool $withBin): void
    {
        foreach (['referenceReader', 'referenceWallDisplay', 'referenceRTSPBarcodeReader'] as $folder) {
            mkdir($this->checkout.'/'.$folder.($withBin ? '/bin' : ''), 0700, true);
            touch($this->checkout.'/'.$folder.'/go.mod');
            if ($withBin) {
                touch($this->checkout.'/'.$folder.'/bin/program');
            }
        }
    }

    /**
     * A pretend run of a production update that brings a migration, where the server runs on the host, in
     * which git diff names the files given and `go version` answers the exit code given. A pretend `go build` writes the camera
     * barcode reader's program into the folder it is told to, as the real one does.
     *
     * @param  string  $changed  What git diff lists between the two versions.
     * @param  int  $go  The exit code of `go version` before anything stops: 127 where Go is not installed.
     * @param  ?int  $goAtTheBuild  Its exit code at the build; the same when null.
     */
    private function goRun(string $changed, int $go, ?int $goAtTheBuild = null): GoBuildingProcessRunner
    {
        return new GoBuildingProcessRunner(new RecordingProcessRunner([], [new ProcessOutput(0, 'production'), ...self::onBranch(), new ProcessOutput($go, ''), new ProcessOutput(0, self::LEFT."\n"), self::brought(true), self::pending(), new ProcessOutput(0, self::REACHED."\n"), new ProcessOutput(0, $changed), new ProcessOutput($goAtTheBuild ?? $go, '')]));
    }

    /**
     * The server's routes as a production host builds them: where it keeps them is asked, they are built
     * beside that file, and renamed over it.
     *
     * @param  string  $routes  Where the server answers that it keeps them.
     * @return list<string>
     */
    private static function serverRoutes(string $routes): array
    {
        return [
            self::SERVER_PROGRAM.' '.self::ASK_ROUTES,
            str_replace(' -w ', " -e APP_ROUTES_CACHE={$routes}.building -w ", self::SERVER).' php -d memory_limit=1G artisan route:cache',
            self::SERVER_PROGRAM." mv -f {$routes}.building {$routes}",
        ];
    }

    /**
     * The frontend's routes as a production host builds them, as the server's are.
     *
     * @param  string  $routes  Where the frontend answers that it keeps them.
     * @return list<string>
     */
    private static function frontendRoutes(string $routes): array
    {
        return [
            self::FRONTEND.' '.self::ASK_ROUTES,
            str_replace(' -w ', " -e APP_ROUTES_CACHE={$routes}.building -w ", self::FRONTEND).' php artisan route:cache',
            self::FRONTEND." mv -f {$routes}.building {$routes}",
        ];
    }

    /**
     * A pretend host whose account at the terminal is named, as a system admin's is once mh switched to
     * the service account, on the host `app1`.
     *
     * @param  list<string>  $extensions  The extensions its PHP has.
     * @param  ?string  $account  The account as `<uid>:<gid>`.
     * @param  string  $accountName  The account's name, as the record names it.
     */
    private static function host(array $extensions, ?string $account = '1000:1000', string $accountName = 'admin as makerhome'): FixedHostDetails
    {
        return new FixedHostDetails($extensions, $account, false, [], 'app1', $accountName);
    }

    /**
     * The update over a pretend host, at a fixed moment.
     *
     * @param  ProcessRunner  $processes  The pretend runner.
     * @param  FixedHostDetails  $host  The pretend host.
     * @param  ?MemoryTerminal  $terminal  Where it writes.
     * @param  bool  $productionHost  Whether the pretend host runs production's containers.
     * @param  ?string  $environmentFile  The pretend host's environment file; the checkout's, which says production, when null.
     * @param  ?string  $cameraReaderUnit  The camera barcode reader's pretend user unit; one never there when null.
     */
    private function update(ProcessRunner $processes, FixedHostDetails $host, ?MemoryTerminal $terminal = null, bool $productionHost = false, ?string $environmentFile = null, ?string $cameraReaderUnit = null): UpdateCommand
    {
        $workplace = new Workplace($host, $processes, $this->checkout, $productionHost, $environmentFile ?? $this->checkout.'/makerhome.env');

        return new UpdateCommand($workplace, $processes, ($terminal ?? new MemoryTerminal)->terminal, new MockClock('2030-06-01 12:30:00', 'UTC'), $cameraReaderUnit ?? $this->checkout.'/none.service', '/run/user/1000');
    }
}
