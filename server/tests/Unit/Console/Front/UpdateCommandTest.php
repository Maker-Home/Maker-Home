<?php

declare(strict_types=1);

namespace Tests\Unit\Console\Front;

use App\Console\Front\ProcessOutput;
use App\Console\Front\UpdateCommand;
use App\Console\Front\Workplace;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Tests\Support\FixedHostFacts;
use Tests\Support\MemoryTerminal;
use Tests\Support\RecordingProcessRunner;

final class UpdateCommandTest extends TestCase
{
    /** The commit a pretend checkout is on before the update. */
    private const string LEFT = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    /** The commit the pretend pull reaches. */
    private const string REACHED = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

    /** The production compose files, as a production host names them. */
    private const string COMPOSE = 'docker compose -f compose.yml -f production/compose.yml';

    private string $checkout;

    public function test_on_a_developers_machine_the_update_installs_in_the_container_migrates_and_restarts_both_workers(): void
    {
        $processes = new RecordingProcessRunner([], [new ProcessOutput(0, 'local')]);

        $this->assertSame(0, $this->update($processes, new FixedHostFacts([], null))->run());
        $this->assertSame([
            'docker compose exec -T -e HOME=/tmp -e MH_IN_CONTAINER=1 -w /srv/makerhome/server mh-server php -r echo (string) getenv("MH_ENVIRONMENT");',
            'git pull --ff-only',
            'docker compose exec -T -e HOME=/tmp -e MH_IN_CONTAINER=1 -w /srv/makerhome/server mh-server composer install --no-interaction',
            'docker compose exec -T -e HOME=/tmp -e MH_IN_CONTAINER=1 -w /srv/makerhome/server mh-server php artisan mh:db:upgrade',
            'docker compose restart mh-worker mh-webhook-worker',
        ], $processes->commandLines());
        $this->assertFileDoesNotExist($this->checkout.'/'.UpdateCommand::HISTORY_FILE, 'Development keeps no record.');
    }

    public function test_on_a_production_host_the_update_stops_what_writes_backs_up_builds_installs_in_the_tool_and_brings_everything_up(): void
    {
        touch($this->checkout.'/referenceFrontend/composer.json');
        $processes = $this->productionRun(true);
        $terminal = new MemoryTerminal;

        $this->assertSame(0, $this->update($processes, new FixedHostFacts([], '1000:1000'), $terminal, true)->run(['--for=personId']));
        $server = self::COMPOSE.' exec -T --user 1000:1000 -e HOME=/tmp -e MH_IN_CONTAINER=1';
        $this->assertSame([
            $server.' -w /srv/makerhome/server mh-server php -r echo (string) getenv("MH_ENVIRONMENT");',
            'git rev-parse HEAD',
            self::COMPOSE.' --profile tunnel ps --status running --quiet mh-tunnel',
            self::COMPOSE.' ps --all --quiet mh-worker',
            self::COMPOSE.' stop mh-web mh-scheduler mh-worker mh-webhook-worker',
            $server.' -w /srv/makerhome/server mh-server php artisan mh:backup:run --for=personId',
            'git pull --ff-only',
            'git rev-parse HEAD',
            self::COMPOSE.' up -d --build mh-server mh-frontend',
            self::COMPOSE.' run --rm -T -w /srv/makerhome/server mh-composer composer install --no-dev --no-interaction --no-scripts',
            self::COMPOSE.' run --rm -T -w /srv/makerhome/server mh-composer composer run-script pre-autoload-dump',
            self::COMPOSE.' run --rm -T -w /srv/makerhome/referenceFrontend mh-composer composer install --no-dev --no-interaction --no-scripts',
            $server.' -w /srv/makerhome/server mh-server php artisan package:discover',
            self::COMPOSE.' exec -T --user 1000:1000 -e HOME=/tmp -w /srv/makerhome/referenceFrontend mh-frontend php artisan package:discover',
            $server.' -w /srv/makerhome/server mh-server php artisan mh:db:upgrade',
            $server.' -w /srv/makerhome/server mh-server php artisan mh:providers:waiting',
            self::COMPOSE.' up -d --build',
        ], $processes->commandLines());
        $this->assertStringContainsString('The version left is '.self::LEFT, $terminal->output());
        $this->assertStringNotContainsString('mh-tunnel', implode("\n", array_slice($processes->commandLines(), 3)), 'A connector that was not running is left so.');
    }

