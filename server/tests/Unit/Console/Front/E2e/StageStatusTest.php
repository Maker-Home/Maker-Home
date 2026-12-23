<?php

declare(strict_types=1);

namespace Tests\Unit\Console\Front\E2e;

use App\Console\Front\E2e\StageState;
use App\Console\Front\E2e\StageStatus;
use PHPUnit\Framework\TestCase;

/**
 * The status file of a browser test run, written and read back whole.
 */
final class StageStatusTest extends TestCase
{
    private string $folder;

    public function test_a_status_written_is_read_back_whole(): void
    {
        $written = new StageStatus(StageState::Ready, 'http://server.localhost:41002', 'http://frontend.localhost:41001');
        $written->write($this->folder);

        $this->assertEquals($written, StageStatus::read($this->folder));
        $this->assertSame([$this->folder.'/stage.json'], glob($this->folder.'/{,.}*.json*', GLOB_BRACE));
    }

    public function test_a_folder_with_nothing_written_has_no_status(): void
    {
        $this->assertNull(StageStatus::read($this->folder));
    }

    public function test_a_file_that_is_not_a_status_is_refused(): void
    {
        file_put_contents($this->folder.'/stage.json', '{"state": "dancing"}');

        $this->expectException(\UnexpectedValueException::class);
        StageStatus::read($this->folder);
    }

    public function test_becoming_another_state_keeps_the_addresses_and_takes_the_new_reason(): void
    {
        $stopped = (new StageStatus(StageState::Ready, 'http://server.localhost:1', 'http://frontend.localhost:2'))
            ->becoming(StageState::Stopped, 'the worker stopped');

        $this->assertEquals(new StageStatus(StageState::Stopped, 'http://server.localhost:1', 'http://frontend.localhost:2', 'the worker stopped'), $stopped);
    }

    public function test_a_folder_that_is_gone_cannot_be_written(): void
    {
        $this->expectException(\RuntimeException::class);
        (new StageStatus(StageState::Starting))->write($this->folder.'/gone');
    }

    #[\Override]
    protected function setUp(): void
    {
        $this->folder = sys_get_temp_dir().'/stageStatus'.bin2hex(random_bytes(4));
        mkdir($this->folder, 0700);
    }
}
