<?php

declare(strict_types=1);

namespace Tests\Unit\Console\Front\E2e;

use App\Console\Front\E2e\StageRunFolder;
use PHPUnit\Framework\TestCase;

final class StageRunFolderTest extends TestCase
{
    private string $runs;

    public function test_a_run_folder_is_made_under_its_own_name_and_held_until_it_is_released(): void
    {
        $run = StageRunFolder::open($this->runs);

        $this->assertMatchesRegularExpression(StageRunFolder::NAME_PATTERN, $run->name);
        $this->assertSame($this->runs.'/'.$run->name, $run->path);
        $this->assertFalse(StageRunFolder::frontIsGone($run->path));

        $run->release();
        $this->assertTrue(StageRunFolder::frontIsGone($run->path));
        $this->assertDirectoryExists($run->path);
    }

    public function test_removing_a_run_lets_its_lock_go_and_deletes_its_folder(): void
    {
        $run = StageRunFolder::open($this->runs);
        mkdir($run->path.'/report/data', 0700, true);
        touch($run->path.'/report/data/trace.zip');

        $run->remove();

        $this->assertDirectoryDoesNotExist($run->path);
        $this->assertTrue(StageRunFolder::frontIsGone($run->path));
    }

    public function test_opening_a_run_removes_folders_whose_fronts_are_gone_and_nothing_else(): void
    {
        $live = StageRunFolder::open($this->runs);
        $dead = StageRunFolder::open($this->runs);
        $dead->release();
        mkdir($this->runs.'/.starting-cccccccccccc', 0700);
        mkdir($this->runs.'/notARun', 0700);

        StageRunFolder::open($this->runs);

        $this->assertDirectoryExists($live->path);
        $this->assertDirectoryDoesNotExist($dead->path);
        $this->assertDirectoryExists($this->runs.'/.starting-cccccccccccc');
        $this->assertDirectoryExists($this->runs.'/notARun');
    }

    public function test_a_folder_without_its_lock_file_has_no_front(): void
    {
        mkdir($this->runs.'/dddddddddddd', 0700, true);

        $this->assertTrue(StageRunFolder::frontIsGone($this->runs.'/dddddddddddd'));
        $this->assertTrue(StageRunFolder::frontIsGone($this->runs.'/eeeeeeeeeeee'));
    }

    #[\Override]
    protected function setUp(): void
    {
        $this->runs = sys_get_temp_dir().'/runs'.bin2hex(random_bytes(4));
    }
}