    public function test_on_a_production_host_the_update_brings_back_as_many_workers_as_there_were(): void
    {
        $processes = new RecordingProcessRunner([], [
            new ProcessOutput(0, 'production'),
            new ProcessOutput(0, self::LEFT."\n"),
            new ProcessOutput(0, ''),
            new ProcessOutput(0, "1a2b\n3c4d\n5e6f\n"),
            new ProcessOutput(0, self::REACHED."\n"),
        ]);

        $this->assertSame(0, $this->update($processes, new FixedHostFacts([], '1000:1000'), null, true)->run(['--for=personId']));
        $lines = $processes->commandLines();
        $this->assertSame(self::COMPOSE.' up -d --build --scale mh-worker=3', end($lines));
    }

    public function test_on_a_production_host_a_failure_before_the_pull_starts_the_services_again_and_one_after_it_leaves_them_stopped(): void
    {
        $failedBackup = new RecordingProcessRunner([0, 1], [new ProcessOutput(0, 'production'), new ProcessOutput(0, self::LEFT), new ProcessOutput(0, ''), new ProcessOutput(0, '')]);
        $beforeTerminal = new MemoryTerminal;
        $this->assertSame(1, $this->update($failedBackup, new FixedHostFacts([], '1000:1000'), $beforeTerminal, true)->run(['--for=personId']));
        $beforeLines = $failedBackup->commandLines();
        $this->assertSame(self::COMPOSE.' start mh-web mh-scheduler mh-worker mh-webhook-worker', end($beforeLines));
        $this->assertStringContainsString('The stopped services were started again.', $beforeTerminal->errors());
        $this->assertFileDoesNotExist($this->checkout.'/'.UpdateCommand::HISTORY_FILE);

        // stop, backup, pull, up, the server's install, the trim, both discoveries, then the migrations fail.
        $failedMigrations = new RecordingProcessRunner([0, 0, 0, 0, 0, 0, 0, 0, 1], [new ProcessOutput(0, 'production'), new ProcessOutput(0, self::LEFT), new ProcessOutput(0, ''), new ProcessOutput(0, ''), new ProcessOutput(0, self::REACHED)]);
        $afterTerminal = new MemoryTerminal;
        $this->assertSame(1, $this->update($failedMigrations, new FixedHostFacts([], '1000:1000'), $afterTerminal, true)->run(['--for=personId']));
        $lines = $failedMigrations->commandLines();
        $this->assertStringEndsWith('php artisan mh:db:upgrade', (string) end($lines), 'Nothing after the failed migrations: no service is started.');
        $this->assertStringContainsString('stay stopped', $afterTerminal->errors());
        $this->assertStringContainsString('The version left is '.self::LEFT, $afterTerminal->errors());
    }

    public function test_a_production_update_records_the_version_it_left_and_the_backup_made_before_it(): void
    {
        $this->assertSame(0, $this->update($this->productionRun(), new FixedHostFacts(['pdo_pgsql']))->run(['--for=personId']));
        $this->assertSame(0, $this->update($this->productionRun(), new FixedHostFacts(['pdo_pgsql']))->run(['--for=otherId']));

        $this->assertSame(
            '2030-06-01 12:30:00 UTC left '.self::LEFT.' for '.self::REACHED.", after a backup made for personId\n"
            .'2030-06-01 12:30:00 UTC left '.self::LEFT.' for '.self::REACHED.", after a backup made for otherId\n",
            file_get_contents($this->checkout.'/'.UpdateCommand::HISTORY_FILE),
        );
    }

