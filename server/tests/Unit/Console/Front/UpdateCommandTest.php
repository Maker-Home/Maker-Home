<?php

declare(strict_types=1);

namespace Tests\Unit\Console\Front;

use App\Console\Front\CommandCatalogue;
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
        $processes = new RecordingProcessRunner([], [new ProcessOutput(0, CommandCatalogueTest::listing())]);

        $this->assertSame(0, $this->update($processes, new FixedHostFacts([], null))->run());
        $this->assertSame([
            'git pull --ff-only',
            'docker compose exec -T -e HOME=/tmp -e MH_IN_CONTAINER=1 -w /srv/makerhome/server mh-server composer install --no-interaction',
            'docker compose exec -T -e HOME=/tmp -e MH_IN_CONTAINER=1 -w /srv/makerhome/server mh-server php artisan list --format=json',
            'docker compose exec -T -e HOME=/tmp -e MH_IN_CONTAINER=1 -w /srv/makerhome/server mh-server php artisan migrate --force',
            'docker compose restart mh-worker',
        ], $processes->commandLines());
    }

    public function test_in_production_the_update_leaves_the_development_packages_out_and_tells_the_workers_to_restart(): void
    {
        $listing = (string) json_encode(['commands' => [['name' => 'mh:db:upgrade', 'description' => 'Apply', 'hidden' => false]]]);
        $processes = new RecordingProcessRunner([], [new ProcessOutput(0, $listing)]);

        $this->assertSame(0, $this->update($processes, new FixedHostFacts(['pdo_pgsql'], null, false, ['MH_ENVIRONMENT' => 'production']))->run());
        $this->assertSame([
            'git pull --ff-only',
            'composer install --no-dev --no-interaction',
            'php artisan list --format=json',
            'php artisan mh:db:upgrade',
            'php artisan queue:restart',
        ], $processes->commandLines());
    }

    public function test_a_failed_step_stops_the_update(): void
    {
        $processes = new RecordingProcessRunner([0, 1]);
        $terminal = new MemoryTerminal;

        $this->assertSame(1, $this->update($processes, new FixedHostFacts(['pdo_pgsql']), $terminal)->run());
        $this->assertCount(2, $processes->runs());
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

        return new UpdateCommand($workplace, $processes, $host, new CommandCatalogue($workplace), ($terminal ?? new MemoryTerminal)->terminal);
    }
}
