<?php

declare(strict_types=1);

namespace Tests\Unit\Console\Front;

use App\Console\Front\ProcessOutput;
use App\Console\Front\UpdateCommand;
use App\Console\Front\Workplace;
use PHPUnit\Framework\TestCase;
use Tests\Support\FixedHostFacts;
use Tests\Support\MemoryTerminal;
use Tests\Support\RecordingProcessRunner;

final class UpdateCommandTest extends TestCase
{
    private string $checkout;

    public function test_on_a_developers_machine_the_update_installs_in_the_container_migrates_and_restarts_the_worker(): void
    {
        $processes = new RecordingProcessRunner([], [new ProcessOutput(0, 'local')]);

        $this->assertSame(0, $this->update($processes, new FixedHostFacts([], null))->run());
        $this->assertSame([
            'docker compose exec -T -e HOME=/tmp -e MH_IN_CONTAINER=1 -w /srv/makerhome/server mh-server php -r echo (string) getenv("MH_ENVIRONMENT");',
            'git pull --ff-only',
            'docker compose exec -T -e HOME=/tmp -e MH_IN_CONTAINER=1 -w /srv/makerhome/server mh-server composer install --no-interaction',
            'docker compose exec -T -e HOME=/tmp -e MH_IN_CONTAINER=1 -w /srv/makerhome/server mh-server php artisan mh:db:upgrade',
            'docker compose restart mh-worker',
        ], $processes->commandLines());
    }

    public function test_in_production_the_update_leaves_the_development_packages_out_and_tells_the_workers_to_restart(): void
    {
        $processes = new RecordingProcessRunner([], [new ProcessOutput(0, 'production')]);

        $this->assertSame(0, $this->update($processes, new FixedHostFacts(['pdo_pgsql']))->run());
        $this->assertSame([
            'php -r echo (string) getenv("MH_ENVIRONMENT");',
            'git pull --ff-only',
            'composer install --no-dev --no-interaction',
            'php artisan mh:db:upgrade',
            'php artisan queue:restart',
        ], $processes->commandLines());
    }

    public function test_where_the_servers_php_names_no_environment_the_update_is_production_whatever_the_fronts_shell_says(): void
    {
        $processes = new RecordingProcessRunner([], [new ProcessOutput(0, '')]);
        $host = new FixedHostFacts(['pdo_pgsql'], null, false, ['MH_ENVIRONMENT' => 'local']);

        $this->assertSame(0, $this->update($processes, $host)->run());
        $this->assertContains('composer install --no-dev --no-interaction', $processes->commandLines());
        $this->assertContains('php artisan queue:restart', $processes->commandLines());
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
     * A checkout in the run's temp directory with the server's composer.json.
     */
    #[\Override]
    protected function setUp(): void
    {
        $this->checkout = sys_get_temp_dir().'/checkout'.bin2hex(random_bytes(4));
        mkdir($this->checkout.'/server', 0700, true);
        touch($this->checkout.'/server/composer.json');
    }

    /**
     * The update over a pretend host.
     *
     * @param  RecordingProcessRunner  $processes  The pretend runner.
     * @param  FixedHostFacts  $host  The pretend host.
     * @param  ?MemoryTerminal  $terminal  Where it writes.
     */
    private function update(RecordingProcessRunner $processes, FixedHostFacts $host, ?MemoryTerminal $terminal = null): UpdateCommand
    {
        $workplace = new Workplace($host, $processes, $this->checkout);

        return new UpdateCommand($workplace, $processes, ($terminal ?? new MemoryTerminal)->terminal);
    }
}