    public function test_an_update_run_again_while_the_one_before_left_the_services_stopped_resumes_it_with_no_second_backup(): void
    {
        $this->failAfterThePullOnAProductionHost();

        // The checkout is on the pulled commit now; the door, the scheduler and the workers are found stopped.
        $again = new RecordingProcessRunner([], [new ProcessOutput(0, 'production'), new ProcessOutput(0, ''), new ProcessOutput(0, "1a2b\n"), new ProcessOutput(0, self::REACHED)]);
        $terminal = new MemoryTerminal;
        $this->assertSame(0, $this->update($again, new FixedHostFacts([], '1000:1000'), $terminal, true)->run(['--for=personId']));

        $lines = $again->commandLines();
        $this->assertSame(self::COMPOSE.' ps --status running --quiet mh-web mh-scheduler mh-worker mh-webhook-worker', $lines[1]);
        $this->assertSame([], array_values(array_filter($lines, static fn (string $line): bool => str_contains($line, 'mh:backup:run'))), 'No second backup: the first one is the one to go back to.');
        $this->assertSame(self::COMPOSE.' up -d --build', end($lines));
        $this->assertStringContainsString('resuming it', $terminal->output());
        $this->assertStringContainsString('The version left is '.self::LEFT, $terminal->output());
        $this->assertSame(
            '2030-06-01 12:30:00 UTC left '.self::LEFT.' for '.self::REACHED.", after a backup made for personId\n",
            file_get_contents($this->checkout.'/'.UpdateCommand::HISTORY_FILE),
            'No second line.',
        );
    }

    public function test_an_unfinished_line_with_the_services_running_again_is_closed_as_abandoned_and_the_update_takes_its_own_backup(): void
    {
        $this->failAfterThePullOnAProductionHost();

        // Gone back since: the services run on the version left, and the checkout is on it again.
        $again = new RecordingProcessRunner([], [new ProcessOutput(0, 'production'), new ProcessOutput(0, "9z8y\n"), new ProcessOutput(0, self::LEFT), new ProcessOutput(0, ''), new ProcessOutput(0, "1a2b\n"), new ProcessOutput(0, self::REACHED)]);
        $terminal = new MemoryTerminal;
        $this->assertSame(0, $this->update($again, new FixedHostFacts([], '1000:1000'), $terminal, true)->run(['--for=otherId']));

        $this->assertContains(self::COMPOSE.' exec -T --user 1000:1000 -e HOME=/tmp -e MH_IN_CONTAINER=1 -w /srv/makerhome/server mh-server php artisan mh:backup:run --for=otherId', $again->commandLines());
        $this->assertStringContainsString('abandoned', $terminal->output());
        $this->assertSame(
            '2030-06-01 12:30:00 UTC left '.self::LEFT.", after a backup made for personId; abandoned\n"
            .'2030-06-01 12:30:00 UTC left '.self::LEFT.' for '.self::REACHED.", after a backup made for otherId\n",
            file_get_contents($this->checkout.'/'.UpdateCommand::HISTORY_FILE),
        );
    }

