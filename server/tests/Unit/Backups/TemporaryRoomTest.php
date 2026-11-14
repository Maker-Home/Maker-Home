<?php

declare(strict_types=1);

namespace Tests\Unit\Backups;

use App\Services\Backups\TemporaryRoom;
use App\Services\Database\DiskGuard;
use PHPUnit\Framework\TestCase;
use Tests\Support\FakeDatabaseHostDisk;
use Tests\Support\StaticSettings;

/**
 * The room an archive of the stored files needs in the temporary folder (docs/design.md OPS-3): its size
 * and the disk guard's margin above it, or it is not written, saying why with the figures; a folder
 * whose free room cannot be read has none.
 */
final class TemporaryRoomTest extends TestCase
{
    public function test_an_archive_needs_its_size_and_the_margin_free(): void
    {
        $this->assertNull($this->room(1_500)->shortfall(1_000, 'the stored files'), 'Its size and the margin, exactly.');

        $short = $this->room(1_499)->shortfall(1_000, 'the stored files');

        $this->assertIsString($short);
        $this->assertStringStartsWith('No archive of the stored files was written: it needs ', $short);
        $this->assertStringContainsString(sys_get_temp_dir(), $short, 'It names the folder that is short.');
    }

    public function test_a_folder_whose_room_cannot_be_read_has_none(): void
    {
        $guard = new DiskGuard(new FakeDatabaseHostDisk(null), new StaticSettings([DiskGuard::MARGIN_SETTING => 0]));

        $this->assertSame(
            'No archive of the stored files was written, because the free room of the temporary folder '.sys_get_temp_dir().' cannot be read.',
            (new TemporaryRoom($guard, static fn (string $folder): false => false))->shortfall(0, 'the stored files'),
        );
    }

    /**
     * The room check of a folder with some bytes free, with a margin of 500 bytes.
     *
     * @param  int  $free  The free bytes.
     */
    private function room(int $free): TemporaryRoom
    {
        return new TemporaryRoom(
            new DiskGuard(new FakeDatabaseHostDisk(null), new StaticSettings([DiskGuard::MARGIN_SETTING => 500])),
            static fn (string $folder): float|false => $folder === sys_get_temp_dir() ? (float) $free : false,
        );
    }
}
