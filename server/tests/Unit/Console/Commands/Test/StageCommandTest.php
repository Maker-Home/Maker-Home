<?php

declare(strict_types=1);

namespace Tests\Unit\Console\Commands\Test;

use App\Console\Commands\Test\StageCommand;
use App\Console\Front\E2e\BrowserStage;
use App\Console\Front\E2e\StageRunFolder;
use App\Console\Front\E2e\StageStatus;
use App\Enums\EnvironmentName;
use App\Support\Database\RuntimeEnvironment;
use Illuminate\Contracts\Console\Kernel;
use Tests\TestCase;

/**
 * `mh test stage` is refused in production, refuses a folder that is not a live run's, and runs its workers
 * with production's memory.
 */
final class StageCommandTest extends TestCase
{
    /** @var list<StageRunFolder> */
    private array $opened = [];

    public function test_it_is_refused_in_production_and_starts_nothing(): void
    {
        $run = $this->openRun();
        $this->swap(RuntimeEnvironment::class, new RuntimeEnvironment(EnvironmentName::Production));

        [$exit, $printed] = $this->runCommand('mh:test:stage', ['folder' => $run->path]);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('refused in production; nothing was started', $printed);
        $this->assertFileDoesNotExist($run->path.'/'.StageStatus::FILE);
    }

    public function test_a_folder_outside_the_runs_folder_is_refused(): void
    {
        $outside = sys_get_temp_dir().'/'.bin2hex(random_bytes(6));
        mkdir($outside, 0700);
        touch($outside.'/'.StageRunFolder::LOCK_FILE);
        touch($outside.'/'.StageRunFolder::RUN_LOCK_FILE);

        $this->assertRefused($outside);
    }

    public function test_a_folder_in_the_runs_folder_without_its_locks_is_refused(): void
    {
        $folder = $this->runs().'/'.bin2hex(random_bytes(6));
        mkdir($folder, 0700, true);

        $this->assertRefused($folder);
        StageRunFolder::removeTree($folder);
    }

    public function test_a_run_folder_whose_run_has_ended_is_refused(): void
    {
        $run = $this->openRun();
        $run->endRun();

        $this->assertRefused($run->path);
    }

    public function test_a_folder_that_does_not_exist_is_refused(): void
    {
        $this->assertRefused($this->runs().'/'.bin2hex(random_bytes(6)));
    }

    public function test_it_is_left_out_of_the_command_list(): void
    {
        $command = $this->app->make(Kernel::class)->all()['mh:test:stage'] ?? null;

        $this->assertNotNull($command);
        $this->assertTrue($command->isHidden());
    }

    public function test_its_workers_run_with_the_memory_production_gives_its_workers(): void
    {
        $production = (string) file_get_contents(dirname(base_path()).'/production/compose.yml');
        preg_match_all('/^\s*command: (\[.*"queue:work".*\])$/m', $production, $found);
        $commands = array_map(static fn (string $line): array => json_decode($line, true, 4, JSON_THROW_ON_ERROR), $found[1]);
        $this->assertCount(2, $commands, 'Production runs a worker and a long worker.');

        foreach ($commands as $command) {
            $long = in_array('--queue=long', $command, true);
            $stage = StageCommand::workerCommand('http://server.localhost:8000', $long);
            foreach ($command as $part) {
                if (str_starts_with($part, 'memory_limit=') || str_starts_with($part, '--memory=')) {
                    $this->assertContains($part, $stage, ($long ? 'The long worker' : 'The worker').' runs with production\'s '.$part.'.');
                }
            }
        }
    }

    #[\Override]
    protected function tearDown(): void
    {
        foreach ($this->opened as $run) {
            $run->remove();
        }
        parent::tearDown();
    }

    /**
     * Assert the command refuses a folder, writing nothing in it.
     *
     * @param  string  $folder  The folder.
     */
    private function assertRefused(string $folder): void
    {
        [$exit, $printed] = $this->runCommand('mh:test:stage', ['folder' => $folder]);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('is not a run\'s folder that mh test e2e made under tests/e2e/runs/', $printed);
        $this->assertFileDoesNotExist($folder.'/'.StageStatus::FILE);
    }

    /**
     * A run's folder made and held as the front makes one, in the checkout's runs folder.
     */
    private function openRun(): StageRunFolder
    {
        $run = StageRunFolder::open($this->runs());
        $this->opened[] = $run;

        return $run;
    }

    /**
     * The checkout's runs folder, which the command reads run folders from.
     */
    private function runs(): string
    {
        return dirname(base_path()).'/'.BrowserStage::FOLDER.'/'.BrowserStage::RUNS;
    }
}