    public function test_where_the_server_runs_on_the_host_an_unfinished_line_is_closed_as_abandoned_and_never_resumed(): void
    {
        $failed = new RecordingProcessRunner([0, 0, 0, 1], [new ProcessOutput(0, 'production'), new ProcessOutput(0, self::LEFT), new ProcessOutput(0, self::REACHED)]);
        $this->assertSame(1, $this->update($failed, new FixedHostFacts(['pdo_pgsql']))->run(['--for=personId']));
        $this->assertSame(
            '2030-06-01 12:30:00 UTC left '.self::LEFT.", after a backup made for personId; unfinished\n",
            file_get_contents($this->checkout.'/'.UpdateCommand::HISTORY_FILE),
            'Written before the pull, and unfinished.',
        );

        $again = new RecordingProcessRunner([], [new ProcessOutput(0, 'production'), new ProcessOutput(0, self::REACHED), new ProcessOutput(0, self::REACHED)]);
        $this->assertSame(0, $this->update($again, new FixedHostFacts(['pdo_pgsql']))->run(['--for=personId']));

        $this->assertSame([
            'php -r echo (string) getenv("MH_ENVIRONMENT");',
            'git rev-parse HEAD',
            'php artisan mh:backup:run --for=personId',
            'git pull --ff-only',
            'git rev-parse HEAD',
            'composer install --no-dev --no-interaction',
            'php artisan mh:db:upgrade',
            'php artisan mh:providers:waiting',
            'php artisan queue:restart',
        ], $again->commandLines(), 'Nothing here says whether the update before is still under way, so this one takes a backup of its own.');
        $this->assertStringStartsWith('2030-06-01 12:30:00 UTC left '.self::LEFT.", after a backup made for personId; abandoned\n", (string) file_get_contents($this->checkout.'/'.UpdateCommand::HISTORY_FILE));
    }

    public function test_a_running_connector_is_stopped_before_the_door_and_started_again_last(): void
    {
        $processes = new RecordingProcessRunner([], [new ProcessOutput(0, 'production'), new ProcessOutput(0, self::LEFT), new ProcessOutput(0, "7t7t\n"), new ProcessOutput(0, "1a2b\n"), new ProcessOutput(0, self::REACHED)]);

        $this->assertSame(0, $this->update($processes, new FixedHostFacts([], '1000:1000'), null, true)->run(['--for=personId']));
        $lines = $processes->commandLines();
        $this->assertSame(self::COMPOSE.' --profile tunnel stop mh-tunnel', $lines[4]);
        $this->assertSame(self::COMPOSE.' stop mh-web mh-scheduler mh-worker mh-webhook-worker', $lines[5]);
        $this->assertSame([self::COMPOSE.' up -d --build', self::COMPOSE.' --profile tunnel up -d mh-tunnel'], array_slice($lines, -2));
    }

    public function test_a_connector_the_update_stopped_is_started_again_when_it_fails_before_the_pull_and_by_the_run_that_finishes_it(): void
    {
        $failedBackup = new RecordingProcessRunner([0, 0, 1], [new ProcessOutput(0, 'production'), new ProcessOutput(0, self::LEFT), new ProcessOutput(0, "7t7t\n"), new ProcessOutput(0, '')]);
        $this->assertSame(1, $this->update($failedBackup, new FixedHostFacts([], '1000:1000'), null, true)->run(['--for=personId']));
        $this->assertSame(
            [self::COMPOSE.' start mh-web mh-scheduler mh-worker mh-webhook-worker', self::COMPOSE.' --profile tunnel up -d mh-tunnel'],
            array_slice($failedBackup->commandLines(), -2),
        );

        // tunnel stop, stop, backup, pull, up, install, trim, both discoveries, then the migrations fail.
        $failed = new RecordingProcessRunner([0, 0, 0, 0, 0, 0, 0, 0, 0, 1], [new ProcessOutput(0, 'production'), new ProcessOutput(0, self::LEFT), new ProcessOutput(0, "7t7t\n"), new ProcessOutput(0, ''), new ProcessOutput(0, self::REACHED)]);
        $terminal = new MemoryTerminal;
        $this->assertSame(1, $this->update($failed, new FixedHostFacts([], '1000:1000'), $terminal, true)->run(['--for=personId']));
        $this->assertStringContainsString('connector', $terminal->errors());
        $this->assertStringEndsWith(', with the connector stopped; unfinished'."\n", (string) file_get_contents($this->checkout.'/'.UpdateCommand::HISTORY_FILE));

        $again = new RecordingProcessRunner([], [new ProcessOutput(0, 'production'), new ProcessOutput(0, ''), new ProcessOutput(0, ''), new ProcessOutput(0, self::REACHED)]);
        $this->assertSame(0, $this->update($again, new FixedHostFacts([], '1000:1000'), null, true)->run(['--for=personId']));
        $lines = $again->commandLines();
        $this->assertSame(self::COMPOSE.' --profile tunnel up -d mh-tunnel', end($lines), 'The run that finishes the update starts the connector the first one stopped.');
    }

