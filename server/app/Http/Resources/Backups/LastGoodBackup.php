<?php

declare(strict_types=1);

namespace App\Http\Resources\Backups;

use App\Support\Backups\BackupRunRecord;
use App\Support\Contract\Example;

/**
 * A last good backup, of the database or of the stored files, as the API gives it
 * (OPS-36): when it was made, its size, and where it went.
 */
#[Example(['finishedAt' => '2030-05-04T07:12:00Z', 'sizeBytes' => 734003200, 'destination' => 'Sample backups', 'location' => 'backups/2030/05/04/database.age'])]
final readonly class LastGoodBackup
{
    /**
     * @param  \DateTimeInterface  $finishedAt  When it was made and sent.
     * @param  int  $sizeBytes  The size of the encrypted backup, in bytes.
     * @param  string  $destination  The name of the backup destination plugin it went to.
     * @param  string  $location  Where the destination keeps it, in the destination's own terms.
     */
    public function __construct(
        public \DateTimeInterface $finishedAt,
        public int $sizeBytes,
        public string $destination,
        public string $location,
    ) {}

    /**
     * The answer for a backup's row.
     *
     * @param  BackupRunRecord  $run  A backup that succeeded.
     *
     * @throws \LogicException When the row has no size, destination or location, which a good backup always has.
     */
    public static function of(BackupRunRecord $run): self
    {
        if ($run->sizeBytes === null || $run->destination === null || $run->location === null) {
            throw new \LogicException('A good backup records its size, its destination and where it is kept.');
        }

        return new self($run->finishedAt, $run->sizeBytes, $run->destination, $run->location);
    }
}
