<?php

declare(strict_types=1);

namespace App\Services\Backups;

use App\Services\Database\DiskGuard;
use App\Support\Database\ByteSize;
use Closure;

/**
 * Whether the temporary folder that backup work writes in has room for an archive of the stored files
 * (docs/design.md OPS-3): before the archive of every file is written there, or taken back there for a
 * restore or a restore test. That folder is on the server's own disk, beside the database's volume, so
 * an archive larger than the room left fills the disk the database writes to; the work's step needs the
 * archive's size free, and the disk guard's margin above it, or it is not begun.
 */
final readonly class TemporaryRoom
{
    /** @var Closure(string): (float|false) The free bytes of a folder, or false when they cannot be read. */
    private Closure $freeBytes;

    /**
     * @param  DiskGuard  $diskGuard  The margin kept free above any work.
     * @param  ?Closure(string): (float|false)  $freeBytes  The free bytes of a folder; the disk's own when null.
     */
    public function __construct(
        private DiskGuard $diskGuard,
        ?Closure $freeBytes = null,
    ) {
        $this->freeBytes = $freeBytes ?? static fn (string $folder): float|false => @disk_free_space($folder);
    }

    /**
     * Why the temporary folder has no room for an archive of some size; null when it has.
     *
     * @param  int  $bytes  The archive's size, or the bytes it will hold.
     * @param  string  $what  What it holds, in words that follow "an archive of".
     */
    public function shortfall(int $bytes, string $what): ?string
    {
        $folder = sys_get_temp_dir();
        $free = ($this->freeBytes)($folder);
        if ($free === false) {
            return "No archive of {$what} was written, because the free room of the temporary folder {$folder} cannot be read.";
        }
        $margin = $this->diskGuard->marginBytes();
        if ($free < $bytes + $margin) {
            return "No archive of {$what} was written: it needs ".ByteSize::format($bytes).' and the margin of '.ByteSize::format($margin)." above it, and the temporary folder {$folder} has ".ByteSize::format((int) $free).' free.';
        }

        return null;
    }
}