    public function test_a_second_update_while_one_runs_is_refused_and_stops_or_starts_nothing(): void
    {
        $held = fopen($this->checkout.'/'.UpdateCommand::LOCK_FILE, 'c');
        $this->assertNotFalse($held);
        $this->assertTrue(flock($held, LOCK_EX | LOCK_NB));
        $processes = new RecordingProcessRunner([], [new ProcessOutput(0, 'production')]);
        $terminal = new MemoryTerminal;

        try {
            $this->assertSame(1, $this->update($processes, new FixedHostFacts([], '1000:1000'), $terminal, true)->run(['--for=personId']));
        } finally {
            flock($held, LOCK_UN);
            fclose($held);
        }
        $this->assertCount(1, $processes->commandLines(), 'Only the environment was asked.');
        $this->assertStringContainsString('update is running', $terminal->errors());
        $this->assertFileDoesNotExist($this->checkout.'/'.UpdateCommand::HISTORY_FILE);
    }

    public function test_a_provider_waiting_for_an_admin_is_shown_and_does_not_fail_the_update(): void
    {
        // The backup, the pull, the install and the migrations work; the list of waiting providers fails.
        $processes = new RecordingProcessRunner([0, 0, 0, 0, 1], [new ProcessOutput(0, 'production'), new ProcessOutput(0, self::LEFT), new ProcessOutput(0, self::REACHED)]);
        $terminal = new MemoryTerminal;

        $this->assertSame(0, $this->update($processes, new FixedHostFacts(['pdo_pgsql']), $terminal)->run(['--for=personId']));
        $this->assertSame('php artisan mh:providers:waiting', $processes->commandLines()[7]);
        $this->assertStringContainsString('waiting for an admin', $terminal->errors());
        $this->assertStringContainsString('Update complete', $terminal->output());
    }

    public function test_a_pull_that_fails_on_a_first_run_takes_its_line_out_again(): void
    {
        file_put_contents($this->checkout.'/'.UpdateCommand::HISTORY_FILE, '2030-05-01 10:00:00 UTC left '.self::REACHED.' for '.self::LEFT.", after a backup made for otherId\n");
        $processes = new RecordingProcessRunner([0, 1], [new ProcessOutput(0, 'production'), new ProcessOutput(0, self::LEFT)]);
        $terminal = new MemoryTerminal;

        $this->assertSame(1, $this->update($processes, new FixedHostFacts(['pdo_pgsql']), $terminal)->run(['--for=personId']));
        $this->assertStringContainsString('git pull failed', $terminal->errors());
        $this->assertSame(
            '2030-05-01 10:00:00 UTC left '.self::REACHED.' for '.self::LEFT.", after a backup made for otherId\n",
            file_get_contents($this->checkout.'/'.UpdateCommand::HISTORY_FILE),
            'The next update takes a backup of its own.',
        );
    }

    public function test_where_the_server_runs_on_the_host_production_installs_here_without_the_development_packages(): void
    {
        $processes = $this->productionRun();

        $this->assertSame(0, $this->update($processes, new FixedHostFacts(['pdo_pgsql']))->run(['--for=personId']));
        $this->assertSame([
            'php -r echo (string) getenv("MH_ENVIRONMENT");',
            'git rev-parse HEAD',
            'php artisan mh:backup:run --for=personId',
            'git pull --ff-only',
            'git rev-parse HEAD',
            'composer install --no-dev --no-interaction',
            'php artisan mh:db:upgrade',
            'php artisan mh:providers:waiting',
            'php artisan queue:restart',
        ], $processes->commandLines());
    }

