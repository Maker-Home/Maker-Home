<?php

declare(strict_types=1);

namespace Tests\Unit\Console\Front\E2e;

use App\Console\Front\E2e\StageRunFolder;
use PHPUnit\Framework\TestCase;

/**
 * A browser test run's folder, made under its own name with both locks held and removed with them when its
 * front is gone.
 */
final class StageRunFolderTest extends TestCase
{
    private string $runs;

    public function test_a_run_folder_is_made_under_its_own_name_with_both_locks_held(): void
    {
        $run = StageRunFolder::open($this->runs);

        $this->assertMatchesRegularExpression(StageRunFolder::NAME_PATTERN, $run->name);
        $this->assertSame($this->runs.'/'.$run->name, $run->path);
        $this->assertFalse(StageRunFolder::frontIsGone($run->path));
        $this->assertFalse(StageRunFolder::runHasEnded($run->path));
    }

    public function test_ending_the_run_tells_the_holder_and_keeps_the_folder_the_fronts(): void
    {
        $run = StageRunFolder::open($this->runs);

        $run->endRun();

        $this->assertTrue(StageRunFolder::runHasEnded($run->path));
        $this->assertFalse(StageRunFolder::frontIsGone($run->path));
        $this->assertDirectoryExists($run->path);
    }

    public function test_a_run_opened_while_another_has_ended_but_not_yet_removed_its_folder_leaves_it_alone(): void
    {
        $ending = StageRunFolder::open($this->runs);
        mkdir($ending->path.'/report', 0700);
        touch($ending->path.'/report/index.html');
        $ending->endRun();

        $starting = StageRunFolder::open($this->runs);

        $this->assertFileExists($ending->path.'/report/index.html');
        $this->assertDirectoryExists($starting->path);
    }

    public function test_the_runs_folder_is_left_in_place_when_the_last_run_is_removed(): void
    {
        StageRunFolder::open($this->runs)->remove();

        $this->assertDirectoryExists($this->runs);
        $this->assertDirectoryExists(StageRunFolder::open($this->runs)->path);
    }

    public function test_removing_a_run_lets_its_locks_go_and_deletes_its_folder(): void
    {
        $run = StageRunFolder::open($this->runs);
        mkdir($run->path.'/report/data', 0700, true);
        touch($run->path.'/report/data/trace.zip');

        $run->remove();

        $this->assertDirectoryDoesNotExist($run->path);
        $this->assertTrue(StageRunFolder::frontIsGone($run->path));
        $this->assertTrue(StageRunFolder::runHasEnded($run->path));
    }

    public function test_opening_a_run_removes_folders_whose_fronts_are_gone_and_nothing_else(): void
    {
        $live = StageRunFolder::open($this->runs);
        $dead = StageRunFolder::open($this->runs);
        unset($dead);
        $deadPath = (string) current(array_filter(glob($this->runs.'/*', GLOB_ONLYDIR) ?: [], static fn (string $folder): bool => $folder !== $live->path));
        mkdir($this->runs.'/.starting-cccccccccccc', 0700);
        mkdir($this->runs.'/notARun', 0700);

        StageRunFolder::open($this->runs);

        $this->assertDirectoryExists($live->path);
        $this->assertDirectoryDoesNotExist($deadPath);
        $this->assertDirectoryExists($this->runs.'/.starting-cccccccccccc');
        $this->assertDirectoryExists($this->runs.'/notARun');
    }

    public function test_a_folder_without_its_lock_file_has_no_front(): void
    {
        mkdir($this->runs.'/dddddddddddd', 0700, true);

        $this->assertTrue(StageRunFolder::frontIsGone($this->runs.'/dddddddddddd'));
        $this->assertTrue(StageRunFolder::frontIsGone($this->runs.'/eeeeeeeeeeee'));
        $this->assertTrue(StageRunFolder::runHasEnded($this->runs.'/dddddddddddd'));
    }

    #[\Override]
    protected function setUp(): void
    {
        $this->runs = sys_get_temp_dir().'/runs'.bin2hex(random_bytes(4));
    }
}
