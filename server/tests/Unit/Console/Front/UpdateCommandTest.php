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

    public function test_on_a_production_host_the_update_backs_up_first_installs_in_the_tool_and_finds_the_packages_again(): void
    {
        touch($this->checkout.'/referenceFrontend/composer.json');
        $processes = $this->productionRun();
        $terminal = new MemoryTerminal;

        $this->assertSame(0, $this->update($processes, new FixedHostFacts([], '1000:1000'), $terminal, true)->run(['--for=personId']));
        $server = self::COMPOSE.' exec -T --user 1000:1000 -e HOME=/tmp -e MH_IN_CONTAINER=1';
        $this->assertSame([
            $server.' -w /srv/makerhome/server mh-server php -r echo (string) getenv("MH_ENVIRONMENT");',
            'git rev-parse HEAD',
            $server.' -w /srv/makerhome/server mh-server php artisan mh:backup:run --for=personId',
            'git pull --ff-only',
            'git rev-parse HEAD',
            self::COMPOSE.' run --rm -T -w /srv/makerhome/server mh-composer composer install --no-dev --no-interaction',
            self::COMPOSE.' run --rm -T -w /srv/makerhome/referenceFrontend mh-composer composer install --no-dev --no-interaction',
            $server.' -w /srv/makerhome/server mh-server php artisan package:discover',
            self::COMPOSE.' exec -T --user 1000:1000 -e HOME=/tmp -w /srv/makerhome/referenceFrontend mh-frontend php artisan package:discover',
            $server.' -w /srv/makerhome/server mh-server php artisan mh:db:upgrade',
            $server.' -w /srv/makerhome/server mh-server php artisan queue:restart',
        ], $processes->commandLines());
        $this->assertStringContainsString('The version left is '.self::LEFT, $terminal->output());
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
        $this->assertFileExists($this->checkout.'/'.UpdateCommand::HISTORY_FILE, 'The record was written before anything could fail.');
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
     * A pretend run of a production update in which every step works: the environment, the commit
     * before, the commit after.
     */
    private function productionRun(): RecordingProcessRunner
    {
        return new RecordingProcessRunner([], [
            new ProcessOutput(0, 'production'),
            new ProcessOutput(0, self::LEFT."\n"),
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