    public function test_in_production_the_update_names_the_person_or_does_nothing(): void
    {
        $processes = new RecordingProcessRunner([], [new ProcessOutput(0, 'production')]);
        $terminal = new MemoryTerminal;

        $this->assertSame(1, $this->update($processes, new FixedHostFacts(['pdo_pgsql']), $terminal)->run());
        $this->assertSame(['php -r echo (string) getenv("MH_ENVIRONMENT");'], $processes->commandLines());
        $this->assertStringContainsString('--for=<person id>', $terminal->errors());
    }

    public function test_an_argument_it_does_not_take_does_nothing(): void
    {
        $processes = new RecordingProcessRunner;
        $terminal = new MemoryTerminal;

        $this->assertSame(1, $this->update($processes, new FixedHostFacts(['pdo_pgsql']), $terminal)->run(['--force']));
        $this->assertSame(1, $this->update($processes, new FixedHostFacts(['pdo_pgsql']), $terminal)->run(['--for=']));
        $this->assertSame([], $processes->commandLines());
        $this->assertStringContainsString('nothing was done', $terminal->errors());
    }

    public function test_a_failed_backup_stops_the_update_before_the_code_changes(): void
    {
        $processes = new RecordingProcessRunner([1], [new ProcessOutput(0, 'production'), new ProcessOutput(0, self::LEFT."\n")]);
        $terminal = new MemoryTerminal;

        $this->assertSame(1, $this->update($processes, new FixedHostFacts(['pdo_pgsql']), $terminal)->run(['--for=personId']));
        $this->assertNotContains('git pull --ff-only', $processes->commandLines());
        $this->assertStringContainsString('nothing was changed', $terminal->errors());
        $this->assertFileDoesNotExist($this->checkout.'/'.UpdateCommand::HISTORY_FILE);
    }

    public function test_a_failure_after_the_pull_names_the_version_left(): void
    {
        $processes = new RecordingProcessRunner([0, 0, 0, 1], [new ProcessOutput(0, 'production'), new ProcessOutput(0, self::LEFT), new ProcessOutput(0, self::REACHED)]);
        $terminal = new MemoryTerminal;

        $this->assertSame(1, $this->update($processes, new FixedHostFacts(['pdo_pgsql']), $terminal)->run(['--for=personId']));
        $this->assertSame('php artisan mh:db:upgrade', $processes->commandLines()[6]);
        $this->assertCount(7, $processes->commandLines(), 'Nothing after the failed migrations.');
        $this->assertStringContainsString('The migrations failed', $terminal->errors());
        $this->assertStringContainsString('The version left is '.self::LEFT, $terminal->errors());
        $this->assertStringContainsString('left '.self::LEFT, (string) file_get_contents($this->checkout.'/'.UpdateCommand::HISTORY_FILE), 'The record was written before anything could fail.');
    }

    public function test_a_checkout_whose_commit_git_cannot_name_does_nothing(): void
    {
        $processes = new RecordingProcessRunner([], [new ProcessOutput(0, 'production'), new ProcessOutput(128, '')]);
        $terminal = new MemoryTerminal;

        $this->assertSame(1, $this->update($processes, new FixedHostFacts(['pdo_pgsql']), $terminal)->run(['--for=personId']));
        $this->assertSame(['php -r echo (string) getenv("MH_ENVIRONMENT");', 'git rev-parse HEAD'], $processes->commandLines());
        $this->assertStringContainsString('nothing was done', $terminal->errors());
    }

    public function test_where_the_servers_php_names_no_environment_the_update_is_production_whatever_the_fronts_shell_says(): void
    {
        $processes = new RecordingProcessRunner([], [new ProcessOutput(0, '')]);
        $host = new FixedHostFacts(['pdo_pgsql'], null, false, ['MH_ENVIRONMENT' => 'local']);
        $terminal = new MemoryTerminal;

        $this->assertSame(1, $this->update($processes, $host, $terminal)->run());
        $this->assertStringContainsString('--for=<person id>', $terminal->errors(), 'Asked for the person, as production is.');
    }

    public function test_an_update_that_cannot_ask_the_environment_does_nothing(): void
    {
        $processes = new RecordingProcessRunner([], [new ProcessOutput(1, '')]);
        $terminal = new MemoryTerminal;

        $this->assertSame(1, $this->update($processes, new FixedHostFacts(['pdo_pgsql']), $terminal)->run());
        $this->assertSame(['php -r echo (string) getenv("MH_ENVIRONMENT");'], $processes->commandLines());
        $this->assertStringContainsString('nothing was done', $terminal->errors());
    }

    public function test_a_failed_step_stops_the_update(): void
    {
        $processes = new RecordingProcessRunner([0, 1], [new ProcessOutput(0, 'local')]);
        $terminal = new MemoryTerminal;

        $this->assertSame(1, $this->update($processes, new FixedHostFacts(['pdo_pgsql']), $terminal)->run());
        $this->assertCount(3, $processes->runs(), 'The environment asked, the pull, the failed install, and nothing after.');
        $this->assertStringContainsString('the migrations were not run', $terminal->errors());
    }

    /**
     * A checkout in the run's temp directory with the server's composer.json and the production folder.
     */
    #[\Override]
    protected function setUp(): void
    {
        $this->checkout = sys_get_temp_dir().'/checkout'.bin2hex(random_bytes(4));
        mkdir($this->checkout.'/server', 0700, true);
        mkdir($this->checkout.'/referenceFrontend', 0700, true);
        mkdir($this->checkout.'/production', 0700, true);
        touch($this->checkout.'/server/composer.json');
    }

    /**
     * A first update on a production host that pulls and then fails at the migrations, leaving the
     * door, the scheduler and the workers stopped and its line unfinished.
     */
    private function failAfterThePullOnAProductionHost(): void
    {
        // stop, backup, pull, up, the server's install, the trim, both discoveries, then the migrations fail.
        $failed = new RecordingProcessRunner([0, 0, 0, 0, 0, 0, 0, 0, 1], [new ProcessOutput(0, 'production'), new ProcessOutput(0, self::LEFT), new ProcessOutput(0, ''), new ProcessOutput(0, "1a2b\n"), new ProcessOutput(0, self::REACHED)]);
        $this->assertSame(1, $this->update($failed, new FixedHostFacts([], '1000:1000'), null, true)->run(['--for=personId']));
        $this->assertSame(
            '2030-06-01 12:30:00 UTC left '.self::LEFT.", after a backup made for personId; unfinished\n",
            file_get_contents($this->checkout.'/'.UpdateCommand::HISTORY_FILE),
            'Written before the pull, and unfinished.',
        );
    }

    /**
     * A pretend run of a production update in which every step works: the environment, the commit
     * before, on a production host no connector running and the one worker container, the commit after.
     *
     * @param  bool  $productionHost  Whether the run is on a host that runs production's containers.
     */
    private function productionRun(bool $productionHost = false): RecordingProcessRunner
    {
        return new RecordingProcessRunner([], [
            new ProcessOutput(0, 'production'),
            new ProcessOutput(0, self::LEFT."\n"),
            ...($productionHost ? [new ProcessOutput(0, ''), new ProcessOutput(0, "1a2b\n")] : []),
            new ProcessOutput(0, self::REACHED."\n"),
        ]);
    }

    /**
     * The update over a pretend host, at a fixed moment.
     *
     * @param  RecordingProcessRunner  $processes  The pretend runner.
     * @param  FixedHostFacts  $host  The pretend host.
     * @param  ?MemoryTerminal  $terminal  Where it writes.
     * @param  bool  $productionHost  Whether the pretend host runs production's containers.
     */
    private function update(RecordingProcessRunner $processes, FixedHostFacts $host, ?MemoryTerminal $terminal = null, bool $productionHost = false): UpdateCommand
    {
        $workplace = new Workplace($host, $processes, $this->checkout, $productionHost);

        return new UpdateCommand($workplace, $processes, ($terminal ?? new MemoryTerminal)->terminal, new MockClock('2030-06-01 12:30:00', 'UTC'));
    }
}
